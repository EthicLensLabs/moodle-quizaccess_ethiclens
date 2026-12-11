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

namespace quizaccess_ethiclens;

/**
 * Event observers for the EthicLens quiz access rule.
 *
 * ADR-0016 defines `unlock` as "the participant can answer" (attempt active),
 * not merely "the preflight wizard finished". For timed quizzes Moodle renders
 * a start-attempt confirmation page after Tab 2 opens and only creates the
 * attempt when the student clicks "Start attempt". Emitting `unlock` when the
 * popup opens would therefore activate (and eventually bill) a billable block
 * before the student has started, consuming a license for an attempt that may
 * never happen.
 *
 * The `attempt_started` event is the authoritative emission point: core fires
 * it when the attempt transitions to in-progress (locallib.php), in the same
 * request. Demo/practice (non-billable) keep activating at preflight-ready
 * time, since their window is functional rather than billed.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */
class observer {
    /**
     * Activate the billable license block when the quiz attempt actually starts.
     *
     * @param \mod_quiz\event\attempt_started $event The attempt-started event.
     * @return void
     */
    public static function attempt_started(\mod_quiz\event\attempt_started $event): void {
        $attempt = $event->get_record_snapshot('quiz_attempts', $event->objectid);
        if (!$attempt) {
            return;
        }
        $quizid = (int) ($attempt->quiz ?? 0);
        if ($quizid <= 0) {
            return;
        }
        self::unlock_billable_reservation($quizid);
    }

    /**
     * End the supervision session when the student submits the quiz attempt.
     *
     * Fired by core inside `quiz_attempt::process_submit()`, before the access
     * rule's `current_attempt_finished()` runs, so the server-issued start
     * marker is still in SESSION. Marks the continuous session finished (the
     * next preflight allocates a fresh billable block instead of reusing the
     * active one), revokes the participant's issuances and removes both student
     * identities (laptop + mobile). The Moodle attempt id travels with the
     * request so the backend can key one informational alert per attempt.
     * Best-effort: never throws, so a backend outage cannot abort the submit.
     *
     * @param \mod_quiz\event\attempt_submitted $event The attempt-submitted event.
     * @return void
     */
    public static function attempt_submitted(\mod_quiz\event\attempt_submitted $event): void {
        global $SESSION;

        $attempt = $event->get_record_snapshot('quiz_attempts', $event->objectid);
        if (!$attempt || !empty($attempt->preview)) {
            return;
        }
        $quizid = (int) ($attempt->quiz ?? 0);
        $userid = (int) $event->relateduserid;
        if ($quizid <= 0 || $userid <= 0) {
            return;
        }

        // No server-issued preflight marker (e.g. a cron/auto-submit outside the
        // student's session): there is no run to close here.
        $start = $SESSION->ethiclens_start_issued[$quizid] ?? null;
        if (empty($start) || empty($start['run_key'])) {
            return;
        }

        // Safety guard: only close when this submit left no other unfinished
        // attempt for the quiz.
        if (self::has_unfinished_attempt($quizid, $userid)) {
            return;
        }

        $result = api_client::finish_student_session(
            (string) $start['run_key'],
            $userid,
            (int) $event->objectid
        );
        if (empty($result['success'])) {
            // Never throw from an event observer: an uncaught exception aborts
            // the submit. The session window/lease is the safety net.
            debugging(
                'EthicLens finish_student_session failed for quiz ' . $quizid
                . ': ' . ($result['error'] ?? 'unknown'),
                DEBUG_DEVELOPER
            );
            return;
        }

        // The session is over: drop the per-session markers so a later attempt
        // starts a fresh preflight. The access rule also clears them on view.php.
        unset($SESSION->ethiclenscheckedquizzes[$quizid]);
        unset($SESSION->ethiclens_sessions[$quizid]);
        unset($SESSION->ethiclens_start_issued[$quizid]);
        unset($SESSION->ethiclens_unlocked[$quizid]);
        unset($SESSION->ethiclens_unlock_failed[$quizid]);
    }

