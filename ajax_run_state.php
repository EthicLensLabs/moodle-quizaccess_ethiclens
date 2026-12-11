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
 * AJAX endpoint: resolve whether the supervision run is still open (ADR-0026).
 *
 * Called by the student SDK on an intentional LiveKit disconnect that resolves
 * to `disconnected`: `ROOM_DELETED`, `ROOM_CLOSED` and `PARTICIPANT_REMOVED`
 * (the room is gone) plus `CLIENT_INITIATED` (self-initiated leave; today not
 * reachable while the page is visible — teardown removes the room listeners
 * before disconnecting). Recoverable disconnects (SERVER_SHUTDOWN,
 * STATE_MISMATCH, …) go through the SDK's reconnect loop and never reach here.
 *
 * If the run is closed, the server sets a persistent SESSION flag so Tab 2
 * stays blocked even after a reload (the Tab-2 exemption in rule.php consults
 * it); the client also keeps Tab 2 locked. Failures are surfaced as `unknown`
 * (the SDK treats them as closed — fail-closed); the attempt-page fallback does
 * NOT block on `unknown` (a transient backend error must not lock every
 * question reload).
 *
 * Required params (POST):
 *   - quizid: The quiz ID
 *   - cmid: The course module ID
 *   - courseid: The course ID
 *   - sesskey: Moodle session key (CSRF protection)
 *
 * Returns JSON: {"success": true, "state": "open"|"closed"|"unknown"}.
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
    require_sesskey();

    $cm = get_coursemodule_from_id('quiz', $cmid, $courseid, false, MUST_EXIST);
    $course = get_course($cm->course);
    require_login($course, false, $cm);
    $context = context_module::instance($cmid);
    require_capability('mod/quiz:attempt', $context);

    if ((int) $cm->instance !== $quizid) {
        throw new moodle_exception('invalidcoursemodule');
    }

    global $DB, $SESSION;
    $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $quizid]);
    if (empty($record) || empty($record->enabled)) {
        throw new moodle_exception('error_not_enabled', 'quizaccess_ethiclens');
    }

    $start = $SESSION->ethiclens_start_issued[$quizid] ?? null;
    $runkey = (string) ($start['run_key'] ?? '');
    if ($runkey === '') {
        // No server-issued marker: there is no run to resolve. Do not block.
        echo json_encode(['success' => true, 'state' => 'open']);
        return;
    }

    $state = \quizaccess_ethiclens\api_client::run_gate_state($runkey);
    if ($state === 'closed') {
        $SESSION->ethiclens_run_closed[$quizid] = true;
    }
    echo json_encode(['success' => true, 'state' => $state]);
} catch (Exception $e) {
    debugging('EthicLens ajax_run_state exception: ' . $e->getMessage(), DEBUG_DEVELOPER);
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'state' => 'unknown',
        'error' => get_string('error_internal', 'quizaccess_ethiclens'),
    ]);
}
