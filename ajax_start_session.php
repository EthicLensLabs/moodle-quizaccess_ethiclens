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
 * AJAX endpoint: Start a proctoring session securely via the server.
 *
 * Called by the proctoring.js AMD module. Acts as a proxy to the EthicLens
 * backend, preventing the instance token from being exposed to the browser.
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

    // Per-quiz practice mode: request a non-billable session. The backend is
    // authoritative and may degrade it to demo when the requirements are not
    // met (unclaimed instance or domain in test mode).
    $ispractice = !empty($record->practice_mode);

    // Per-user quiz Timing (ADR-0018 §1): each student's token is sized to
    // *their* effective close (user/group override or quiz default).
    $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
    $timing = \quizaccess_ethiclens\session_ttl::effective_timing($quiz, (int) $USER->id);

    // Call the server-to-server API client to start the session.
    // The api_client handles injecting the instance token securely.
    $response = \quizaccess_ethiclens\api_client::start_session(
        $USER->id,
        $quizid,
        $courseid,
        $ispractice,
        (int) $timing->timeclose,
        (int) $timing->grace
    );

    if ($response['success']) {
        global $SESSION;
        if (!isset($SESSION->ethiclens_start_issued)) {
            $SESSION->ethiclens_start_issued = [];
        }
        $activeexecution = \quizaccess_ethiclens\execution_manager::get_active($quizid);
        $SESSION->ethiclens_start_issued[$quizid] = [
            'cmid' => (int) $cmid,
            'time' => time(),
            'run_key' => $activeexecution ? $activeexecution->run_key : '',
            'run_id' => $response['data']['run_id'] ?? '',
            'block_id' => $response['data']['block_id'] ?? '',
            'mode' => $response['data']['mode'] ?? '',
            // Authoritative per-session limit (demo vs practice may differ).
            'max_duration' => (int) ($response['data']['max_duration'] ?? 0),
            // Single session token (ADR-0015 §8): issued at start and valid for
            // the whole session, so Tab 2 reuses it after unlock.
            'token' => (string) ($response['data']['livekit_token'] ?? ''),
            'room' => (string) ($response['data']['room_name'] ?? ''),
            'demo_expires_at' => (int) ($response['data']['demo_expires_at'] ?? 0),
            // Preflight lease deadline (ADR-0016): production reservations are
            // activated on the real attempt start, so the plugin blocks a Start
            // attempt once this deadline has passed (before Moodle creates the
            // attempt and starts the timer). Relative value -> local deadline.
            //
            // The backend omits `preflight_lease_seconds` once the block has
            // started (the lease only governs an un-started reservation). Absence
            // means "session already active", NOT "expired": store 0 so the gate
            // in prevent_access() is disabled.
            'preflight_lease_deadline' => isset($response['data']['preflight_lease_seconds'])
                ? time() + max(0, (int) $response['data']['preflight_lease_seconds'])
                : 0,
        ];

        // A fresh preflight opens a new reservation: clear any deferred-unlock
        // marker so the next attempt can activate its own block (ADR-0016).
        if (isset($SESSION->ethiclens_unlocked[$quizid])) {
            unset($SESSION->ethiclens_unlocked[$quizid]);
        }
        if (isset($SESSION->ethiclens_unlock_failed[$quizid])) {
            unset($SESSION->ethiclens_unlock_failed[$quizid]);
        }
        // A new Start is the documented recovery from a closed run (ADR-0026):
        // clear the closed-run block and its cached gate state.
        if (isset($SESSION->ethiclens_run_closed[$quizid])) {
            unset($SESSION->ethiclens_run_closed[$quizid]);
        }
        if (isset($SESSION->ethiclens_run_gate[$quizid])) {
            unset($SESSION->ethiclens_run_gate[$quizid]);
        }

        echo json_encode(isset($response['data']) && is_array($response['data']) ? [
            'success' => true,
            'data' => array_intersect_key(
                $response['data'],
                array_flip(\quizaccess_ethiclens\api_client::START_RESPONSE_FIELDS),
            ),
        ] : $response);

        // Flush response ASAP so ingest never blocks student flow.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            @flush();
        }

        // Best-effort catalog ingestion for durable analytics/export.
        // Keep proctor catalog decoupled in monitor_redirect.php.
        // Mobile catalog is already ingested inside start_session().
        try {
            \quizaccess_ethiclens\api_client::ingest_sdk_i18n();
            \quizaccess_ethiclens\api_client::ingest_plugin_i18n();
        } catch (Exception $ingestexception) {
            debugging('EthicLens post-response ingest exception: ' . $ingestexception->getMessage(), DEBUG_DEVELOPER);
        }

        return;
    } else {
        debugging('EthicLens start_session failed: ' . ($response['error'] ?? 'unknown'), DEBUG_DEVELOPER);
        // The api_client::start_session call already maps backend codes to
        // friendly strings (quota, room full, run closed...); forward the real
        // error and HTTP status instead of masking it as a generic internal
        // error.
        $httpcode = (int) ($response['http_code'] ?? 0);
        http_response_code(($httpcode >= 400 && $httpcode < 500) ? $httpcode : 400);
        echo json_encode([
            'success' => false,
            'error' => $response['error'] ?? get_string('error_internal', 'quizaccess_ethiclens'),
            // Raw backend code for targeted handling (e.g. REVOCATION_PENDING).
            'error_code' => $response['error_code'] ?? '',
        ]);
    }
} catch (Exception $e) {
    debugging('EthicLens ajax_start_session exception: ' . $e->getMessage(), DEBUG_DEVELOPER);
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => get_string('error_internal', 'quizaccess_ethiclens'),
    ]);
}