    /**
     * Emit `unlock` for a pending billable reservation, at most once per session.
     *
     * Idempotent and safe to call from several hooks (the `attempt_started`
     * observer and the attempt-page render fallback): the SESSION marker
     * prevents a second backend call. Only billable (production) reservations
     * are handled here; demo/practice keep activating at preflight-ready time.
     *
     * @param int $quizid Quiz id.
     * @return bool True when the reservation is (already) activated.
     */
    public static function unlock_billable_reservation(int $quizid): bool {
        global $SESSION, $USER;

        $start = $SESSION->ethiclens_start_issued[$quizid] ?? null;
        if (empty($start) || empty($start['run_key'])) {
            // No server-issued preflight marker: nothing to activate.
            return false;
        }
        if ((string) ($start['mode'] ?? '') !== 'production') {
            // Non-billable modes activate at ready time, not here.
            return false;
        }
        if (!empty($SESSION->ethiclens_unlocked[$quizid])) {
            // The block is already confirmed: a stored preflight lease is stale
            // (the backend cleared it on unlock). Drop it so a later
            // startattempt.php cannot mistake a live session for an expired
            // reservation.
            self::clear_preflight_lease($quizid);
            return true;
        }

        $result = api_client::unlock_session_with_retry(
            (string) $start['run_key'],
            (int) $USER->id,
            !empty($start['block_id']) ? (string) $start['block_id'] : null,
            (string) ($start['mode'] ?? '')
        );

        if (empty($result['success'])) {
            // Never throw from an event observer: an uncaught exception aborts
            // attempt creation, and under Whoops even debugging() re-raises. A
            // definitive "reservation gone" (NO_ACTIVE_RESERVATION) or a closed
            // run (RUN_CLOSED, ADR-0026) is recorded so the access-rule gate can
            // block the *next* Start attempt before Moodle creates it;
            // transient errors just leave the reservation to its lease.
            $definitive = ($result['http_code'] ?? 0) === 409
                && in_array(
                    $result['error'] ?? '',
                    ['NO_ACTIVE_RESERVATION', 'RUN_CLOSED'],
                    true
                );
            if ($definitive) {
                if (!isset($SESSION->ethiclens_unlock_failed)) {
                    $SESSION->ethiclens_unlock_failed = [];
                }
                $SESSION->ethiclens_unlock_failed[$quizid] = true;
            }
            return false;
        }

        if (!isset($SESSION->ethiclens_unlocked)) {
            $SESSION->ethiclens_unlocked = [];
        }
        $SESSION->ethiclens_unlocked[$quizid] = true;
        // The block is confirmed. Mirror the backend, which clears the lease in
        // activate_block(): once unlocked, the lease no longer governs it.
        self::clear_preflight_lease($quizid);
        return true;
    }

    /**
     * Drop the plugin's copy of the preflight lease deadline.
     *
     * The backend clears `start_lease_deadline_at` on unlock (the block is
     * confirmed and billed). The plugin's SESSION copy must follow: otherwise
     * a later `startattempt.php` (e.g. the "Continue quiz" popup after closing
     * Tab 2) would still see the old deadline and block a live session.
     *
     * @param int $quizid Quiz id.
     * @return void
     */
    private static function clear_preflight_lease(int $quizid): void {
        global $SESSION;

        if (isset($SESSION->ethiclens_start_issued[$quizid])) {
            $SESSION->ethiclens_start_issued[$quizid]['preflight_lease_deadline'] = 0;
        }
    }

    /**
     * Return the latest unfinished non-preview attempt id, or null.
     *
     * "Unfinished" is Moodle's own status: it covers both `inprogress` and
     * `overdue` attempts. A null result is explicit: either there is no open
     * attempt or the caller must treat the attempt as indeterminate. Tab-2
     * review completion uses this to fail closed when the page attempt cannot
     * be matched to the live attempt.
     *
     * @param int $quizid Quiz id.
     * @param int $userid User id.
     * @return int|null Attempt id, or null when none/unresolved.
     */
    public static function get_unfinished_attempt_id(int $quizid, int $userid): ?int {
        global $CFG;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $attempts = quiz_get_user_attempts($quizid, $userid, 'unfinished', true);
        $latestid = null;
        $latestnumber = -1;
        foreach ($attempts as $attempt) {
            if (!empty($attempt->preview)) {
                continue;
            }
            $number = (int) ($attempt->attempt ?? 0);
            if ($latestid === null || $number > $latestnumber) {
                $latestid = (int) $attempt->id;
                $latestnumber = $number;
            }
        }
        return $latestid;
    }

