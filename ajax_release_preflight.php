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
 * AJAX endpoint: Release a reserved preflight block on student cancel.
 *
 * Called by the proctoring.js AMD module when the student presses "Cancel" in
 * the preflight wizard. Acts as a proxy to the EthicLens backend, preventing
 * the instance token from being exposed to the browser.
 *
 * Required params (POST):
 *   - quizid: The quiz ID
 *   - cmid: The course module ID
 *   - courseid: The course ID
 *   - sesskey: Moodle session key (CSRF protection)
 *
 * Returns JSON: {"success": true, "data": {...}} or {"success": false, "error": "..."}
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

    // Verify course module matches quiz id to prevent cross-quiz tampering.
    if ((int) $cm->instance !== $quizid) {
        throw new moodle_exception('invalidcoursemodule');
    }

    // Verify proctoring is enabled for this quiz.
    global $DB, $USER;
    $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $quizid]);
    if (empty($record) || empty($record->enabled)) {
        throw new moodle_exception('error_not_enabled', 'quizaccess_ethiclens');
    }

    // Resolve the active execution server-side: never trust a client-supplied
    // run key, and use the current user so a student can only release their
    // own reservation.
    $activeexecution = \quizaccess_ethiclens\execution_manager::get_active($quizid);
    if ($activeexecution === null) {
        echo json_encode([
            'success' => true,
            'data' => ['released' => false, 'reason' => 'no_active_execution'],
        ]);
        return;
    }

    $response = \quizaccess_ethiclens\api_client::release_preflight(
        $activeexecution->run_key,
        (int) $USER->id
    );

    if ($response['success']) {
        echo json_encode([
            'success' => true,
            'data' => $response['data'] ?? [],
        ]);
    } else {
        debugging('EthicLens release_preflight failed: ' . ($response['error'] ?? 'unknown'), DEBUG_DEVELOPER);
        // Forward the real error and HTTP status instead of masking it.
        $httpcode = (int) ($response['http_code'] ?? 0);
        http_response_code(($httpcode >= 400 && $httpcode < 500) ? $httpcode : 400);
        echo json_encode([
            'success' => false,
            'error' => $response['error'] ?? get_string('error_internal', 'quizaccess_ethiclens'),
            'error_code' => $response['error_code'] ?? '',
        ]);
    }
} catch (Exception $e) {
    debugging('EthicLens ajax_release_preflight exception: ' . $e->getMessage(), DEBUG_DEVELOPER);
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => get_string('error_internal', 'quizaccess_ethiclens'),
    ]);
}
