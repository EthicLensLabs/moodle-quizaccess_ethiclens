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
 * Execution list for a quiz (ADR-0016).
 *
 * Shows the sessions (active and closed) of a quiz, letting a teacher with the
 * quiz management capability open the dashboard, close the active session,
 * review a closed one, or delete its data early. A new session starts lazily
 * on the next start/monitor (there is no manual restart); runs without student
 * activity or already purged are labelled, not dropped (ADR-0023 §5/§7,
 * ADR-0024).
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

require_once(__DIR__ . '/../../../../config.php');
require_once(__DIR__ . '/classes/api_client.php');

$quizid = required_param('quizid', PARAM_INT);
$cmid = required_param('cmid', PARAM_INT);

$cm = get_coursemodule_from_id('quiz', $cmid, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, false, $cm);

$context = context_module::instance($cmid);
require_capability('mod/quiz:manage', $context);

// Verify course module matches quiz id to prevent cross-quiz tampering
// (same guard as ajax_start_session.php / ajax_proctoring_ready.php).
if ((int) $cm->instance !== $quizid) {
    throw new moodle_exception('invalidcoursemodule');
}

global $USER, $OUTPUT, $PAGE;

$PAGE->set_url(new moodle_url('/mod/quiz/accessrule/ethiclens/executions.php', [
    'quizid' => $quizid,
    'cmid' => $cmid,
]));
$PAGE->set_context($context);
$PAGE->set_title(get_string('sessions_title', 'quizaccess_ethiclens'));
$PAGE->set_heading(get_string('sessions_title', 'quizaccess_ethiclens'));

$notice = null;
$noticetype = 'notifyproblem';

$action = optional_param('action', '', PARAM_ALPHANUMEXT);
if ($action !== '' && confirm_sesskey()) {
    $actor = 'proctor-' . (int) $USER->id;
    if ($action === 'purge') {
        // Destructive and irreversible: confirm with the native Moodle page
        // before deleting anything (ADR-0024 §5).
        $purgerunkey = optional_param('run_key', '', PARAM_ALPHANUMEXT);
        $purgeexecution = \quizaccess_ethiclens\execution_manager::get_by_run_key($quizid, $purgerunkey);
        if ($purgeexecution === null || $purgeexecution->status !== \quizaccess_ethiclens\execution_manager::STATUS_CLOSED) {
            $notice = get_string('sessions_purge_error_not_found', 'quizaccess_ethiclens');
            $noticetype = 'notifyproblem';
        } else {
            $continueurl = new moodle_url('/mod/quiz/accessrule/ethiclens/executions.php', [
                'quizid' => $quizid,
                'cmid' => $cmid,
                'action' => 'purge_do',
                'run_key' => $purgeexecution->run_key,
                'sesskey' => sesskey(),
            ]);
            $cancelurl = new moodle_url('/mod/quiz/accessrule/ethiclens/executions.php', [
                'quizid' => $quizid,
                'cmid' => $cmid,
            ]);
            echo $OUTPUT->header();
            echo $OUTPUT->confirm(
                get_string('sessions_purge_confirm', 'quizaccess_ethiclens'),
                $continueurl,
                $cancelurl
            );
            echo $OUTPUT->footer();
            exit;
        }
    } else if ($action === 'close') {
        $result = \quizaccess_ethiclens\execution_service::close_execution($quizid, $actor);
        $notice = !empty($result['success'])
            ? get_string('sessions_close_ok', 'quizaccess_ethiclens')
            : get_string('sessions_close_failed', 'quizaccess_ethiclens', $result['error'] ?? '');
        $noticetype = !empty($result['success']) ? 'notifysuccess' : 'notifyproblem';
    } else if ($action === 'review') {
        $reviewrunkey = optional_param('run_key', '', PARAM_ALPHANUMEXT);
        // IDOR guard: the run_key must belong to the authorized quiz before
        // requesting a reviewer token for it.
        $execution = \quizaccess_ethiclens\execution_manager::get_by_run_key($quizid, $reviewrunkey);
        // Defense-in-depth: the listing hides Review for runs without student
        // activity; reject a hand-crafted URL the same way. Fails open when the
        // backend cannot be reached, so the backend still owns the decision.
        $noactivity = false;
        if ($execution !== null) {
            $state = \quizaccess_ethiclens\execution_service::sync_from_backend($quizid);
            $noactivity = is_array($state) && in_array($reviewrunkey, $state['hidden'], true);
        }
        if ($execution === null) {
            $notice = get_string('sessions_review_failed', 'quizaccess_ethiclens', 'invalid_run_key');
            $noticetype = 'notifyproblem';
        } else if ($noactivity) {
            $notice = get_string('sessions_review_no_activity', 'quizaccess_ethiclens');
            $noticetype = 'notifyproblem';
        } else {
            $quizviewurl = (new moodle_url('/mod/quiz/view.php', ['id' => $cmid]))->out(false);
            $review = \quizaccess_ethiclens\api_client::get_review_token(
                $reviewrunkey,
                (int) $USER->id,
                fullname($USER),
                \quizaccess_ethiclens\student_names::for_quiz($context, $quizid, $cm),
                \core_date::get_user_timezone($USER),
                $quizviewurl
            );
            $dashboardurl = !empty($review['success']) && !empty($review['data']['dashboard_url'])
                ? (string) $review['data']['dashboard_url']
                : '';
            if ($dashboardurl !== '' && \quizaccess_ethiclens\url_guard::is_trusted_dashboard_url($dashboardurl)) {
                redirect($dashboardurl);
            }
            if ($dashboardurl !== '') {
                debugging('EthicLens: refused untrusted dashboard URL on review redirect.', DEBUG_DEVELOPER);
                $notice = get_string('error_untrusted_dashboard_url', 'quizaccess_ethiclens');
            } else {
                $notice = get_string('sessions_review_failed', 'quizaccess_ethiclens', $review['error'] ?? '');
            }
            $noticetype = 'notifyproblem';
        }
    } else if ($action === 'purge_do') {
        $purgerunkey = required_param('run_key', PARAM_ALPHANUMEXT);
        $result = \quizaccess_ethiclens\execution_service::purge_execution(
            $quizid,
            $purgerunkey,
            $actor,
            'teacher_request'
        );
        if (!empty($result['success'])) {
            $notice = !empty($result['data']['already_purged'])
                ? get_string('sessions_purge_already', 'quizaccess_ethiclens')
                : get_string('sessions_purge_ok', 'quizaccess_ethiclens');
            $noticetype = 'notifysuccess';
        } else {
            // Translate the service-level guard codes too, so a direct
            // `action=purge_do` that skips the UI never shows a raw code.
            $error = $result['error'] ?? '';
            if ($error === 'not_closed') {
                $error = get_string('sessions_purge_error_not_closed', 'quizaccess_ethiclens');
            } else if ($error === 'invalid_run_key') {
                $error = get_string('sessions_purge_error_not_found', 'quizaccess_ethiclens');
            }
            $notice = get_string('sessions_purge_failed', 'quizaccess_ethiclens', $error);
            $noticetype = 'notifyproblem';
        }
    }
}