    /**
     * Whether the user already has an unfinished non-preview attempt.
     *
     * Used to decide whether the deferred billable unlock can be emitted
     * immediately (the attempt already exists, so activating and eventually
     * billing it is correct) instead of waiting for an `attempt_started` event
     * that will not fire again — for example a new supervised session started
     * after the block cap left the previous attempt open, or a Tab-1 preflight
     * re-run while the attempt is in progress.
     *
     * @param int $quizid Quiz id.
     * @param int $userid User id.
     * @return bool True when a non-preview unfinished attempt exists.
     */
    public static function has_unfinished_attempt(int $quizid, int $userid): bool {
        return self::get_unfinished_attempt_id($quizid, $userid) !== null;
    }

    /**
     * Finish (submit) the user's open non-preview attempt for a quiz.
     *
     * Used by the proctor-expel auto-submit: a production expel leaves the
     * Moodle attempt in progress and unsupervised, so Tab 2 submits it with the
     * responses already persisted. Calls core's submission API directly —
     * `process_submit()` + `process_grade_submission()`, the same pair Moodle
     * uses for a time-up auto-submit (`process_finish()` is a deprecated wrapper
     * around them since Moodle 5.0) — instead of the `processattempt.php` page,
     * which would redirect the student away from the blocking overlay.
     * Best-effort and idempotent: a missing or already-closed attempt is
     * reported as a result, never an error.
     *
     * @param int $quizid Quiz id.
     * @param int $userid User id whose attempt must be finished.
     * @return array{finished: bool, reason: string, attemptid?: int}
     */
    public static function finish_open_attempt(int $quizid, int $userid): array {
        global $CFG;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $attempts = quiz_get_user_attempts($quizid, $userid, 'unfinished', true);

        // Pick the latest in-progress attempt (defensive: there is normally one).
        $target = null;
        foreach ($attempts as $attempt) {
            if (!empty($attempt->preview) || (int) $attempt->userid !== $userid) {
                continue;
            }
            if ($target === null || (int) $attempt->attempt > (int) $target->attempt) {
                $target = $attempt;
            }
        }

        if ($target === null) {
            return ['finished' => false, 'reason' => 'no_open_attempt'];
        }

        try {
            $attemptobj = \mod_quiz\quiz_attempt::create((int) $target->id);
            if ($attemptobj->is_finished()) {
                return [
                    'finished' => false,
                    'reason' => 'already_finished',
                    'attemptid' => (int) $target->id,
                ];
            }
            // Submit the persisted responses and finish grading, mirroring
            // core's time-up auto-submit. `processsubmitted = false`: there is
            // no answer payload in this server-side request, so the responses
            // already stored in the question engine are the ones submitted.
            // Moodle 5.x has the unified process_submit(); 4.2-4.5 only have
            // process_finish(), which submits the stored responses, finishes
            // grading and fires attempt_submitted.
            $now = time();
            if (method_exists($attemptobj, 'process_submit')) {
                $attemptobj->process_submit($now, false);
                $attemptobj->process_grade_submission($now);
            } else {
                $attemptobj->process_finish($now, false);
            }
        } catch (\Throwable $e) {
            debugging(
                'EthicLens finish_open_attempt failed for attempt ' . $target->id
                . ': ' . $e->getMessage(),
                DEBUG_DEVELOPER
            );
            return ['finished' => false, 'reason' => 'error', 'attemptid' => (int) $target->id];
        }

        return ['finished' => true, 'reason' => 'submitted', 'attemptid' => (int) $target->id];
    }
}
