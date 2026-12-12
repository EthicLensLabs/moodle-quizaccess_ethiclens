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
 * Execution table manager (ADR-0016 run_key authority).
 *
 * The plugin is the single authority for the active run_key of a quiz. One
 * active execution per quiz is enforced by a nullable unique key
 * (`active_quizid` = quizid while active, NULL when closed), which emulates
 * the partial unique constraint `(quiz, status='active')` on Moodle DBs.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

namespace quizaccess_ethiclens;

/**
 * Manages `quizaccess_ethiclens_exec` rows.
 */
class execution_manager {
    /** @var string Table name. */
    const TABLE = 'quizaccess_ethiclens_exec';
    /** @var string Active status. */
    const STATUS_ACTIVE = 'active';
    /** @var string Closed (terminal) status. */
    const STATUS_CLOSED = 'closed';
    /** @var string Safe CSPRNG alphabet (no ambiguous characters). */
    const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';
    /** @var int Maximum run_key length (ADR-0016). */
    const RUN_KEY_MAX_LENGTH = 32;

    /**
     * Generate an opaque run_key (CSPRNG, [A-Za-z0-9_-], max 32 chars).
     *
     * @param int $length
     * @return string
     */
    public static function generate_run_key(int $length = self::RUN_KEY_MAX_LENGTH): string {
        $length = max(1, min($length, self::RUN_KEY_MAX_LENGTH));
        $max = strlen(self::ALPHABET) - 1;
        $key = '';
        for ($i = 0; $i < $length; $i++) {
            $key .= self::ALPHABET[random_int(0, $max)];
        }
        return $key;
    }

    /**
     * Return the active execution for a quiz, if any.
     *
     * @param int $quizid
     * @return \stdClass|null
     */
    public static function get_active(int $quizid): ?\stdClass {
        global $DB;

        // Filter on the real uniqueness key (`active_quizid` = quizid while
        // active, NULL when closed) so the lookup is deterministic even if two
        // active rows ever coexisted; `quizid`/`status` stay as defence in
        // depth and `ORDER BY id DESC` picks the most recent one.
        $records = $DB->get_records(
            self::TABLE,
            [
                'quizid' => $quizid,
                'active_quizid' => $quizid,
                'status' => self::STATUS_ACTIVE,
            ],
            'id DESC',
            '*',
            0,
            1
        );
        return $records ? reset($records) : null;
    }

    /**
     * Get or create the active execution for a quiz ("whoever arrives first").
     *
     * @param int $quizid
     * @return \stdClass
     */
    public static function get_or_create_active(int $quizid): \stdClass {
        global $DB;

        $active = self::get_active($quizid);
        if ($active !== null) {
            return $active;
        }

        $now = time();
        $record = (object) [
            'quizid' => $quizid,
            'run_key' => self::generate_run_key(),
            'status' => self::STATUS_ACTIVE,
            'active_quizid' => $quizid,
            'timecreated' => $now,
            'timemodified' => $now,
        ];

        try {
            $record->id = $DB->insert_record(self::TABLE, $record);
            return $record;
        } catch (\dml_write_exception $e) {
            // Concurrent creation: re-read the winner (unique active_quizid).
            $active = self::get_active($quizid);
            if ($active !== null) {
                return $active;
            }
            throw $e;
        }
    }

    /**
     * Find an execution by (quizid, run_key).
     *
     * The run_key is unique per quiz only; after a backup restore the same
     * value may exist in another quiz, so lookups are always quiz-scoped.
     *
     * @param int $quizid
     * @param string $runkey
     * @return \stdClass|null
     */
    public static function get_by_run_key(int $quizid, string $runkey): ?\stdClass {
        global $DB;

        $record = $DB->get_record(self::TABLE, [
            'quizid' => $quizid,
            'run_key' => $runkey,
        ]);
        return $record ?: null;
    }

    /**
     * Close the active execution and create a new one with a fresh run_key.
     *
     * This is the run_key rotation primitive: it backs the server-authoritative
     * auto-heal (rotate on `RUN_CLOSED`, ADR-0023 §7). The former teacher-facing
     * "Restart" action is deprecated; this primitive is kept.
     *
     * Last-writer wins: on a concurrent rotation the loser re-reads the active
     * row instead of diverging.
     *
     * @param int $quizid
     * @return \stdClass The new active execution.
     */
    public static function rotate_run_key(int $quizid): \stdClass {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $now = time();

        $active = self::get_active($quizid);
        if ($active !== null) {
            $active->status = self::STATUS_CLOSED;
            $active->active_quizid = null;
            $active->timemodified = $now;
            $DB->update_record(self::TABLE, $active);
        }

        $new = (object) [
            'quizid' => $quizid,
            'run_key' => self::generate_run_key(),
            'status' => self::STATUS_ACTIVE,
            'active_quizid' => $quizid,
            'timecreated' => $now,
            'timemodified' => $now,
        ];

        try {
            $new->id = $DB->insert_record(self::TABLE, $new);
        } catch (\dml_write_exception $e) {
            $transaction->rollback($e);
            $active = self::get_active($quizid);
            if ($active !== null) {
                return $active;
            }
            throw $e;
        }

        $transaction->allow_commit();
        return $new;
    }

    /**
     * Persist the backend run UUID on the active execution (ADR-0023 §7).
     *
     * Called right after an auto-heal rotation, when the retried
     * start/proctor-token response carries the run_id. Best-effort: no active
     * row means nothing to update. Avoids an extra batch call on that path.
     *
     * @param int $quizid
     * @param string $sessionid Backend ExamRun UUID.
     * @return void
     */
    public static function set_active_session_id(int $quizid, string $sessionid): void {
        global $DB;

        if ($sessionid === '') {
            return;
        }
        $active = self::get_active($quizid);
        if ($active === null) {
            return;
        }
        $active->session_id = $sessionid;
        $active->timemodified = time();
        $DB->update_record(self::TABLE, $active);
    }

    /**
     * List executions for a quiz (active first, then most recent).
     *
     * @param int $quizid
     * @return \stdClass[]
     */
    public static function list_for_quiz(int $quizid): array {
        global $DB;

        return $DB->get_records(
            self::TABLE,
            ['quizid' => $quizid],
            'timecreated DESC'
        );
    }
}