// Lazy reconciliation with the backend (ADR-0023 §7). Best-effort: a total
// failure returns null and leaves the listing unchanged. The hidden/purged
// flags only label rows and gate actions, never drop them: the list is the
// local history and must not change because the backend is unreachable.
$sync = \quizaccess_ethiclens\execution_service::sync_from_backend($quizid);
$syncfailed = ($sync === null);
$hiddenrunkeys = $sync['hidden'] ?? [];
$purgedrunkeys = $sync['purged'] ?? [];
$executions = \quizaccess_ethiclens\execution_manager::list_for_quiz($quizid);

echo $OUTPUT->header();

if ($notice !== null) {
    echo $OUTPUT->notification($notice, $noticetype);
}

echo html_writer::tag('p', get_string('sessions_intro', 'quizaccess_ethiclens'));

if ($syncfailed) {
    echo $OUTPUT->notification(get_string('sessions_stale', 'quizaccess_ethiclens'), 'warning');
}

if (empty($executions)) {
    echo $OUTPUT->notification(get_string('sessions_empty', 'quizaccess_ethiclens'), 'info');
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::start_tag('table', ['class' => 'generaltable']);
echo html_writer::start_tag('thead');
echo html_writer::tag(
    'tr',
    html_writer::tag('th', get_string('sessions_session', 'quizaccess_ethiclens'))
    . html_writer::tag('th', get_string('sessions_status', 'quizaccess_ethiclens'))
    . html_writer::tag('th', get_string('sessions_created', 'quizaccess_ethiclens'))
    . html_writer::tag('th', get_string('sessions_closed', 'quizaccess_ethiclens'))
    . html_writer::tag('th', get_string('sessions_actions', 'quizaccess_ethiclens'))
);
echo html_writer::end_tag('thead');
echo html_writer::start_tag('tbody');

foreach ($executions as $execution) {
    // The backend reports `hidden` for closed runs without student activity
    // (ADR-0023 §5) and `purged` when the session data was already deleted
    // (ADR-0024, early or automatic). We still list every row (local history),
    // but label them and suppress the actions that no longer make sense.
    $hasactivity = !in_array($execution->run_key, $hiddenrunkeys, true);
    $ispurged = in_array($execution->run_key, $purgedrunkeys, true);

    $actionfragments = [];
    if ($execution->status === \quizaccess_ethiclens\execution_manager::STATUS_ACTIVE) {
        $dashboard = new moodle_url('/mod/quiz/accessrule/ethiclens/monitor_redirect.php', [
            'quizid' => $quizid,
            'cmid' => $cmid,
            'sesskey' => sesskey(),
        ]);
        // Same-tab policy (ADR-0023 §6): the dashboard opens in the current
        // tab; Ctrl+click is the explicit way to get a new one.
        $actionfragments[] = html_writer::link(
            $dashboard,
            get_string('sessions_open_dashboard', 'quizaccess_ethiclens')
        );

        $execurl = new moodle_url('/mod/quiz/accessrule/ethiclens/executions.php', [
            'quizid' => $quizid,
            'cmid' => $cmid,
        ]);
        $actionfragments[] = html_writer::start_tag('form', [
            'method' => 'post',
            'action' => $execurl->out(false),
            'class' => 'd-inline',
        ])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'close'])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
            . html_writer::tag('button', get_string('sessions_close', 'quizaccess_ethiclens'), [
                'type' => 'submit',
                'class' => 'btn btn-link p-0',
            ])
            . html_writer::end_tag('form');
    } else {
        // Closed row. A purged run has no data left: no actions. Otherwise the
        // teacher can always delete the data early, even without student
        // activity (the automatic retention purges those runs too, so an early
        // delete is consistent). Review is offered only when the run had
        // student activity (ADR-0023 §5); an empty run has nothing to review.
        if (!$ispurged) {
            if ($hasactivity) {
                $reviewurl = new moodle_url('/mod/quiz/accessrule/ethiclens/executions.php', [
                    'quizid' => $quizid,
                    'cmid' => $cmid,
                    'action' => 'review',
                    'run_key' => $execution->run_key,
                    'sesskey' => sesskey(),
                ]);
                $actionfragments[] = html_writer::link(
                    $reviewurl,
                    get_string('sessions_review', 'quizaccess_ethiclens')
                );
            }

            // Early data deletion (ADR-0024 §5), only on closed sessions.
            $purgeurl = new moodle_url('/mod/quiz/accessrule/ethiclens/executions.php', [
                'quizid' => $quizid,
                'cmid' => $cmid,
            ]);
            $actionfragments[] = html_writer::start_tag('form', [
                'method' => 'post',
                'action' => $purgeurl->out(false),
                'class' => 'd-inline',
            ])
                . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'purge'])
                . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'run_key', 'value' => $execution->run_key])
                . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
                . html_writer::tag('button', get_string('sessions_purge', 'quizaccess_ethiclens'), [
                    'type' => 'submit',
                    'class' => 'btn btn-link p-0 text-danger',
                ])
                . html_writer::end_tag('form');
        }
    }

    // Align the actions on a single line: a plain link is baseline-aligned while
    // a .btn is middle-aligned, so "link | form-button" renders the button
    // slightly lower. A flex row with align-items-center keeps them level.
    $actions = empty($actionfragments)
        ? ''
        : html_writer::div(
            implode(html_writer::span('|', 'mx-2'), $actionfragments),
            'd-flex align-items-center'
        );

    $statuscell = s($execution->status);
    if (!$hasactivity) {
        $statuscell .= ' ' . html_writer::tag(
            'span',
            get_string('sessions_no_activity', 'quizaccess_ethiclens'),
            ['class' => 'badge badge-secondary ml-1']
        );
    }
    if ($ispurged) {
        $statuscell .= ' ' . html_writer::tag(
            'span',
            get_string('sessions_data_deleted', 'quizaccess_ethiclens'),
            ['class' => 'badge badge-warning ml-1']
        );
    }
    $closedcell = !empty($execution->closed_at) ? userdate($execution->closed_at) : '-';
    $sessioncell = !empty($execution->session_id) ? s($execution->session_id) : '-';

    echo html_writer::tag(
        'tr',
        html_writer::tag('td', $sessioncell)
        . html_writer::tag('td', $statuscell)
        . html_writer::tag('td', userdate($execution->timecreated))
        . html_writer::tag('td', $closedcell)
        . html_writer::tag('td', $actions)
    );
}

echo html_writer::end_tag('tbody');
echo html_writer::end_tag('table');

echo $OUTPUT->footer();
