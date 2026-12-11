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
 * AJAX endpoint: Relay student-scoped feed history from platform backend.
 *
 * Called by Tab 1 (proctoring.js) to avoid browser-side cross-origin calls.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../../../config.php');
require_once(__DIR__ . '/classes/api_client.php');

$quizid = required_param('quizid', PARAM_INT);
$cmid = required_param('cmid', PARAM_INT);
$courseid = required_param('courseid', PARAM_INT);
$runid = required_param('run_id', PARAM_ALPHANUMEXT);
$sincets = optional_param('since_ts', 0, PARAM_INT);

header('Content-Type: application/json; charset=utf-8');

try {
    require_sesskey();

    $cm = get_coursemodule_from_id('quiz', $cmid, $courseid, false, MUST_EXIST);
    $course = get_course($cm->course);
    require_login($course, false, $cm);
    $context = context_module::instance($cmid);
    require_capability('mod/quiz:attempt', $context);

    if ((int) $cm->instance !== $quizid) {
        throw new moodle_exception('invalidcoursemodule');
    }

    if ((int) $cm->course !== $courseid) {
        throw new moodle_exception('invalidcoursemodule');
    }

    global $DB, $SESSION, $USER;
    $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $quizid]);
    if (empty($record) || empty($record->enabled)) {
        throw new moodle_exception('error_not_enabled', 'quizaccess_ethiclens');
    }

    // Cross-check SESSION bootstrap so a logged-in student cannot request
    // history of an arbitrary run_id that is not bound to their
    // active EthicLens session for this quiz.
    $session = $SESSION->ethiclens_sessions[$quizid] ?? null;
    if (empty($session) || empty($session['token'])) {
        throw new moodle_exception('error_setup_required', 'quizaccess_ethiclens');
    }
    $sessionrunid = '';
    if (!empty($session['run_id'])) {
        $sessionrunid = (string) $session['run_id'];
    }
    if ($sessionrunid !== '' && $sessionrunid !== $runid) {
        throw new moodle_exception('error_setup_required', 'quizaccess_ethiclens');
    }
    if (!empty($session['courseid']) && (int) $session['courseid'] !== $courseid) {
        throw new moodle_exception('error_setup_required', 'quizaccess_ethiclens');
    }

    $studentidentity = 'student-' . (int) $USER->id;

    if ($sincets < 0) {
        $sincets = 0;
    }

    $response = \quizaccess_ethiclens\api_client::get_student_feed_history(
        $runid,
        $studentidentity,
        200,
        $sincets,
    );

    if (!$response['success']) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => get_string('error_internal', 'quizaccess_ethiclens'),
        ]);
        return;
    }

    echo json_encode([
        'success' => true,
        'data' => $response['data'] ?? ['results' => [], 'count' => 0],
    ]);
} catch (Exception $e) {
    debugging('EthicLens ajax_chat_history exception: ' . $e->getMessage(), DEBUG_DEVELOPER);
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => get_string('error_internal', 'quizaccess_ethiclens'),
    ]);
}
