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
 * Moodle quiz Timing resolver for the EthicLens session TTL (ADR-0018).
 *
 * The plugin is the only component that can resolve Moodle's effective quiz
 * timing (overrides live in Moodle's DB). It does NOT compute a TTL: the
 * backend owns the single TTL formula (ADR-0018 §2). This class only returns
 * the resolved `timeclose` plus the overdue grace for the role:
 *
 * - student (per-user): `quiz_update_effective_access($quiz, $userid)` applies
 *   Moodle's exact precedence (user override > most permissive group
 *   combination > quiz default).
 * - supervisor (run-wide): the maximum close across all overrides, because the
 *   dashboard must cover every student in the run (0 = unlimited).
 *
 * `timeopen` and `timelimit` do not bound the run (ADR-0018 §1).
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

namespace quizaccess_ethiclens;

/**
 * Resolves the Moodle quiz timing sent to the backend.
 */
class session_ttl {
    /**
     * Resolve the effective timeclose (including overrides) and grace period.
     *
     * @param \stdClass $quiz A quiz record (needs id, course, timeclose,
     *     overduehandling, graceperiod).
     * @param int $userid Optional user id for per-user Timing. 0 resolves the
     *     run-wide bound (latest close across overrides).
     * @return \stdClass Object with `timeclose` (0 = unlimited) and `grace`.
     */
    public static function effective_timing(\stdClass $quiz, int $userid = 0): \stdClass {
        $grace = (($quiz->overduehandling ?? '') === 'graceperiod')
            ? max(0, (int) ($quiz->graceperiod ?? 0))
            : 0;

        $timeclose = ($userid > 0)
            ? self::user_timeclose($quiz, $userid)
            : self::run_wide_timeclose($quiz);

        return (object) [
            'timeclose' => $timeclose,
            'grace' => $grace,
        ];
    }

    /**
     * Per-user effective close, mirroring Moodle's own override precedence.
     *
     * @param \stdClass $quiz A quiz record.
     * @param int $userid Moodle user id.
     * @return int Effective timeclose in epoch seconds (0 = unlimited).
     */
    private static function user_timeclose(\stdClass $quiz, int $userid): int {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');

        $access = quiz_update_effective_access(clone $quiz, $userid);
        return max(0, (int) ($access->timeclose ?? 0));
    }

    /**
     * Run-wide effective close: the latest close across all overrides.
     *
     * A value of 0 means "unlimited" and disables the close bound entirely.
     *
     * @param \stdClass $quiz A quiz record.
     * @return int Effective timeclose in epoch seconds (0 = unlimited).
     */
    private static function run_wide_timeclose(\stdClass $quiz): int {
        global $DB;

        $timeclose = (int) ($quiz->timeclose ?? 0);
        $closeunlimited = ($timeclose === 0);

        $overrides = $DB->get_records(
            'quiz_overrides',
            ['quiz' => $quiz->id],
            '',
            'id, timeclose'
        );

        foreach ($overrides as $override) {
            if ($override->timeclose === null) {
                continue;
            }
            $close = (int) $override->timeclose;
            if ($close === 0) {
                $closeunlimited = true;
            } else if (!$closeunlimited) {
                $timeclose = max($timeclose, $close);
            }
        }

        return $closeunlimited ? 0 : $timeclose;
    }
}
