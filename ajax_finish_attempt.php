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
 * AJAX endpoint: submit the student's open attempt on a production proctor expel.
 *
 * Called by the proctoring.js AMD module (Tab 1), which owns the LiveKit client
 * during the exam: on a production proctor expel it receives the `expelled` end
 * directly, so it — not the Tab-2 monitor — triggers the submit (a Tab-2 relay
 * can be dropped mid-navigation, leaving the attempt open forever).
 *
 * A production expel keeps the attempt blocked and unsupervised, so the attempt
 * must be consumed: this endpoint finishes it with the responses already
 * persisted, via core's `quiz_attempt::process_submit()` +
 * `process_grade_submission()` (the same pair core uses for a time-up
 * auto-submit; `process_finish()` is a deprecated wrapper). It intentionally
 * does NOT use processattempt.php, which would redirect the student away from
 * the blocking overlay.
 *
 * Best-effort and idempotent: no open attempt (or one already finished) is
 * reported as a no-op result, never an error. The endpoint never trusts a
 * client-supplied user or attempt id — it acts strictly on the session user's
 * own unfinished attempt for the given quiz.
 *
 * Required params (POST):
 *   - quizid: The quiz ID
 *   - cmid: The course module ID
 *   - courseid: The course ID
 *   - sesskey: Moodle session key (CSRF protection)
 *
 * Returns JSON: {"success": true, "data": {finished, reason}} or
 * {"success": false, "error": "..."}
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../../../config.php');
require_once(__DIR__ . '/classes/observer.php');

$quizid = required_param('quizid', PARAM_INT);
$cmid = required_param('cmid', PARAM_INT);
$courseid = required_param('courseid', PARAM_INT);

header('Content-Type: application/json; charset=utf-8');

try {
    // Validate session key (CSRF protection).
    require_sesskey();

    // Validate course module and require login to ensure the user has
    // permission to access this specific quiz at this specific time.
    $cm = get_coursemodule_from_id('quiz', $cmid, $courseid, false, MUST_EXIST);
    $course = get_course($cm->course);
    require_login($course, false, $cm);
    $context = context_module::instance($cmid);
    require_capability('mod/quiz:attempt', $context);

    // Verify the course module matches the quiz id to prevent cross-quiz tampering.
    if ((int) $cm->instance !== $quizid) {
        throw new moodle_exception('invalidcoursemodule');
    }

    // Verify proctoring is enabled for this quiz.
    global $DB, $USER;
    $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $quizid]);
    if (empty($record) || empty($record->enabled)) {
        throw new moodle_exception('error_not_enabled', 'quizaccess_ethiclens');
    }

    // Resolve the attempt server-side from the session user: a student can only
    // submit their own open attempt for this quiz.
    $result = \quizaccess_ethiclens\observer::finish_open_attempt($quizid, (int) $USER->id);

    echo json_encode([
        'success' => true,
        'data' => $result,
    ]);
} catch (Exception $e) {
    debugging('EthicLens ajax_finish_attempt exception: ' . $e->getMessage(), DEBUG_DEVELOPER);
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => get_string('error_internal', 'quizaccess_ethiclens'),
    ]);
}
