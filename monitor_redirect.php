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
 * Redirect to the EthicLens proctor dashboard.
 *
 * This page is called when a teacher clicks "Monitor Exam" on the quiz view page.
 * It requests a proctor token from the backend API and redirects the teacher to
 * the frontend dashboard URL.
 *
 * Required params:
 *   - quizid: The quiz ID
 *   - cmid: The course module ID (for capability checks)
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

require_once(__DIR__ . '/../../../../config.php');

$quizid = required_param('quizid', PARAM_INT);
$cmid = required_param('cmid', PARAM_INT);

// Validate course module and require login.
$cm = get_coursemodule_from_id('quiz', $cmid, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, false, $cm);

// Check capability — only teachers/admins can monitor.
/** @var \context $context */
$context = context_module::instance($cmid);
if (!$context) {
    throw new moodle_exception('invalidcoursemodule');
}
require_capability('mod/quiz:manage', $context);

// Verify course module matches quiz id to prevent cross-quiz tampering.
if ((int) $cm->instance !== $quizid) {
    throw new moodle_exception('invalidcoursemodule');
}

// This page opens or creates the active execution and sends the quiz roster
// to the external service, so it must reject requests without a session key.
confirm_sesskey();

global $USER, $OUTPUT, $PAGE, $DB;

// No-session notice (ADR-0023 §6). With no active run, opening the dashboard
// would create an empty one; instead tell the teacher there is no active
// session and let them choose to review previous sessions or to continue and
// start one. The state is read here, at click time (never at render time), so
// a session that started while the quiz page sat open is respected and the
// dashboard opens directly. `confirm=1` is the "continue" choice, appended by
// the notice's Continue action.
//
// The local active row is only a hint: it is created on every start/monitor
// and released lazily, so it can outlive the backend run. has_active_session()
// confirms it against the backend (closing a stale row whose run is already
// closed) before deciding, so a stale row does not silently send the teacher to
// an empty run. If the backend is unreachable it falls back to the local hint.
$confirmed = optional_param('confirm', 0, PARAM_INT);
if (!$confirmed && !\quizaccess_ethiclens\execution_service::has_active_session($quizid)) {
    $sessionsurl = new moodle_url('/mod/quiz/accessrule/ethiclens/executions.php', [
        'quizid' => $quizid,
        'cmid' => $cmid,
    ]);
    $continueurl = new moodle_url('/mod/quiz/accessrule/ethiclens/monitor_redirect.php', [
        'quizid' => $quizid,
        'cmid' => $cmid,
        'confirm' => 1,
        'sesskey' => sesskey(),
    ]);

    $PAGE->set_url(new moodle_url('/mod/quiz/accessrule/ethiclens/monitor_redirect.php', [
        'quizid' => $quizid,
        'cmid' => $cmid,
    ]));
    $PAGE->set_context($context);
    $PAGE->set_title(get_string('monitor_exam', 'quizaccess_ethiclens'));
    $PAGE->set_heading(get_string('monitor_exam', 'quizaccess_ethiclens'));

    // Everything stays in the current tab (ADR-0023 §6): Continue opens the
    // dashboard here and Previous sessions navigates here too. Nothing opens a
    // new tab automatically; Ctrl+click the Monitor link if one is wanted.
    // Moodle 4.5+ provides the namespaced single_button; older supported
    // branches (4.2-4.4) only have the legacy global class. Keep one plugin
    // version working across the whole supported range.
    if (class_exists('\\core\\output\\single_button')) {
        $continuebutton = new \core\output\single_button(
            $continueurl,
            get_string('continue'),
            'get',
            \core\output\single_button::BUTTON_PRIMARY
        );
    } else {
        $continuebutton = new \single_button(
            $continueurl,
            get_string('continue'),
            'get',
            \single_button::BUTTON_PRIMARY
        );
    }

    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        get_string('monitor_no_active_message', 'quizaccess_ethiclens'),
        $continuebutton,
        $sessionsurl,
        ['cancelstr' => get_string('sessions_previous', 'quizaccess_ethiclens')]
    );
    echo $OUTPUT->footer();
    exit;
}

// Get teacher info.
$teacherid = (int) $USER->id;
$teachername = fullname($USER);

// Best-effort proctor i18n catalog ingestion for durable analytics/export.
// Do not block dashboard flow if ingestion fails.
\quizaccess_ethiclens\api_client::ingest_proctor_i18n();

// Run-wide quiz timing for the supervisor token (ADR-0018): the latest close
// across every override, so the dashboard covers all students in the run. The
// backend owns the single TTL formula.
$quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
$timing = \quizaccess_ethiclens\session_ttl::effective_timing($quiz);

// Ephemeral PII map (real names) keyed by LiveKit identity.
$studentnames = \quizaccess_ethiclens\student_names::for_quiz($context, $quizid, $cm);

// Request proctor token from the backend.
// The plugin is the single authority for the active run_key (ADR-0016);
// get_or_create_active() creates the execution row if the dashboard is opened
// before any student starts.
$active = \quizaccess_ethiclens\execution_manager::get_or_create_active($quizid);
// Carried into the dashboard bootstrap so a server-side close can send the
// teacher back to the quiz to reopen supervision (ADR-0023 §6).
$quizviewurl = (new moodle_url('/mod/quiz/view.php', ['id' => $cmid]))->out(false);
$result = \quizaccess_ethiclens\api_client::get_proctor_token(
    $quizid,
    $active->run_key,
    $teacherid,
    $teachername,
    $studentnames,
    (int) $timing->timeclose,
    (int) $timing->grace,
    false,
    \core_date::get_user_timezone($USER),
    $quizviewurl,
    (int) $quiz->course
);

$dashboardurl = !empty($result['success']) && !empty($result['data']['dashboard_url'])
    ? (string) $result['data']['dashboard_url']
    : '';

if ($dashboardurl !== '' && \quizaccess_ethiclens\url_guard::is_trusted_dashboard_url($dashboardurl)) {
    // Redirect to the dashboard.
    redirect($dashboardurl);
}

if ($dashboardurl !== '') {
    debugging('EthicLens: refused untrusted dashboard URL on monitor redirect.', DEBUG_DEVELOPER);
}

// Error — redirect back to quiz with a generic or untrusted-URL message.
$errorkey = $dashboardurl !== '' ? 'error_untrusted_dashboard_url' : 'error_internal';
$quizurl = new moodle_url('/mod/quiz/view.php', ['id' => $cmid]);
redirect(
    $quizurl,
    get_string(
        'monitor_exam_error',
        'quizaccess_ethiclens',
        get_string($errorkey, 'quizaccess_ethiclens')
    ),
    null,
    \core\output\notification::NOTIFY_ERROR
);
