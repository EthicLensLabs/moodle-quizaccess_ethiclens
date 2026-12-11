<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Execution lifecycle orchestration (close, reconciliation and early purge).
 *
 * The teacher-facing "Restart" action was deprecated (ADR-0023 §7): a new
 * session is created lazily by `get_or_create_active` on the next start/monitor
 * and the run_key rotates automatically on `RUN_CLOSED`. The rotation primitive
 * lives in `execution_manager::rotate_run_key`.
 *
 * Purge (ADR-0024 §5) is the early-deletion path: it only applies to a closed
 * execution whose data the teacher no longer needs, and delegates the actual
 * deletion (S3 first, then rows) to the backend.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

namespace quizaccess_ethiclens;

/**
 * Execution lifecycle service.
 */
class execution_service {
    /**
     * Close the active execution for a quiz (backend first, then Moodle).
     *
     * @param int $quizid
     * @param string $actoridentity
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function close_execution(int $quizid, string $actoridentity = ''): array {
        global $DB;

        $active = execution_manager::get_active($quizid);
        if ($active === null) {
            return ['success' => false, 'error' => 'no_active_execution'];
        }

        $result = api_client::close_session($active->run_key, $actoridentity);
        if (empty($result['success'])) {
            return [
                'success' => false,
                'error' => $result['error'] ?? 'close_failed',
                'http_code' => $result['http_code'] ?? 0,
            ];
        }

        $active->status = execution_manager::STATUS_CLOSED;
        $active->active_quizid = null;
        $active->timemodified = time();
        $DB->update_record(execution_manager::TABLE, $active);

        return ['success' => true, 'data' => $result['data'] ?? []];
    }

    /**
     * Delete a closed execution's session data early (ADR-0024 §5).
     *
     * Only a closed execution can be purged. The run must belong to the
     * authorized quiz (IDOR guard) before requesting the backend purge. The
     * local row is kept; the backend is idempotent, so a repeat is a no-op.
     *
     * @param int $quizid
     * @param string $runkey
     * @param string $actoridentity
     * @param string $reason
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function purge_execution(
        int $quizid,
        string $runkey,
        string $actoridentity = '',
        string $reason = ''
    ): array {
        $execution = execution_manager::get_by_run_key($quizid, $runkey);
        if ($execution === null) {
            return ['success' => false, 'error' => 'invalid_run_key'];
        }
        if ($execution->status !== execution_manager::STATUS_CLOSED) {
            return ['success' => false, 'error' => 'not_closed'];
        }

        $result = api_client::purge_session($runkey, $quizid, $actoridentity, $reason);
        if (empty($result['success'])) {
            return [
                'success' => false,
                'error' => $result['error'] ?? 'purge_failed',
                'http_code' => $result['http_code'] ?? 0,
            ];
        }

        return ['success' => true, 'data' => $result['data'] ?? []];
    }

    /**
     * Reconcile this quiz's local rows with the backend (ADR-0023 §7).
     *
     * Triggered lazily when the teacher opens the session list. One batch call
     * (no N+1) updates `session_id`/`closed_at`/`status` and returns the
     * run_keys the backend reports as `hidden` (no student activity) and
     * `purged` (session data already deleted), so the caller can label rows and
     * suppress actions. Neither flag is persisted: the listing stays local and
     * stable and does not change when the backend is unreachable.
     *
     * Best-effort and fail-safe: on any API failure it returns null and leaves
     * local state untouched. When the sync cannot run, the listing degrades by
     * showing MORE rows (possibly hidden/closed ones), never fewer — it never
     * hides a real session by mistake.
     *
     * @param int $quizid
     * @return array{hidden: string[], purged: string[]}|null Null when the backend is unreachable.
     */
    public static function sync_from_backend(int $quizid): ?array {
        global $DB;

        $rows = execution_manager::list_for_quiz($quizid);
        if (empty($rows)) {
            return ['hidden' => [], 'purged' => []];
        }

        $runkeys = [];
        foreach ($rows as $row) {
            $runkeys[] = $row->run_key;
        }
        $result = api_client::get_runs_status($runkeys);
        if (empty($result['success'])) {
            return null;
        }

        $runs = $result['data']['runs'] ?? [];
        $hidden = [];
        $purged = [];
        $now = time();
        foreach ($rows as $row) {
            if (!isset($runs[$row->run_key])) {
                continue;
            }
            $info = $runs[$row->run_key];
            $changed = false;

            $runid = (string) ($info['run_id'] ?? '');
            if ($runid !== '' && (string) ($row->session_id ?? '') !== $runid) {
                $row->session_id = $runid;
                $changed = true;
            }

            $closedat = !empty($info['closed_at']) ? (int) strtotime($info['closed_at']) : null;
            if ((int) ($row->closed_at ?? 0) !== (int) ($closedat ?? 0)) {
                $row->closed_at = $closedat;
                $changed = true;
            }

            // Only a stable backend 'closed' closes the local row and releases
            // the partial-unique active slot. A transient 'closing' may revert
            // to 'active' (LIVEKIT_UNAVAILABLE / STUDENTS_PRESENT), so it is
            // left untouched for the next sync; closing it here would let a
            // new execution start while the backend still has this run active.
            if (
                ($info['status'] ?? '') === 'closed'
                && $row->status === execution_manager::STATUS_ACTIVE
            ) {
                $row->status = execution_manager::STATUS_CLOSED;
                $row->active_quizid = null;
                $changed = true;
            }

            if ($changed) {
                $row->timemodified = $now;
                $DB->update_record(execution_manager::TABLE, $row);
            }

            if (!empty($info['hidden']) && $row->status !== execution_manager::STATUS_ACTIVE) {
                $hidden[] = $row->run_key;
            }
            if (!empty($info['purged'])) {
                $purged[] = $row->run_key;
            }
        }

        return ['hidden' => $hidden, 'purged' => $purged];
    }

    /**
     * Whether the quiz has an active session right now (backend-verified).
     *
     * The local active row is a cheap hint, not the truth: it is created on
     * every start/monitor and only released on a reconciliation pass
     * (`executions.php`) or on a RUN_CLOSED rotation, so it can outlive the
     * backend run. Before the teacher is sent to the dashboard, this confirms
     * the local row still maps to a run the backend reports active: a stale row
     * whose run is already closed is closed here (via the shared reconciliation
     * rule that never closes on a transient 'closing') and treated as no
     * session.
     *
     * Fail-safe by design: with no local row there is nothing to verify, and if
     * the backend cannot be reached the local hint wins so a transient failure
     * never blocks the teacher.
     *
     * @param int $quizid
     * @return bool
     */
    public static function has_active_session(int $quizid): bool {
        if (execution_manager::get_active($quizid) === null) {
            return false;
        }

        // Only reached when a local active row exists: reconcile it with the
        // backend so a run the backend already closed does not suppress the
        // no-session notice. A total API failure returns null and leaves local
        // state untouched.
        $state = self::sync_from_backend($quizid);
        if ($state === null) {
            return true;
        }

        // A run_key the backend does not know cannot be confirmed as closed
        // (missing is not a close signal), so it keeps counting as local-active.
        return execution_manager::get_active($quizid) !== null;
    }
}
