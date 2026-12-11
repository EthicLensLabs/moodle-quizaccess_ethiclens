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
 * AJAX endpoint: mark proctoring as ready for a quiz.
 *
 * Called by the proctoring.js AMD module after the EthicLens SDK
 * has successfully initialised (camera, screen share, LiveKit connected).
 * Sets a SESSION flag so that prevent_access() allows the student through
 * on the next page load.
 *
 * Required params (POST):
 *   - quizid: The quiz ID
 *   - cmid: The course module ID
 *   - courseid: The course ID
 *   - sesskey: Moodle session key (CSRF protection)
 *
 * Optional params (POST):
 *   - token: LiveKit token (stored in session for Tab 2)
 *   - room: LiveKit room name (stored in session for Tab 2)
 *
 * Returns JSON: {"success": true} or {"success": false, "error": "..."}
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
$token = optional_param('token', '', PARAM_TEXT);
$room = optional_param('room', '', PARAM_TEXT);

header('Content-Type: application/json; charset=utf-8');

try {
    // Validate session key (CSRF protection).
    require_sesskey();

    // Validate course module and require login.
    $cm = get_coursemodule_from_id('quiz', $cmid, $courseid, false, MUST_EXIST);
    $course = get_course($cm->course);
    require_login($course, false, $cm);
    $context = context_module::instance($cmid);
    require_capability('mod/quiz:attempt', $context);

    if (core_text::strlen($token) > 4096 || core_text::strlen($room) > 255) {
        throw new moodle_exception('invalidparameter');
    }

    // Verify course module matches quiz id to prevent cross-quiz tampering.
    if ((int) $cm->instance !== $quizid) {
        throw new moodle_exception('invalidcoursemodule');
    }

    // Verify proctoring is enabled for this quiz.
    global $DB, $SESSION;
    $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $quizid]);
    if (empty($record) || empty($record->enabled)) {
        throw new moodle_exception('error_not_enabled', 'quizaccess_ethiclens');
    }

    // Ensure a server-issued session start exists before allowing ready flag.
    $start = $SESSION->ethiclens_start_issued[$quizid] ?? null;
    if (empty($start) || empty($start['cmid']) || (int) $start['cmid'] !== $cmid) {
        throw new moodle_exception('error_setup_required', 'quizaccess_ethiclens');
    }

    // Reject stale start markers (30-minute TTL).
    if ((time() - ($start['time'] ?? 0)) > 1800) {
        unset($SESSION->ethiclens_start_issued[$quizid]);
        throw new moodle_exception('error_setup_required', 'quizaccess_ethiclens');
    }

    $runkey = (string) ($start['run_key'] ?? '');
    if ($runkey === '') {
        unset($SESSION->ethiclens_start_issued[$quizid]);
        throw new moodle_exception('error_setup_required', 'quizaccess_ethiclens');
    }

    // Source of truth: the mode returned by start_session, not the client.
    $mode = (string) ($start['mode'] ?? '');

    // ADR-0026: the run may have closed since start (proctor, auto-close or
    // Moodle). Gate before Moodle creates the attempt so a late student never
    // starts into a closed run's (agentless) room. Fail closed with a short
    // retry on backend errors.
    $rungate = \quizaccess_ethiclens\api_client::run_gate_state($runkey);
    if ($rungate !== 'open') {
        // Force a fresh setup: a new Start can rotate an idle-closed run.
        unset($SESSION->ethiclens_start_issued[$quizid]);
        if ($rungate === 'closed') {
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => get_string('error_session_closed', 'quizaccess_ethiclens'),
            ]);
        } else {
            http_response_code(503);
            echo json_encode([
                'success' => false,
                'error' => get_string('error_setup_required', 'quizaccess_ethiclens'),
            ]);
        }
        return;
    }

    // ADR-0016: `unlock` means "the participant can answer" (attempt active),
    // not "the preflight wizard finished". For billable (production) sessions
    // Moodle may still render a start-attempt confirmation page after Tab 2
    // opens (e.g. quizzes with a time limit), so activating the block here
    // would bill an attempt that may never start. The deferred unlock is
    // emitted by the `attempt_started` observer when the attempt is actually
    // created (plus an attempt-page retry fallback). Non-billable demo/practice
    // keep activating at ready time, since their window is functional, not
    // billed.
    if ($mode === 'production') {
        $unlock = ['success' => true, 'data' => []];
        // The attempt may already exist (e.g. a new supervised session started
        // after the block cap left the previous attempt open, or a Tab-1
        // preflight re-run while the attempt is in progress). In that case the
        // deferred unlock (attempt_started observer / attempt.php render
        // fallback) never fires again, so activate the reservation now: the
        // attempt is already in progress, so billing it is correct.
        if (\quizaccess_ethiclens\observer::has_unfinished_attempt($quizid, (int) $USER->id)) {
            if (!\quizaccess_ethiclens\observer::unlock_billable_reservation($quizid)) {
                // Fail-closed, mirroring the non-billable branch below: a lost
                // reservation must send the student back to redo the setup.
                if (!empty($SESSION->ethiclens_unlock_failed[$quizid])) {
                    unset($SESSION->ethiclens_start_issued[$quizid]);
                }
                debugging(
                    'EthicLens deferred production unlock failed at ready for quiz ' . $quizid,
                    DEBUG_DEVELOPER
                );
                throw new moodle_exception('error_setup_required', 'quizaccess_ethiclens');
            }
        }
    } else {
        $unlock = \quizaccess_ethiclens\api_client::unlock_session_with_retry(
            $runkey,
            (int) $USER->id,
            !empty($start['block_id']) ? (string) $start['block_id'] : null,
            $mode
        );
        if (empty($unlock['success'])) {
            if (($unlock['http_code'] ?? 0) === 409 && ($unlock['error'] ?? '') === 'NO_ACTIVE_RESERVATION') {
                // Reservation lost: the student must restart the flow.
                unset($SESSION->ethiclens_start_issued[$quizid]);
            }
            debugging(
                'EthicLens unlock failed: ' . ($unlock['error'] ?? 'unknown')
                . ' (http ' . ($unlock['http_code'] ?? 0) . ')',
                DEBUG_DEVELOPER
            );
            throw new moodle_exception('error_setup_required', 'quizaccess_ethiclens');
        }
    }

    // Single session token (ADR-0015 §8): unlock no longer returns a token.
    // Tab 2 reuses the token issued at start (server-side, never the client).
    $token = (string) ($start['token'] ?? $token);

    // Set the session flag so prevent_access() allows through on next load.
    if (!isset($SESSION->ethiclenscheckedquizzes)) {
        $SESSION->ethiclenscheckedquizzes = [];
    }
    $SESSION->ethiclenscheckedquizzes[$quizid] = true;

    // Store LiveKit session data for Tab 2 if provided.
    if (!empty($token)) {
        if (!isset($SESSION->ethiclens_sessions)) {
            $SESSION->ethiclens_sessions = [];
        }
        $SESSION->ethiclens_sessions[$quizid] = [
            'token' => $token,
            'room' => $unlock['data']['room_name'] ?? ($start['room'] ?? $room),
            'run_id' => $unlock['data']['run_id'] ?? ($start['run_id'] ?? ''),
            // Session identity for Tab-2 liveness validation: a stale popup
            // from a previous attempt must not be mistaken for the current one.
            'block_id' => (string) ($unlock['data']['block_id'] ?? ($start['block_id'] ?? '')),
            'courseid' => (int) $courseid,
            'mode' => $unlock['data']['mode'] ?? $mode,
            'demo_expires_at' => (int) ($unlock['data']['demo_expires_at'] ?? ($start['demo_expires_at'] ?? 0)),
            // Authoritative per-session limit (demo vs practice may differ).
            'max_duration' => (int) ($unlock['data']['max_duration'] ?? ($start['max_duration'] ?? 0)),
            'time' => time(),
        ];
    }

    // Return the authoritative session scope so Tab 1 can refresh an
    // already-open Tab 2 (its overlay countdown would otherwise keep the
    // previous session's expiry after a re-start).
    $storedscope = $SESSION->ethiclens_sessions[$quizid] ?? [];

    // Server-authoritative "is there an open attempt for this user?". Tab 1 uses
    // it to tell a stale popup whose attempt was already finished (e.g. a
    // production proctor expel auto-submitted it) from a still-open attempt it
    // must resume in place. Moodle drops a finished attempt from the
    // 'unfinished' status, so this is false once the attempt is submitted.
    $hasopenattempt = \quizaccess_ethiclens\observer::has_unfinished_attempt(
        $quizid,
        (int) $USER->id
    );

    echo json_encode([
        'success' => true,
        'data' => [
            'mode' => (string) ($storedscope['mode'] ?? $mode),
            'max_duration' => (int) ($storedscope['max_duration'] ?? ($start['max_duration'] ?? 0)),
            'demo_expires_at' => (int) ($storedscope['demo_expires_at'] ?? 0),
            'has_open_attempt' => $hasopenattempt,
        ],
    ]);
} catch (Exception $e) {
    debugging('EthicLens ajax_proctoring_ready exception: ' . $e->getMessage(), DEBUG_DEVELOPER);
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => get_string('error_internal', 'quizaccess_ethiclens'),
    ]);
}
