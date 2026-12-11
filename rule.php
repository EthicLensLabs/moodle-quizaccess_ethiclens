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
 * Quiz access rule for EthicLens live proctoring.
 *
 * Architecture (v0.6.0 — thin shell + SDK-owned UI):
 *
 * Instead of using Moodle's preflight modal (which causes button flash and
 * race conditions), this plugin uses the same pattern as quizaccess_seb:
 *
 * 1. prevent_access() blocks the "Attempt quiz" button until proctoring is
 *    ready (returns a message → Moodle sets buttontext='', button not rendered).
 *    The message is wrapped in a <span id="pa-prevent-msg"> for stable JS targeting.
 *
 * 2. description() renders a minimal setup shell inline on the quiz view page:
 *    instructions, acceptance checkbox, and an SDK container. The proctoring.js
 *    AMD module acts as a thin glue layer between Moodle and the SDK:
 *    - Phase 1: Student reads instructions and accepts requirements (Moodle-owned).
 *    - Phase 2: SDK loads and takes full control of the container — it renders
 *      all UI (permissions, errors, active session state, "Continue quiz" button)
 *      internally. The plugin does NOT build DOM for SDK states.
 *
 * 3. When the SDK reports ready, proctoring.js calls ajax_proctoring_ready.php
 *    to set a SESSION flag, hides the prevent_access message by ID selector,
 *    and opens the quiz popup. NO page reload — WebRTC stays alive.
 *
 * Two-tab architecture:
 * - Tab 1 (proctoring tab): Quiz view page. Runs the SDK with WebRTC connections.
 *   Stays open during the entire exam to avoid WebRTC disconnects on page reloads.
 * - Tab 2 (quiz tab): Opened via Moodle's popup mechanism (attempt_must_be_in_popup).
 *   Actual multi-page quiz. Communicates with Tab 1 via BroadcastChannel.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

use mod_quiz\local\access_rule_base;
use mod_quiz\quiz_settings;

/**
 * A rule implementing EthicLens live proctoring requirements.
 *
 * When enabled, students must share webcam, screen, and connect their mobile device.
 */
class quizaccess_ethiclens extends access_rule_base {
    /**
     * Return an appropriately configured instance of this rule, if it is applicable
     * to the given quiz, otherwise return null.
     *
     * @param quiz_settings $quizobj information about the quiz in question.
     * @param int $timenow the time that should be considered as 'now'.
     * @param bool $canignoretimelimits whether the current user is exempt from time limits.
     * @return self|null the rule, if applicable, else null.
     */
    public static function make(quiz_settings $quizobj, $timenow, $canignoretimelimits) {
        // Check if proctoring is enabled for this quiz.
        if (empty($quizobj->get_quiz()->ethiclens_enabled)) {
            return null;
        }
        return new self($quizobj, $timenow);
    }

    // Access control (prevent_access + description pattern).

    /**
     * Check whether the student should be blocked from starting an attempt.
     *
     * Returns false (allow) if proctoring setup is complete (SESSION flag set
     * by ajax_proctoring_ready.php). Returns a message string (block) otherwise,
     * which causes Moodle to hide the "Attempt quiz" button entirely.
     *
     * Preview users (admins/teachers) are never blocked.
     *
     * @return string|false false if access is allowed, or a message string to block.
     */
    public function prevent_access() {
        global $SESSION;

        // Preview users bypass proctoring (teachers/admins testing the quiz).
        if ($this->quizobj->is_preview_user()) {
            return false;
        }

        // A closed run is contained here (ADR-0026). On the attempt/summary
        // routes, returning a message would make Moodle throw instead of
        // rendering the page, so let setup_attempt_page() render the
        // full-screen blocking shell (it reads this flag first). Everywhere
        // else, behave like "setup required": the wizard is shown and its Start
        // clears the flag (the only recovery path).
        if (!empty($SESSION->ethiclens_run_closed[$this->quiz->id])) {
            if ($this->is_tab2_attempt_route()) {
                return false;
            }
            return '<span id="pa-prevent-msg">'
                . get_string('prevent_access_setup_required', 'quizaccess_ethiclens')
                . '</span>';
        }

        // Avoid backend attempterror in Tab 2 only when the student is
        // resuming an unfinished attempt. This covers reloads of the popup
        // after Tab 1 disconnects, while still blocking direct URL access to
        // attempt.php/summary.php when no active attempt exists.
        if ($this->is_tab2_continuation_with_active_attempt()) {
            return false;
        }

        // If proctoring setup is complete, allow access only while a billable
        // reservation is still valid. Production blocks are activated when the
        // attempt actually starts, so once the preflight lease has lapsed (or
        // the backend released the reservation) the Start attempt must be
        // blocked BEFORE Moodle creates the attempt and starts the quiz timer.
        // Demo/practice activate at ready time and are not gated here.
        if (!empty($SESSION->ethiclenscheckedquizzes[$this->quiz->id])) {
            if ($this->is_billable_preflight_expired()) {
                // Plain text on purpose: Moodle renders attempterror through
                // access_messages() + s(), so any markup would be shown as
                // literal tags. The message tells the student to close the
                // stale popup because Moodle's own "Continue" button would
                // reload view.php inside that popup.
                return get_string('prevent_access_preflight_expired', 'quizaccess_ethiclens');
            }
            return false;
        }

        // Block access — proctoring setup required.
        // Return a message that will be displayed where the button would be.
        // The actual proctoring UI is rendered by description(), not here.
        // Wrapped in a <span> with a stable ID so proctoring.js can hide it
        // by selector (instead of fragile text-content matching).
        return '<span id="pa-prevent-msg">'
            . get_string('prevent_access_setup_required', 'quizaccess_ethiclens')
            . '</span>';
    }

    /**
     * Whether the current billable (production) preflight reservation lapsed.
     *
     * The preflight lease deadline is stored by ajax_start_session.php from the
     * backend's `preflight_lease_seconds` (see ADR-0016): production blocks are
     * activated only when the attempt really starts, so until then the lease
     * keeps the reservation alive. When it elapses — or the backend already
     * reported the reservation gone (NO_ACTIVE_RESERVATION) — a new attempt
     * must be blocked before Moodle creates it and starts the timer. Demo and
     * practice reservations activate at ready time and are never gated here.
     *
     * A deadline of 0 means "no lease stored". That is the case for a block
     * that has already started (the backend omits `preflight_lease_seconds`
     * once `block_started_at` is set), so an active session is never treated as
     * an expired reservation. Only a positive, elapsed deadline gates.
     *
     * Likewise, a confirmed (unlocked) block is never lease-governed: the
     * backend cleared the lease on unlock, and the plugin clears its stored
     * copy there too. The `ethiclens_unlocked` check is the safety net for a
     * stale deadline left by the deferred unlock (a long production attempt
     * whose Tab 2 is reopened through startattempt.php).
     *
     * @return bool true when a production reservation must not start a new attempt.
     */
    private function is_billable_preflight_expired(): bool {
        global $SESSION;

        $start = $SESSION->ethiclens_start_issued[$this->quiz->id] ?? null;
        if (empty($start) || (string) ($start['mode'] ?? '') !== 'production') {
            return false;
        }
        // A definitive unlock failure must keep blocking, even if the unlocked
        // marker is also present (defensive precedence: fail closed).
        if (!empty($SESSION->ethiclens_unlock_failed[$this->quiz->id])) {
            return true;
        }
        // A confirmed block is not lease-governed.
        if (!empty($SESSION->ethiclens_unlocked[$this->quiz->id])) {
            return false;
        }
        $deadline = (int) ($start['preflight_lease_deadline'] ?? 0);
        return $deadline > 0 && time() > $deadline;
    }

    /**
     * Check whether this request is Tab 2 continuation with an active attempt.
     *
     * @return bool true when current route is attempt/summary and the user has
     *     an unfinished non-preview attempt.
     */
    private function is_tab2_continuation_with_active_attempt(): bool {
        if (!$this->is_tab2_attempt_route()) {
            return false;
        }

        return $this->user_has_unfinished_attempt();
    }

    /**
     * Check whether current page route corresponds to Tab 2 quiz pages.
     *
     * Uses moodle_page URL when available, and falls back to SCRIPT_NAME so
     * access checks remain stable across different request bootstrap orders.
     *
     * @return bool true when route path is attempt.php or summary.php.
     */
    private function is_tab2_attempt_route(): bool {
        global $PAGE;

        $path = '';

        if (isset($PAGE->url) && method_exists($PAGE->url, 'get_path')) {
            $path = (string) $PAGE->url->get_path();
        }

        if ($path === '' && !empty($_SERVER['SCRIPT_NAME'])) {
            $path = (string) $_SERVER['SCRIPT_NAME'];
        }

        return $path === '/mod/quiz/attempt.php' || $path === '/mod/quiz/summary.php';
    }

    /**
     * Check whether current user has an unfinished non-preview quiz attempt.
     *
     * Moodle's `unfinished` status includes in-progress and overdue attempts.
     *
     * @return bool true when there is an unfinished attempt for this user.
     */
    private function user_has_unfinished_attempt(): bool {
        global $USER;

        return \quizaccess_ethiclens\observer::has_unfinished_attempt(
            $this->quizobj->get_quizid(),
            (int) $USER->id
        );
    }

    /**
     * Information about this rule that should be displayed to students and teachers.
     *
     * For students who haven't completed proctoring setup, this renders:
     * - Instructions explaining the proctoring requirements
     * - An acceptance checkbox
     * - The SDK container (hidden until checkbox ticked)
     * - Loads the proctoring.js AMD module
     *
     * For teachers/admins: shows "Monitor Exam" button.
     * For students who have completed setup: shows a status message.
     *
     * @return array HTML strings to display.
     */
    public function description(): array {
        global $PAGE, $SESSION, $OUTPUT;

        $messages = [];

        // Show "Monitor Exam" button for users who can manage the quiz (teachers/admins).
        /** @var \context $context */
        $context = $this->quizobj->get_context();
        if (has_capability('mod/quiz:manage', $context)) {
            // Everything stays in the current tab (ADR-0023 §6): the dashboard,
            // the no-session notice and the previous-sessions/review flow.
            // Nothing opens a new tab automatically; a teacher who wants one can
            // Ctrl+click the link. The active/no-active decision is made server
            // side at click time by monitor_redirect.php.
            $url = new moodle_url('/mod/quiz/accessrule/ethiclens/monitor_redirect.php', [
                'quizid' => $this->quiz->id,
                'cmid' => $this->quizobj->get_cmid(),
                'sesskey' => sesskey(),
            ]);
            $monitorattrs = ['class' => 'btn btn-primary'];
            $monitorlink = html_writer::link(
                $url,
                get_string('monitor_exam', 'quizaccess_ethiclens'),
                $monitorattrs
            );
            $executionsurl = new moodle_url(
                '/mod/quiz/accessrule/ethiclens/executions.php',
                [
                    'quizid' => $this->quiz->id,
                    'cmid' => $this->quizobj->get_cmid(),
                ]
            );
            // A plain link (not a button) to the right of the Monitor Exam
            // button, on the same line: the session history is a secondary
            // destination, not a primary action.
            $sessionslink = html_writer::link(
                $executionsurl,
                get_string('sessions_previous', 'quizaccess_ethiclens'),
                ['class' => 'ml-2']
            );
            // Align the button and the link on one line: the button is
            // inline-block and would take mt-2, while the inline link ignores
            // vertical margins and would sit visibly higher. A flex row with
            // align-items-center keeps them level, with mt-2 on the wrapper.
            $messages[] = html_writer::div(
                $monitorlink . $sessionslink,
                'd-flex align-items-center mt-2'
            );

            // Hybrid capacity guardrail (ADR-0025): always surface the
            // per-session student cap, and add a warning when the number of
            // potential candidates exceeds it. The count is cached (MUC), so
            // this stays cheap on repeated teacher page views.
            $maxstudents = \quizaccess_ethiclens\api_client::get_max_student_participants();
            $messages[] = $OUTPUT->notification(
                get_string('capacity_notice', 'quizaccess_ethiclens', $maxstudents),
                \core\output\notification::NOTIFY_INFO
            );
            $potentialstudents = \quizaccess_ethiclens\participant_capacity::potential_student_count(
                $this->quizobj
            );
            if ($potentialstudents > $maxstudents) {
                $messages[] = $OUTPUT->notification(
                    get_string('capacity_overflow', 'quizaccess_ethiclens', (object) [
                        'count' => $potentialstudents,
                        'max' => $maxstudents,
                    ]),
                    \core\output\notification::NOTIFY_WARNING
                );
            }
        }

        // For preview users, don't render proctoring setup UI.
        if ($this->quizobj->is_preview_user()) {
            $messages[] = get_string('requireproctoring', 'quizaccess_ethiclens');
            return $messages;
        }

        // Always show that EthicLens is enabled for this quiz.
        $messages[] = get_string('requireproctoring', 'quizaccess_ethiclens');

        // Only render setup when Moodle currently allows creating/continuing
        // attempts according to all active access rules (core + third-party).
        // This avoids showing setup/preflight when startattempt.php will still
        // reject access (for example dates, delay between attempts, etc.).
        if ($this->is_attempt_blocked_by_other_rules()) {
            return $messages;
        }

        // Always render the proctoring setup UI.
        // Clear the SESSION flags so that prevent_access() (called AFTER
        // description() in view.php) blocks the "Attempt quiz" / "Continue
        // your attempt" button. This is necessary because a page reload
        // kills WebRTC connections, so the student must redo the setup.
        // Note: description() is called BEFORE prevent_access() in Moodle's
        // view.php rendering (line 207 vs 252/258), so this clear takes
        // effect in the same request.
        //
        // Always clear the "setup complete" access gate on every view.php load.
        // Without it prevent_access() returns false and Moodle renders its native
        // "Attempt quiz" / "Continue your attempt" button, which loads
        // attempt.php *inside Tab 1* (the tab that must stay on the proctoring
        // page). Clearing it makes the rule unsatisfied, so the button is not
        // rendered at all (server-side; no CSS).
        if (isset($SESSION->ethiclenscheckedquizzes[$this->quiz->id])) {
            unset($SESSION->ethiclenscheckedquizzes[$this->quiz->id]);
        }

        // Do NOT clear the remaining per-session markers while an attempt is
        // still unfinished: the start marker, unlock idempotency and session
        // scope are in use by an open Tab 2 and the observer fallback. A Tab-1
        // reload during an active attempt would otherwise wipe them mid-flight.
        if (!$this->user_has_unfinished_attempt()) {
            if (isset($SESSION->ethiclens_sessions[$this->quiz->id])) {
                unset($SESSION->ethiclens_sessions[$this->quiz->id]);
            }
            if (isset($SESSION->ethiclens_start_issued[$this->quiz->id])) {
                unset($SESSION->ethiclens_start_issued[$this->quiz->id]);
            }
            if (isset($SESSION->ethiclens_unlocked[$this->quiz->id])) {
                unset($SESSION->ethiclens_unlocked[$this->quiz->id]);
            }
            if (isset($SESSION->ethiclens_unlock_failed[$this->quiz->id])) {
                unset($SESSION->ethiclens_unlock_failed[$this->quiz->id]);
            }
        }

        $messages[] = $this->render_proctoring_setup_ui();

        return $messages;
    }

    /**
     * Check whether attempt access is blocked by any rule except EthicLens.
     *
     * Uses the same access-manager APIs as startattempt.php
     * (prevent_access + prevent_new_attempt) so this stays compatible with
     * core and third-party quizaccess rules.
     *
     * @return bool true when another rule currently blocks attempts.
     */
    private function is_attempt_blocked_by_other_rules(): bool {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $accessmanager = $this->quizobj->get_access_manager($this->timenow);
        $messages = $accessmanager->prevent_access();

        $attempts = quiz_get_user_attempts($this->quizobj->get_quizid(), $USER->id, 'all', true);
        $lastattempt = end($attempts);
        while ($lastattempt && $lastattempt->preview) {
            $lastattempt = array_pop($attempts);
        }

        $messages = array_merge(
            $messages,
            $accessmanager->prevent_new_attempt(count($attempts), $lastattempt)
        );

        foreach ($messages as $message) {
            if (!$this->is_own_prevent_message((string) $message)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a blocking message was generated by this plugin.
     *
     * @param string $message blocking message html/text.
     * @return bool true when it is EthicLens's own prevent message.
     */
    private function is_own_prevent_message(string $message): bool {
        if (strpos($message, 'id="pa-prevent-msg"') !== false) {
            return true;
        }

        if (strpos($message, "id='pa-prevent-msg'") !== false) {
            return true;
        }

        $plain = trim(strip_tags($message));
        return $plain === get_string('prevent_access_setup_required', 'quizaccess_ethiclens')
            || $plain === get_string('prevent_access_preflight_expired', 'quizaccess_ethiclens');
    }

    /**
     * Render the inline proctoring setup UI.
     *
     * Renders a minimal shell: instructions, acceptance checkbox, and an
     * SDK container. The SDK takes full control of the container once loaded,
     * rendering all subsequent UI (permissions, errors, active session state)
     * internally. This "thin shell" approach allows SDK updates without
     * redeploying the Moodle plugin.
     *
     * @return string HTML for the proctoring setup panel.
     */
    private function render_proctoring_setup_ui(): string {
        global $PAGE, $USER, $CFG;

        // One-shot attention cue for the "Continue quiz" fallback button.
        $PAGE->requires->css(new moodle_url('/mod/quiz/accessrule/ethiclens/styles_proctoring.css'));

        // Build config for the AMD module first (needed for data attribute).
        $apiurl = \quizaccess_ethiclens\api_client::get_api_url();
        $activetoken = \quizaccess_ethiclens\api_client::get_active_token();

        // Derive browser-facing URLs (handles both local dev and staging/production).
        $urls = self::get_browser_urls();
        $browserbackend = $urls['backend'];
        $frontendurl = $urls['frontend'];
        $sdkurl = $urls['sdk'];

        // Build the start-attempt URL and popup options so JS can open
        // the quiz popup directly (without a page reload).
        $startattempturl = $this->quizobj->start_attempt_url();

        // Build popup options string in the format window.open expects.
        $popupjsoptions = self::build_popup_options_string($this->get_popup_options());

        $checkboxid = 'ethiclens-accept-checkbox';
        $containerid = 'ethiclens-sdk-container';

        $config = [
            'sdkUrl' => $sdkurl,
            'backendUrl' => $browserbackend,
            'frontendUrl' => $frontendurl,
            'ajaxStartSessionUrl' => (new moodle_url('/mod/quiz/accessrule/ethiclens/ajax_start_session.php'))->out(false),
            'ajaxReleasePreflightUrl' => (new moodle_url('/mod/quiz/accessrule/ethiclens/ajax_release_preflight.php'))->out(false),
            // SDK report: is the supervision run still open? A closed run keeps
            // Tab 2 blocked (ADR-0026).
            'ajaxRunStateUrl' => (new moodle_url('/mod/quiz/accessrule/ethiclens/ajax_run_state.php'))->out(false),
            'ajaxChatHistoryUrl' => (new moodle_url('/mod/quiz/accessrule/ethiclens/ajax_chat_history.php'))->out(false),
            // Consume a production proctor expel: Tab 1 (the stable LiveKit
            // client) POSTs here to submit the student's open attempt, instead
            // of relying on a Tab-2 relay that a page navigation can drop. The
            // endpoint is sesskey-gated and resolves the attempt server-side.
            'ajaxFinishAttemptUrl' => (new moodle_url('/mod/quiz/accessrule/ethiclens/ajax_finish_attempt.php'))->out(false),
            'containerId' => $containerid,
            'checkboxId' => $checkboxid,
            'quizId' => (int) $this->quiz->id,
            'requireFullScreen' => !empty($this->quiz->ethiclens_require_fullscreen),
            'cmid' => (int) $this->quizobj->get_cmid(),
            'courseId' => (int) $this->quiz->course,
            'userId' => (int) $USER->id,
            'userName' => fullname($USER),
            'wwwroot' => $CFG->wwwroot,
            'sesskey' => sesskey(),
            'ajaxUrl' => (new moodle_url('/mod/quiz/accessrule/ethiclens/ajax_proctoring_ready.php'))->out(false),
            'startAttemptUrl' => $startattempturl->out(false),
            'popupOptions' => $popupjsoptions,
            // Static same-origin page used to re-home a cross-origin popup
            // (SSO/IdP) without close + window.open, which Safari blocks. Tab 1
            // writes the popup identity and then navigates to startAttemptUrl.
            'popupHoldingUrl' => (new moodle_url('/mod/quiz/accessrule/ethiclens/holding.html'))->out(false),
            // Stable CSS selector for the prevent_access message (rendered by
            // prevent_access() with a <span id="pa-prevent-msg">). Used by
            // proctoring.js to hide the message when the session becomes active.
            'preventSelector' => '#pa-prevent-msg',
            // Only strings needed by the Moodle glue layer (proctoring.js).
            // Includes Moodle glue-layer strings plus SDK-owned UI text so
            // the SDK can align with the current Moodle user language.
            'str' => [
                'start_setup' => get_string('preflight_start_setup', 'quizaccess_ethiclens'),
                'starting' => get_string('preflight_starting', 'quizaccess_ethiclens'),
                'checkbox_required' => get_string('preflight_mustconfirm', 'quizaccess_ethiclens'),
                'error_not_configured' => get_string('preflight_error_not_configured', 'quizaccess_ethiclens'),
                'popup_blocked_message' => get_string('popup_blocked_message', 'quizaccess_ethiclens'),
                'popup_blocked_retry' => get_string('popup_blocked_retry', 'quizaccess_ethiclens'),
                'popup_blocked_title' => get_string('popup_blocked_title', 'quizaccess_ethiclens'),
                'popup_preparing' => get_string('popup_preparing', 'quizaccess_ethiclens'),
                'session_active_continue' => get_string('session_active_continue', 'quizaccess_ethiclens'),
                'liveness_unavailable_title' => get_string('liveness_unavailable_title', 'quizaccess_ethiclens'),
                'liveness_unavailable_message' => get_string('liveness_unavailable_message', 'quizaccess_ethiclens'),
                'liveness_unavailable_reload' => get_string('liveness_unavailable_reload', 'quizaccess_ethiclens'),
                'session_end_duplicate_device' => get_string('session_end_duplicate_device', 'quizaccess_ethiclens'),
                'session_end_finished' => get_string('session_end_finished', 'quizaccess_ethiclens'),
                // Raw template: the minutes are substituted client-side from
                // the session's authoritative max_duration (demo vs practice
                // may differ and is only known after start).
                'session_end_demo' => get_string('session_end_demo', 'quizaccess_ethiclens'),
                // Practice-specific variant: practice sessions are non-billable
                // and the backend reports them as consumption_type=practice
                // (still mode=demo), so the JS glue picks this template.
                'session_end_practice' => get_string('session_end_practice', 'quizaccess_ethiclens'),
                // Preflight-lease expiry: the reservation was released before
                // the student ever reached an active session. The JS glue picks
                // this when no active session was established, so it does not
                // misreport a demo/practice time-limit end.
                'session_end_preflight_expired' => get_string('session_end_preflight_expired', 'quizaccess_ethiclens'),
                // Title/hint for the preflight-expired terminal card: the
                // attempt never started, so the default "submit or review" hint
                // would be misleading.
                'session_end_preflight_title' => get_string('session_end_preflight_title', 'quizaccess_ethiclens'),
                'session_end_preflight_hint' => get_string('session_end_preflight_hint', 'quizaccess_ethiclens'),
                // Block-cap end (ADR-0019): supervision stopped while the
                // attempt is still open; the JS glue keeps Tab 2 blocked.
                'session_end_limit_reached' => get_string('session_end_limit_reached', 'quizaccess_ethiclens'),
                // Proctor expel (ADR-0023 §6): the student was removed by the
                // teacher. The JS glue picks this instead of the demo/practice
                // time-limit fallback. In production the attempt stays blocked,
                // so a dedicated title/hint replaces the default "submit or
                // review" copy.
                'session_end_expelled' => get_string('session_end_expelled', 'quizaccess_ethiclens'),
                // Production variant: Tab 1 submits the attempt on a production
                // expel, so the student is told explicitly. Demo/practice keep
                // the generic message because their attempt stays open.
                'session_end_expelled_production' => get_string('session_end_expelled_production', 'quizaccess_ethiclens'),
                'session_end_expelled_title' => get_string('session_end_expelled_title', 'quizaccess_ethiclens'),
                'session_end_expelled_hint' => get_string('session_end_expelled_hint', 'quizaccess_ethiclens'),
                // Closed-run block (ADR-0026): the teacher ended supervision,
                // the attempt is kept and the quiz clock keeps running.
                'run_closed_blocked' => get_string('run_closed_blocked', 'quizaccess_ethiclens'),
                'run_closed_blocked_title' => get_string('run_closed_blocked_title', 'quizaccess_ethiclens'),
                'run_closed_blocked_hint' => get_string('run_closed_blocked_hint', 'quizaccess_ethiclens'),
                // Retry affordance for a transient REVOCATION_PENDING start.
                'session_setup_retry' => get_string('session_setup_retry', 'quizaccess_ethiclens'),
                // Error and retry copy used by the Moodle glue layer.
                'error_proctoring_title' => get_string('error_proctoring_title', 'quizaccess_ethiclens'),
                'error_session_start_failed' => get_string('error_session_start_failed', 'quizaccess_ethiclens'),
                'error_proctoring_ready_failed' => get_string('error_proctoring_ready_failed', 'quizaccess_ethiclens'),
                'error_sdk_not_found' => get_string('error_sdk_not_found', 'quizaccess_ethiclens'),
                'error_sdk_load_failed' => get_string('error_sdk_load_failed', 'quizaccess_ethiclens'),
                'error_start_failed' => get_string('error_start_failed', 'quizaccess_ethiclens'),
                'browser_unsupported' => get_string('browser_unsupported', 'quizaccess_ethiclens'),
                'session_error_setup_pending' => get_string('session_error_setup_pending', 'quizaccess_ethiclens'),
            ],
            'locale' => current_language(),
            'timezone' => \core_date::get_user_timezone($USER),
            'sdkI18n' => \quizaccess_ethiclens\api_client::get_sdk_i18n_payload(),
        ];

        // Build HTML. Config is passed via data attribute to avoid the
        // js_call_amd 1024-char argument limit.
        $html = '';

        // Panel wrapper carries the config as a data attribute.
        $html .= html_writer::start_div('ethiclens-setup-panel card mt-3', [
            'id' => 'ethiclens-setup-panel',
            'data-config' => json_encode($config, JSON_HEX_APOS | JSON_HEX_QUOT),
        ]);
        $html .= html_writer::start_div('card-body');

        // Title.
        $html .= html_writer::tag(
            'h4',
            get_string('preflight_title', 'quizaccess_ethiclens'),
            ['class' => 'card-title']
        );

        // Instructions.
        // Bootstrap 4 (Moodle 4.5) and Bootstrap 5 (Moodle 5.x) lay out
        // .form-check differently: BS4 positions the input absolutely, while
        // BS5 floats it left. With a centered panel that detaches the checkbox
        // from its label on BS5. Force a version-agnostic centered flex row so
        // the checkbox and label stay together on both branches.
        //
        // The input+label pair lives in its own nowrap row (.ethiclens-accept-row).
        // The outer .form-check keeps flex-wrap:wrap only so the JS-injected
        // .invalid-feedback can take its own full-width line. Wrapping must not
        // happen between input and label: flex line-breaking uses each item's
        // hypothetical (max-content) size, so a long label would be pushed to a
        // second line (leaving the checkbox alone) instead of wrapping its text.
        // A nowrap inner row makes the label shrink and wrap in place, so the
        // checkbox always stays to its left.
        $panelstyles = [
            '#ethiclens-setup-panel .ethiclens-preflight-instructions ul '
                . '{display:inline-block;text-align:left;margin:0 auto;padding-left:1.25rem;}',
            '#ethiclens-setup-panel .ethiclens-preflight-instructions li '
                . '{margin-bottom:0.35rem;}',
            '#ethiclens-setup-panel .ethiclens-preflight-instructions li:last-child '
                . '{margin-bottom:0;}',
            '#ethiclens-setup-panel .form-check '
                . '{display:flex;flex-wrap:wrap;align-items:center;justify-content:center;'
                . 'gap:0.5rem;padding-left:0;text-align:left;}',
            '#ethiclens-setup-panel .form-check .ethiclens-accept-row '
                . '{display:flex;flex-wrap:nowrap;align-items:center;gap:0.5rem;min-width:0;}',
            '#ethiclens-setup-panel .form-check .form-check-input '
                . '{position:static;float:none;margin:0;flex:0 0 auto;}',
            '#ethiclens-setup-panel .form-check .form-check-label '
                . '{min-width:0;}',
            '#ethiclens-setup-panel .form-check .invalid-feedback '
                . '{flex-basis:100%;text-align:center;}',
            '#ethiclens-setup-panel #ethiclens-start-setup-btn '
                . '{display:block;margin-left:auto;margin-right:auto;}',
            '#ethiclens-setup-panel #ethiclens-start-status '
                . '{min-height:1.25rem;}',
        ];
        $html .= html_writer::tag('style', implode('', $panelstyles));
        $html .= html_writer::div(
            get_string('preflight_instructions', 'quizaccess_ethiclens'),
            'mb-3 text-center ethiclens-preflight-instructions'
        );

        // Acceptance checkbox. The input+label share a nowrap row so the label
        // wraps its own text instead of dropping to a second line; the JS
        // validation error is appended to the outer .form-check.
        $html .= html_writer::start_div('form-check mb-3');
        $html .= html_writer::start_div('ethiclens-accept-row');
        $html .= html_writer::empty_tag('input', [
            'type' => 'checkbox',
            'id' => $checkboxid,
            'class' => 'form-check-input',
        ]);
        $html .= html_writer::tag(
            'label',
            get_string('preflight_confirm', 'quizaccess_ethiclens'),
            ['class' => 'form-check-label font-weight-bold', 'for' => $checkboxid, 'style' => 'font-weight:600;']
        );
        $html .= html_writer::end_div();
        $html .= html_writer::end_div();

        // Start setup button (Phase 1 -> Phase 2 transition). Rendered on the
        // server rather than injected by proctoring.js so it is present on the
        // first paint: the AMD module loads asynchronously, and creating it in
        // JS made the button appear late and reflow the panel below it. The JS
        // glue only binds the click handler now.
        $html .= html_writer::tag(
            'button',
            get_string('preflight_start_setup', 'quizaccess_ethiclens'),
            [
                'type' => 'button',
                'id' => 'ethiclens-start-setup-btn',
                'class' => 'btn btn-primary mt-2 mb-2',
                'disabled' => 'disabled',
                'aria-busy' => 'true',
                'aria-describedby' => 'ethiclens-start-status',
            ]
        );
        $html .= html_writer::div(
            get_string('preflight_sdk_loading', 'quizaccess_ethiclens'),
            'small text-muted text-center',
            ['id' => 'ethiclens-start-status', 'role' => 'status']
        );

        // SDK container (hidden until checkbox ticked).
        $html .= html_writer::div(
            html_writer::tag(
                'p',
                get_string('preflight_sdk_loading', 'quizaccess_ethiclens')
            ),
            '',
            ['id' => $containerid, 'style' => 'display:none;']
        );

        $html .= html_writer::end_div(); // Card body.
        $html .= html_writer::end_div(); // Card.

        // Opt-in SDK debug flag (Tab 1 context): mirror the site-wide
        // developer debug setting so verbose SDK console logs only appear
        // when Moodle itself is running with developer debugging on.
        if (!empty($CFG->debugdeveloper)) {
            $PAGE->requires->js_init_code('window.ETHICLENS_SDK_DEBUG = true;');
        }

        // Load the AMD module with no arguments. It reads config from
        // the data-config attribute on #ethiclens-setup-panel.
        $PAGE->requires->js_call_amd(
            'quizaccess_ethiclens/proctoring',
            'init'
        );

        return $html;
    }

    // Preflight is disabled (we use prevent_access + description instead).

    /**
     * No preflight check required — we use prevent_access() instead.
     *
     * @param int|null $attemptid the id of the current attempt, if any.
     * @return bool always false.
     */
    public function is_preflight_check_required($attemptid) {
        return false;
    }

    /**
     * Called when the current attempt is finished.
     *
     * Clears the session flag so proctoring setup is required for the next attempt.
     */
    public function current_attempt_finished() {
        global $SESSION;
        // Clear the proctoring-ready flag.
        if (!empty($SESSION->ethiclenscheckedquizzes[$this->quiz->id])) {
            unset($SESSION->ethiclenscheckedquizzes[$this->quiz->id]);
        }
        // Clear stored session data.
        if (!empty($SESSION->ethiclens_sessions[$this->quiz->id])) {
            unset($SESSION->ethiclens_sessions[$this->quiz->id]);
        }
        if (!empty($SESSION->ethiclens_start_issued[$this->quiz->id])) {
            unset($SESSION->ethiclens_start_issued[$this->quiz->id]);
        }
        if (!empty($SESSION->ethiclens_unlocked[$this->quiz->id])) {
            unset($SESSION->ethiclens_unlocked[$this->quiz->id]);
        }
        if (!empty($SESSION->ethiclens_unlock_failed[$this->quiz->id])) {
            unset($SESSION->ethiclens_unlock_failed[$this->quiz->id]);
        }
    }

    // Two-tab popup mechanism (Tab 2: quiz tab).

    /**
     * The quiz attempt must open in a popup window (Tab 2).
     *
     * This keeps Tab 1 (proctoring tab) alive with the WebRTC connections
     * while the student navigates multi-page quiz questions in Tab 2.
     *
     * Preview users (admins/teachers) are exempt so they can test freely.
     *
     * @return bool
     */
    public function attempt_must_be_in_popup() {
        return !$this->quizobj->is_preview_user();
    }

    /**
     * Popup window options for Tab 2 (quiz tab).
     *
     * Mirrors quizaccess_securewindow::$popupoptions so both the primary
     * auto-open (proctoring.js) and the core fallback path (popup_action, e.g.
     * the "Review" link) maximise the window. `fullscreen => true` is what the
     * core openpopup() helper reads to rewrite the position/size to the screen;
     * without it the fallback path would open at a fixed size.
     *
     * @return array window.open options
     */
    public function get_popup_options() {
        return [
            'left' => 0,
            'top' => 0,
            'fullscreen' => true,
            'scrollbars' => true,
            'resizeable' => false,
            'directories' => false,
            'toolbar' => false,
            'titlebar' => false,
            'location' => false,
            'status' => false,
            'menubar' => false,
        ];
    }

    /**
     * Build the window.open options string for the quiz popup.
     *
     * Mirrors popup_action::get_js_options() formatting: integers as
     * "key=value", booleans as bare "key" (true) or "key=0" (false), joined
     * with commas and no trailing comma.
     *
     * Public for testability (exercised directly by rule_test.php);
     * not part of the public plugin contract.
     * @param array $options Popup options as returned by get_popup_options().
     * @return string Comma-separated window.open feature string.
     */
    public static function build_popup_options_string(array $options): string {
        $jsoptions = '';
        foreach ($options as $var => $val) {
            if (is_bool($val)) {
                $jsoptions .= $val ? "$var," : "$var=0,";
            } else {
                $jsoptions .= "$var=$val,";
            }
        }
        return rtrim($jsoptions, ',');
    }

    /**
     * Set up the attempt page for Tab 2 (quiz tab).
     *
     * Loads the monitor.js AMD module that communicates with Tab 1 via
     * BroadcastChannel and monitors for tab-switch events. Also injects
     * the SDK script tag so the student overlay (camera/screen previews,
     * chat) can be initialized by the SDK via initStudentOverlay().
     *
     * @param moodle_page $page the page object for the attempt.
     */
    public function setup_attempt_page($page) {
        global $USER, $CFG, $SESSION;

        $page->set_popup_notification_allowed(false);
        $page->set_title(
            $this->quizobj->get_course()->shortname . ': ' . $page->title
        );

        // Mirror quizaccess_securewindow's chrome: the core 'secure' layout drops
        // the primary navbar/course-index drawer and renders blocks inline (so
        // the "Quiz navigation" block is no longer collapsible). We deliberately
        // do NOT load M.mod_quiz.secure_window, so keys, mouse buttons and
        // printing are not restricted. Set before the preview early-return to
        // match securewindow, which applies it to preview users too.
        $page->set_pagelayout('secure');

        if ($this->quizobj->is_preview_user()) {
            return;
        }

        // A closed run must block the attempt page (ADR-0026). Resolve with a
        // short session cache; `unknown` does not block here (the SDK report is
        // fail-closed instead). When closed, render the terminal shell and stop
        // before the deferred unlock / SDK init (no unlock, no overlay).
        if ($this->resolve_run_closed((int) $this->quiz->id)) {
            $this->render_run_closed_page($page);
            return;
        }

        // Deferred billable unlock fallback (ADR-0016): if the
        // `attempt_started` observer could not activate the reservation (e.g. a
        // transient backend error), retry once while rendering the attempt
        // page. Idempotent: the SESSION marker prevents repeated calls, and
        // demo/practice are skipped (they activate at ready time).
        if (strpos($page->url->get_path(), '/mod/quiz/attempt.php') !== false) {
            \quizaccess_ethiclens\observer::unlock_billable_reservation((int) $this->quiz->id);
        }

        // Only hard-lock Tab 2 on the actual attempt or summary page, not on review.
        $isattemptpage = strpos($page->url->get_path(), '/mod/quiz/attempt.php') !== false;
        $issummarypage = strpos($page->url->get_path(), '/mod/quiz/summary.php') !== false;
        $isreviewpage = strpos($page->url->get_path(), '/mod/quiz/review.php') !== false;
        $enablehardlock = $isattemptpage || $issummarypage;

        // Build the monitor config early: the server-side Tab-2 shell needs the
        // SDK i18n strings and must be registered before the SDK <script>, so it
        // stays visible even while the bundle is still loading (or if it never
        // loads at all). Pass the page attempt id and the live open attempt so
        // monitor.js can reject review.php messages from another attempt.
        $pageattemptid = 0;
        try {
            $pageattemptid = (int) ($page->url->get_param('attempt') ?? 0);
            $currentattemptid = \quizaccess_ethiclens\observer::get_unfinished_attempt_id(
                (int) $this->quiz->id,
                (int) $USER->id
            );
        } catch (\Throwable $exception) {
            $currentattemptid = null;
            debugging(
                'EthicLens: could not resolve the attempt scope: '
                . $exception->getMessage(),
                DEBUG_DEVELOPER
            );
        }
        $config = $this->build_monitor_config(
            $enablehardlock,
            $pageattemptid,
            $currentattemptid
        );

        // Remember which attempt this live session supervised. Review needs
        // this after submit, when the attempt is no longer open and the session
        // markers have already been cleared.
        if (
            ($isattemptpage || $issummarypage)
            && $pageattemptid > 0
            && $currentattemptid === $pageattemptid
            && !empty($config['blockId'])
        ) {
            if (!isset($SESSION->ethiclens_supervised_attempt)) {
                $SESSION->ethiclens_supervised_attempt = [];
            }
            $SESSION->ethiclens_supervised_attempt[$this->quiz->id] = [
                'attemptid' => $pageattemptid,
                'blockid' => (string) $config['blockId'],
            ];
        } else if ($isreviewpage) {
            $supervisedattempt = $SESSION->ethiclens_supervised_attempt[$this->quiz->id] ?? null;
            $config = self::apply_supervised_review_scope(
                $config,
                $pageattemptid,
                is_array($supervisedattempt) ? $supervisedattempt : null
            );
        }

        if ($enablehardlock) {
            $page->add_body_class('ethiclens-tab2-locked');
            if (!empty($config['requireFullScreen'])) {
                // The gate is visible from the first render; monitor.js only
                // hides it once the browser-aware fullscreen signals are true.
                // Native fullscreen and skip survive navigation, so the monitor
                // leaves a short-lived cookie to skip the dark first-paint
                // backdrop when the next page does not need it. The cookie is
                // only a visual bootstrap hint; the SDK still owns detection.
                $fullscreenbootstrapbase = (int) ($config['quizId'] ?? 0)
                    . '-' . (string) ($config['blockId'] ?? '');
                $fullscreenbootstrapcookie = $_COOKIE['ethiclens_fullscreen_bootstrap'] ?? '';
                $fullscreenbootstrap = $fullscreenbootstrapcookie === 'native-' . $fullscreenbootstrapbase
                    || $fullscreenbootstrapcookie === 'skip-' . $fullscreenbootstrapbase;
                if (!$fullscreenbootstrap) {
                    $page->add_body_class('ethiclens-fullscreen-required');
                }
            }
            $page->requires->css(new moodle_url('/mod/quiz/accessrule/ethiclens/styles_tab2_lock.css'));

            // Server-side (PHP-emitted) blocking shell, independent of the AMD
            // module and the SDK bundle. Guarantees the hard lock is never
            // invisible if either fails to load. It shows a single "connecting"
            // panel while Tab 2 is locked, is hidden once the SDK overlay is
            // ready (monitor.js adds `ethiclens-overlay-ready`) and switches to
            // the terminal copy when the session ends without a ready overlay
            // (`ethiclens-overlay-ended`).
            $shellhtml = $this->render_tab2_shell($config['sdkI18n']['strings'] ?? []);
            $shelljson = json_encode(
                $shellhtml,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            );
            $page->requires->js_init_code(
                "(function(){var b=document.body;if(b&&!document.getElementById('ethiclens-tab2-shell')){" .
                "b.insertAdjacentHTML('afterbegin', {$shelljson});b.classList.add('ethiclens-shell-present');}})();"
            );

            // Opt-in fullscreen gate (ADR-0030). The markup is injected from
            // the AMD footer block before monitor.init(), so the gate exists
            // when the monitor binds its handlers. The body class above keeps
            // the quiz non-interactive from the first render; the server-side
            // shell remains the fail-closed visual fallback while the gate and
            // overlay boot. Session flags let the inline script skip it after
            // the student used the fallback or while native fullscreen persists.
            if (!empty($config['requireFullScreen'])) {
                $gatehtml = $this->render_fullscreen_gate();
                $gatejson = json_encode(
                    $gatehtml,
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                );
                $gatekeybase = (int) ($config['quizId'] ?? 0)
                    . '-' . (string) ($config['blockId'] ?? '');
                $skipkeyjson = json_encode('ethiclens-fullscreen-skipped-' . $gatekeybase);
                $nativekeyjson = json_encode('ethiclens-fullscreen-native-' . $gatekeybase);
                // Remove the fullscreen body class early when the student
                // already skipped (or native fullscreen persisted). The gate
                // markup itself is queued in the AMD block below so it exists
                // before monitor.init(); this small js_init_code avoids a dark
                // first-paint backdrop on skipped reloads while AMD loads.
                $page->requires->js_init_code(
                    "(function(){var b=document.body;if(!b){return;}" .
                    "var s=false;try{s=window.sessionStorage.getItem({$skipkeyjson})==='1';}catch(e){}" .
                    "var n=false;try{n=window.sessionStorage.getItem({$nativekeyjson})==='1';}catch(e){}" .
                    "if(s||n){b.classList.remove('ethiclens-fullscreen-required');}})();"
                );
                $page->requires->js_amd_inline(
                    "(function(){var b=document.body;if(!b){return;}" .
                    "var s=false;try{s=window.sessionStorage.getItem({$skipkeyjson})==='1';}catch(e){}" .
                    "var n=false;try{n=window.sessionStorage.getItem({$nativekeyjson})==='1';}catch(e){}" .
                    "if(s||n){b.classList.remove('ethiclens-fullscreen-required');}" .
                    "if(!document.getElementById('ethiclens-fullscreen-gate')){" .
                    "b.insertAdjacentHTML('afterbegin', {$gatejson});}" .
                    "if(s||n){var g=document.getElementById('ethiclens-fullscreen-gate');" .
                    "if(g){g.setAttribute('aria-hidden','true');}}" .
                    "var mac=/Mac|iPhone|iPad|iPod/.test(navigator.userAgent||'');" .
                    "var wh=document.getElementById('ethiclens-fullscreen-gate-hint-windows');" .
                    "var mh=document.getElementById('ethiclens-fullscreen-gate-hint-macos');" .
                    "if(wh){wh.hidden=mac;}if(mh){mh.hidden=!mac;}" .
                    "if(!s&&!n){window.setTimeout(function(){" .
                    "var body=document.body;if(!body){return;}" .
                    "if(!body.classList.contains('ethiclens-fullscreen-gate-armed')){" .
                    "body.classList.add('ethiclens-fullscreen-gate-armed');}},10000);}" .
                    "})();"
                );
            }
        }

        // Derive SDK URL for Tab 2 (same logic as render_proctoring_setup_ui).
        $urls = self::get_browser_urls();
        $sdkurl = $urls['sdk'];

        // Expose the SDK bundle URL so monitor.js can re-inject it when the
        // initial load fails (fail-closed retry, ADR-0022).
        $config['sdkUrl'] = $sdkurl;

        // Inject SDK script into the page head for Tab 2.
        // This makes window.EthicLens available so monitor.js can call
        // initStudentOverlay() to render the camera/screen/chat overlay.
        $page->requires->js(new moodle_url($sdkurl));

        // Opt-in SDK debug flag: only enable verbose SDK console logs when
        // the Moodle site is running with $CFG->debugdeveloper. The SDK
        // reads window.ETHICLENS_SDK_DEBUG at runtime (see
        // frontend/sdk/utils/debug.ts on the platform side).
        if (!empty($CFG->debugdeveloper)) {
            $page->requires->js_init_code('window.ETHICLENS_SDK_DEBUG = true;');
        }

        $overlaycontainerid = 'ethiclens-overlay-container';

        // Student overlay config: demo-session surfaces
        // (mode/max_duration/demo_expires_at from the backend unlock response
        // stored in SESSION by ajax_proctoring_ready.php). Already built above so
        // the server-side shell can reuse the SDK i18n strings.

        // Avoid passing large payloads via js_call_amd() arguments because
        // Moodle warns in DEBUG_DEVELOPER when encoded params exceed 1024 chars.
        // Expose the monitor config on window and let the AMD module read it.
        // This must use js_amd_inline(), not js_init_code(): Moodle emits all
        // amdjscode before jsinitcode, so a js_init_code assignment would run
        // after monitor.init() and can hit the missing-config race.
        $monitorconfigjson = json_encode(
            $config,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        $page->requires->js_amd_inline("window.ethiclensMonitorConfig = {$monitorconfigjson};");

        $page->requires->js_call_amd(
            'quizaccess_ethiclens/monitor',
            'init'
        );
    }

    /**
     * Resolve whether the run for this quiz is closed (ADR-0026).
     *
     * Cheap first: the persistent SESSION flag set by ajax_run_state.php (SDK
     * report) or a previous render. Otherwise queries the backend with a short
     * session cache so a normal attempt-page load does not hit /runs-status/ on
     * every question. `unknown` does not block here.
     *
     * @param int $quizid
     * @return bool true when the run is closed.
     */
    private function resolve_run_closed(int $quizid): bool {
        global $SESSION;

        if (!empty($SESSION->ethiclens_run_closed[$quizid])) {
            return true;
        }

        $cache = $SESSION->ethiclens_run_gate[$quizid] ?? null;
        if (is_array($cache) && (time() - (int) ($cache['at'] ?? 0)) < 45) {
            return ($cache['state'] ?? '') === 'closed';
        }

        $start = $SESSION->ethiclens_start_issued[$quizid] ?? null;
        $runkey = (string) ($start['run_key'] ?? '');
        if ($runkey === '') {
            return false;
        }

        $state = \quizaccess_ethiclens\api_client::run_gate_state($runkey);
        $SESSION->ethiclens_run_gate[$quizid] = ['state' => $state, 'at' => time()];
        if ($state === 'closed') {
            $SESSION->ethiclens_run_closed[$quizid] = true;
            return true;
        }

        return false;
    }

    /**
     * Render the terminal, server-side blocked attempt page (ADR-0026).
     *
     * Keeps the quiz non-interactive and shows the closed-session message
     * without loading the SDK or monitor (nothing can unlock it here). The
     * attempt is preserved and the Moodle clock keeps running.
     *
     * @param \moodle_page $page
     */
    private function render_run_closed_page($page): void {
        $page->add_body_class('ethiclens-tab2-locked');
        $page->add_body_class('ethiclens-run-closed');
        $page->add_body_class('ethiclens-shell-visible');
        $page->add_body_class('ethiclens-overlay-ended');
        $page->requires->css(new moodle_url('/mod/quiz/accessrule/ethiclens/styles_tab2_lock.css'));

        $shelljson = json_encode(
            $this->render_run_closed_shell(),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        $page->requires->js_init_code(
            "(function(){var b=document.body;if(b&&!document.getElementById('ethiclens-tab2-shell')){" .
            "b.insertAdjacentHTML('afterbegin', {$shelljson});b.classList.add('ethiclens-shell-present');}})();"
        );
    }

    /**
     * Server-side shell for the closed-run block (ADR-0026).
     *
     * @return string Shell HTML.
     */
    private function render_run_closed_shell(): string {
        $html = html_writer::start_div('', [
            'id' => 'ethiclens-tab2-shell',
            'role' => 'alertdialog',
            'aria-live' => 'assertive',
        ]);
        $html .= html_writer::start_div('ethiclens-tab2-shell__card');
        $html .= html_writer::div('&#9888;', 'ethiclens-tab2-shell__icon', ['aria-hidden' => 'true']);
        $html .= html_writer::tag(
            'h2',
            get_string('run_closed_blocked_title', 'quizaccess_ethiclens'),
            ['class' => 'ethiclens-tab2-shell__title']
        );
        $html .= html_writer::tag(
            'p',
            get_string('run_closed_blocked', 'quizaccess_ethiclens'),
            ['class' => 'ethiclens-tab2-shell__message']
        );
        $html .= html_writer::tag(
            'p',
            get_string('run_closed_blocked_hint', 'quizaccess_ethiclens'),
            ['class' => 'ethiclens-tab2-shell__hint']
        );
        $html .= html_writer::end_div();
        $html .= html_writer::end_div();
        return $html;
    }

    /**
     * Render the opt-in fullscreen gate for Tab 2 (ADR-0030).
     *
     * The markup is always server-rendered when the setting is enabled and is
     * visible from the first render via the server-side body class. monitor.js
     * only hides it once the native/API fullscreen signals are true; if the
     * monitor fails, the gate stays visible (fail-closed). The SDK blocking
     * overlay keeps priority (z-index 99999 vs 99998).
     *
     * @return string Gate HTML.
     */
    private function render_fullscreen_gate(): string {
        $html = html_writer::start_div('', [
            'id' => 'ethiclens-fullscreen-gate',
            'role' => 'alertdialog',
            'aria-modal' => 'true',
            'aria-labelledby' => 'ethiclens-fullscreen-gate-title',
            'aria-describedby' => 'ethiclens-fullscreen-gate-message',
            'aria-hidden' => 'false',
        ]);
        $html .= html_writer::start_div('ethiclens-tab2-shell__card ethiclens-fullscreen-gate__card');
        $gateicon = '<svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" '
            . 'viewBox="0 0 48 48" fill="none" stroke="#1f2937" stroke-width="3" '
            . 'stroke-linecap="round" stroke-linejoin="round" focusable="false" '
            . 'aria-hidden="true"><path d="M17 8H8v9"/><path d="M31 8h9v9"/>'
            . '<path d="M17 40H8v-9"/><path d="M31 40h9v-9"/></svg>';
        $html .= html_writer::tag('span', $gateicon, [
            'class' => 'ethiclens-tab2-shell__icon',
            'aria-hidden' => 'true',
        ]);
        $html .= html_writer::tag(
            'h2',
            get_string('fullscreen_gate_title', 'quizaccess_ethiclens'),
            [
                'id' => 'ethiclens-fullscreen-gate-title',
                'class' => 'ethiclens-tab2-shell__title',
                'tabindex' => '-1',
            ]
        );
        $html .= html_writer::tag(
            'p',
            get_string('fullscreen_gate_message', 'quizaccess_ethiclens'),
            [
                'id' => 'ethiclens-fullscreen-gate-message',
                'class' => 'ethiclens-tab2-shell__message',
            ]
        );
        $html .= html_writer::tag(
            'p',
            get_string('fullscreen_gate_hint_windows', 'quizaccess_ethiclens'),
            [
                'id' => 'ethiclens-fullscreen-gate-hint-windows',
                'class' => 'ethiclens-fullscreen-gate__hint',
                'data-os' => 'windows',
            ]
        );
        $html .= html_writer::tag(
            'p',
            get_string('fullscreen_gate_hint_macos', 'quizaccess_ethiclens'),
            [
                'id' => 'ethiclens-fullscreen-gate-hint-macos',
                'class' => 'ethiclens-fullscreen-gate__hint',
                'data-os' => 'macos',
            ]
        );
        $html .= html_writer::tag(
            'button',
            get_string('fullscreen_gate_problem', 'quizaccess_ethiclens'),
            [
                'id' => 'ethiclens-fullscreen-gate-problem',
                'type' => 'button',
                'class' => 'ethiclens-fullscreen-gate__problem',
            ]
        );
        $html .= html_writer::start_div('ethiclens-fullscreen-gate__skip-wrap', [
            'id' => 'ethiclens-fullscreen-gate-skip-wrap',
            'hidden' => 'hidden',
        ]);
        $html .= html_writer::tag(
            'p',
            get_string('fullscreen_gate_skip_warning', 'quizaccess_ethiclens'),
            [
                'id' => 'ethiclens-fullscreen-gate-skip-warning',
                'class' => 'ethiclens-fullscreen-gate__warning',
            ]
        );
        $html .= html_writer::tag(
            'button',
            get_string('fullscreen_gate_skip', 'quizaccess_ethiclens'),
            [
                'id' => 'ethiclens-fullscreen-gate-skip',
                'type' => 'button',
                'class' => 'ethiclens-fullscreen-gate__skip',
            ]
        );
        $html .= html_writer::end_div();
        $html .= html_writer::end_div();
        $html .= html_writer::end_div();

        return $html;
    }

    /**
     * Build the server-side Tab-2 blocking shell.
     *
     * Rendered by PHP (emitted as an inline insert) so the hard lock is never
     * invisible when the AMD module or the SDK bundle fail to load. Copy is
     * taken from the SDK i18n payload so the shell and the SDK overlay stay in
     * sync; empty payloads fall back to the plugin language strings.
     *
     * @param array $strings SDK i18n strings keyed by dotted runtime key.
     * @return string Shell HTML.
     */
    private function render_tab2_shell(array $strings): string {
        $t = static function (string $key, string $fallback) use ($strings): string {
            $value = $strings[$key] ?? '';
            return is_string($value) && trim($value) !== '' ? $value : $fallback;
        };

        $html = html_writer::start_div('', [
            'id' => 'ethiclens-tab2-shell',
            'role' => 'alertdialog',
            'aria-live' => 'assertive',
            'aria-busy' => 'true',
        ]);
        $html .= html_writer::start_div('ethiclens-tab2-shell__card');

        // Connecting state: shown while the overlay has not initialized yet.
        $html .= html_writer::start_div('ethiclens-tab2-shell__state ethiclens-tab2-shell__state--connecting');
        $html .= html_writer::div('', 'ethiclens-tab2-shell__spinner', ['aria-hidden' => 'true']);
        $html .= html_writer::tag(
            'h2',
            $t('sdk.overlay.block.init.title', get_string('sdk_overlay_block_init_title', 'quizaccess_ethiclens')),
            ['class' => 'ethiclens-tab2-shell__title']
        );
        $html .= html_writer::tag(
            'p',
            $t('sdk.overlay.block.init.message', get_string('sdk_overlay_block_init_message', 'quizaccess_ethiclens')),
            ['class' => 'ethiclens-tab2-shell__message']
        );
        $html .= html_writer::tag(
            'p',
            $t('sdk.overlay.block.waiting.connection', get_string('sdk_overlay_block_waiting_connection', 'quizaccess_ethiclens')),
            ['class' => 'ethiclens-tab2-shell__hint']
        );
        $html .= html_writer::end_div();

        // Retrying state: shown after the first confirmed SDK load failure while
        // the plugin keeps retrying in the background. This replaces the
        // misleading "Connecting..." copy without inventing a second CTA.
        $html .= html_writer::start_div('ethiclens-tab2-shell__state ethiclens-tab2-shell__state--retrying');
        $html .= html_writer::div('&#9888;', 'ethiclens-tab2-shell__icon', [
            'aria-hidden' => 'true',
        ]);
        $html .= html_writer::tag(
            'h2',
            $t('sdk.overlay.block.retrying.title', get_string('sdk_overlay_block_retrying_title', 'quizaccess_ethiclens')),
            ['class' => 'ethiclens-tab2-shell__title']
        );
        $html .= html_writer::tag(
            'p',
            $t(
                'sdk.overlay.block.retrying.message',
                get_string('sdk_overlay_block_retrying_message', 'quizaccess_ethiclens')
            ),
            ['class' => 'ethiclens-tab2-shell__message']
        );
        $html .= html_writer::tag(
            'p',
            $t(
                'sdk.overlay.block.retrying.hint',
                get_string('sdk_overlay_block_retrying_hint', 'quizaccess_ethiclens')
            ),
            ['class' => 'ethiclens-tab2-shell__hint']
        );
        $html .= html_writer::end_div();

        // Ended state: shown when the session ended terminally (limit reached /
        // duplicate device) while the SDK overlay never loaded. No retry: the
        // session is over, so retrying the overlay is pointless (ADR-0019).
        $html .= html_writer::start_div('ethiclens-tab2-shell__state ethiclens-tab2-shell__state--ended');
        $html .= html_writer::div('&#9888;', 'ethiclens-tab2-shell__icon', [
            'aria-hidden' => 'true',
        ]);
        $html .= html_writer::tag(
            'h2',
            $t('sdk.overlay.session.ended.title', get_string('sdk_overlay_session_ended_title', 'quizaccess_ethiclens')),
            ['class' => 'ethiclens-tab2-shell__title']
        );
        $html .= html_writer::tag(
            'p',
            $t('sdk.overlay.session.ended.message', get_string('sdk_overlay_session_ended_message', 'quizaccess_ethiclens')),
            ['class' => 'ethiclens-tab2-shell__message']
        );
        $html .= html_writer::tag(
            'p',
            $t(
                'sdk.overlay.limit.reached.hint',
                get_string('sdk_overlay_limit_reached_hint', 'quizaccess_ethiclens')
            ),
            ['class' => 'ethiclens-tab2-shell__hint']
        );
        $html .= html_writer::end_div();

        $html .= html_writer::end_div(); // Card.
        $html .= html_writer::end_div(); // Shell.

        return $html;
    }

    /**
     * Apply the supervised attempt scope to a review-page monitor config.
     *
     * Review must not ask which attempt is currently open: after a normal
     * submit there is none. It must trust the attempt and block id recorded
     * when the supervised attempt/summary page rendered. A different marker
     * (or no marker) is fail-closed.
     *
     * Public for testability; not part of the public plugin contract.
     *
     * @param array $config Monitor config built for the review page.
     * @param int $pageattemptid Attempt id in the review URL.
     * @param array|null $supervisedattempt Marker stored by attempt/summary.
     * @return array Config with the review attempt scope applied.
     */
    public static function apply_supervised_review_scope(
        array $config,
        int $pageattemptid,
        ?array $supervisedattempt
    ): array {
        $config['attemptId'] = max(0, $pageattemptid);
        $attemptid = $supervisedattempt !== null
            ? (int) ($supervisedattempt['attemptid'] ?? 0)
            : 0;
        $blockid = $supervisedattempt !== null
            ? (string) ($supervisedattempt['blockid'] ?? '')
            : '';

        if (
            $pageattemptid > 0
            && $attemptid === $pageattemptid
            && $blockid !== ''
        ) {
            $config['currentAttemptId'] = $attemptid;
            $config['blockId'] = $blockid;
            return $config;
        }

        $config['currentAttemptId'] = 0;
        return $config;
    }

    /**
     * Build the Tab-2 student overlay config.
     *
     * mode/max_duration/demo_expires_at come from the backend unlock response
     * stored in SESSION by ajax_proctoring_ready.php (authoritative window);
     * max_duration is the per-session limit (demo vs practice may differ).
     * When the session is demo and no expiry is stored (stale SESSION from
     * before the backend shipped `demo_expires_at`), the window end is
     * approximated from the session limit so a countdown always shows.
     *
     * Public for testability (exercised directly by rule_test.php);
     * not part of the public plugin contract.
     * @param bool $enablehardlock Whether Tab 2 is hard-locked.
     * @param int $pageattemptid Attempt id in the current page URL, or 0.
     * @param int|null $currentattemptid Open attempt id, or null if unknown.
     * @return array Monitor config consumed by monitor.js / initStudentOverlay.
     */
    public function build_monitor_config(
        bool $enablehardlock,
        int $pageattemptid = 0,
        ?int $currentattemptid = null
    ): array {
        global $USER, $SESSION;

        $configmode = $SESSION->ethiclens_sessions[$this->quiz->id]['mode']
            ?? \quizaccess_ethiclens\api_client::get_mode();
        $configmaxduration = (int) ($SESSION->ethiclens_sessions[$this->quiz->id]['max_duration']
            ?? \quizaccess_ethiclens\api_client::get_max_demo_session_duration());
        $configdemoexpires = (int) ($SESSION->ethiclens_sessions[$this->quiz->id]['demo_expires_at'] ?? 0);
        if ($configdemoexpires <= 0 && $configmode === 'demo') {
            $configdemoexpires = (time() + $configmaxduration) * 1000;
        }

        // Session identity for Tab-2 liveness validation: a stale popup from a
        // previous attempt carries the previous block id, so Tab 1 can tell it
        // apart from the current session and open a fresh popup instead.
        $configblockid = (string) (
            $SESSION->ethiclens_sessions[$this->quiz->id]['block_id']
            ?? ($SESSION->ethiclens_start_issued[$this->quiz->id]['block_id'] ?? '')
        );

        return [
            'quizId' => (int) $this->quiz->id,
            'userId' => (int) $USER->id,
            'blockId' => $configblockid,
            // On attempt pages currentAttemptId is the open attempt; on review
            // it is overwritten with the supervised attempt marker. Both must
            // be known and equal before review.php can finish the session.
            // Zero means unknown/none, which is fail-closed in monitor.js.
            'attemptId' => max(0, $pageattemptid),
            'currentAttemptId' => $currentattemptid !== null
                ? max(0, $currentattemptid)
                : 0,
            'enableHardLock' => $enablehardlock,
            'requireFullScreen' => !empty($this->quiz->ethiclens_require_fullscreen),
            'autoReloadOnReconnect' => false,
            'overlayContainerId' => 'ethiclens-overlay-container',
            'locale' => current_language(),
            'timezone' => \core_date::get_user_timezone($USER),
            // Moodle-side copy used when the SDK i18n payload or an overlay
            // state needs a localized fallback.
            'str' => [
                'tab2_identity_lost' => get_string('tab2_identity_lost', 'quizaccess_ethiclens'),
                'session_interrupted_title' => get_string(
                    'sdk_overlay_block_session_interrupted_title',
                    'quizaccess_ethiclens'
                ),
                'session_interrupted_message' => get_string(
                    'sdk_overlay_block_session_interrupted_message',
                    'quizaccess_ethiclens'
                ),
                'session_interrupted_waiting' => get_string(
                    'sdk_overlay_block_waiting_connection',
                    'quizaccess_ethiclens'
                ),
            ],
            'sdkI18n' => \quizaccess_ethiclens\api_client::get_sdk_i18n_payload(),
            'mode' => $configmode,
            'maxDuration' => $configmaxduration,
            'demoExpiresAt' => $configdemoexpires,
        ];
    }

    // URL derivation.

    /**
     * Derive browser-facing URLs from plugin settings.
     *
     * Returns an array with three keys:
     * - 'backend': URL for the backend (used by SDK for API calls).
     *   Taken directly from the configured api_url setting.
     * - 'frontend': Base URL of the frontend (used by SDK for QR codes, mobile page links).
     *   Taken directly from the configured frontend_url setting.
     * - 'sdk': Full URL to ethiclens-client.js (served by the frontend).
     *   Derived from the configured frontend_url setting.
     *
     * Both URLs are configured independently in plugin settings, making this
     * work for any deployment topology (local dev, staging, production, K8s
     * with separate domains for backend and frontend).
     *
     * @return array{backend: string, frontend: string, sdk: string}
     */
    private static function get_browser_urls(): array {
        global $CFG;

        $apiurl = \quizaccess_ethiclens\api_client::get_api_url();
        $frontendurl = rtrim(\quizaccess_ethiclens\api_client::get_frontend_url(), '/');

        // Backend URL: use api_url as-is (admin controls the scheme).
        // In local dev this may be http://; in staging/production it's https://.
        $browserbackend = rtrim($apiurl, '/');

        // SDK URL: frontend_url + path to the bundled SDK script. The query
        // string cache-busts the static bundle with the SDK build id (fetched
        // from `/sdk/build-info.json`). The build id changes on EVERY SDK
        // build, so browsers re-fetch the freshly rebuilt SDK without needing
        // a plugin release (decoupled SDK/AMD workflow). In developer mode a
        // `-<time>` suffix guarantees the browser always fetches the latest.
        $sdkbuild = \quizaccess_ethiclens\api_client::get_sdk_build_id();
        $sdkcachekey = $sdkbuild;
        if (!empty($CFG->debugdeveloper)) {
            $sdkcachekey .= '-' . time();
        }
        $sdkurl = $frontendurl . '/sdk/ethiclens-client.js'
            . ($sdkcachekey !== '' ? '?v=' . rawurlencode($sdkcachekey) : '');

        return [
            'backend' => $browserbackend,
            'frontend' => $frontendurl,
            'sdk' => $sdkurl,
        ];
    }

    // Quiz settings form.

    /**
     * Add any fields that this rule requires to the quiz settings form.
     *
     * @param mod_quiz_mod_form $quizform the quiz settings form that is being built.
     * @param MoodleQuickForm $mform the wrapped MoodleQuickForm.
     */
    public static function add_settings_form_fields(
        mod_quiz_mod_form $quizform,
        MoodleQuickForm $mform
    ) {

        // Create our own section header, inserted before "Extra restrictions on attempts".
        $header = $mform->createElement(
            'header',
            'ethiclens',
            get_string('pluginname', 'quizaccess_ethiclens')
        );
        $mform->insertElementBefore($header, 'security');

        // Add the enable/disable selector.
        $enabledelement = $mform->createElement(
            'selectyesno',
            'ethiclens_enabled',
            get_string('enabled', 'quizaccess_ethiclens')
        );
        $mform->insertElementBefore($enabledelement, 'security');
        $mform->addHelpButton('ethiclens_enabled', 'enabled', 'quizaccess_ethiclens');
        $mform->setDefault('ethiclens_enabled', 0);

        // Add the PII format selector.
        $piielement = $mform->createElement(
            'select',
            'ethiclens_pii_format',
            get_string('pii_format', 'quizaccess_ethiclens'),
            \quizaccess_ethiclens\pii_format::options()
        );
        $mform->insertElementBefore($piielement, 'security');
        $mform->addHelpButton('ethiclens_pii_format', 'pii_format', 'quizaccess_ethiclens');
        $mform->setDefault('ethiclens_pii_format', \quizaccess_ethiclens\pii_format::site_default());
        $mform->hideIf('ethiclens_pii_format', 'ethiclens_enabled', 'eq', 0);

        // Add the practice mode selector (non-billable sessions).
        $practiceelement = $mform->createElement(
            'selectyesno',
            'ethiclens_practice_mode',
            get_string('practice_mode', 'quizaccess_ethiclens')
        );
        $mform->insertElementBefore($practiceelement, 'security');
        $mform->addHelpButton('ethiclens_practice_mode', 'practice_mode', 'quizaccess_ethiclens');
        $mform->setDefault('ethiclens_practice_mode', 0);
        $mform->hideIf('ethiclens_practice_mode', 'ethiclens_enabled', 'eq', 0);

        // Fullscreen gate for Tab 2 (ADR-0030): new quizzes inherit the
        // site default; existing quizzes default disabled and keep their
        // stored value.
        $fullscreenelement = $mform->createElement(
            'selectyesno',
            'ethiclens_require_fullscreen',
            get_string('require_fullscreen', 'quizaccess_ethiclens')
        );
        $mform->insertElementBefore($fullscreenelement, 'security');
        $mform->addHelpButton('ethiclens_require_fullscreen', 'require_fullscreen', 'quizaccess_ethiclens');
        $isnewquiz = empty($quizform->get_instance());
        $fullscreendefault = $isnewquiz
            ? \quizaccess_ethiclens\fullscreen_policy::site_default()
            : 0;
        $mform->setDefault('ethiclens_require_fullscreen', $fullscreendefault);
        $mform->hideIf('ethiclens_require_fullscreen', 'ethiclens_enabled', 'eq', 0);
    }

    /**
     * Save any submitted settings when the quiz settings form is submitted.
     *
     * @param stdClass $quiz the data from the quiz form, including $quiz->id.
     */
    public static function save_settings($quiz) {
        global $DB;

        $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $quiz->id]);

        // Normalize the value (could be '0', '1', 0, 1, null, etc.).
        $enabled = !empty($quiz->ethiclens_enabled) ? 1 : 0;
        $piiformat = !empty($quiz->ethiclens_pii_format)
            ? $quiz->ethiclens_pii_format
            : \quizaccess_ethiclens\pii_format::site_default();
        $practicemode = !empty($quiz->ethiclens_practice_mode) ? 1 : 0;
        // New quizzes inherit the site default; an existing record keeps its
        // value when a partial/legacy save omits the field.
        if (isset($quiz->ethiclens_require_fullscreen)) {
            $requirefullscreen = !empty($quiz->ethiclens_require_fullscreen) ? 1 : 0;
        } else if ($record) {
            $requirefullscreen = (int) $record->require_fullscreen;
        } else {
            $requirefullscreen = \quizaccess_ethiclens\fullscreen_policy::site_default();
        }

        if ($record) {
            // Update existing record.
            $record->enabled = $enabled;
            $record->pii_format = $piiformat;
            $record->practice_mode = $practicemode;
            $record->require_fullscreen = $requirefullscreen;
            $DB->update_record('quizaccess_ethiclens', $record);
        } else if ($enabled) {
            // Insert new record only if enabled.
            $record = new stdClass();
            $record->quizid = $quiz->id;
            $record->enabled = 1;
            $record->pii_format = $piiformat;
            $record->practice_mode = $practicemode;
            $record->require_fullscreen = $requirefullscreen;
            $DB->insert_record('quizaccess_ethiclens', $record);
        }
    }

    /**
     * Delete any rule-specific settings when the quiz is deleted.
     *
     * @param stdClass $quiz the data from the database, including $quiz->id.
     */
    public static function delete_settings($quiz) {
        global $DB;
        $DB->delete_records('quizaccess_ethiclens', ['quizid' => $quiz->id]);
    }

    /**
     * Return the bits of SQL needed to load settings in one DB query.
     *
     * @param int $quizid the id of the quiz we are loading settings for.
     * @return array with three elements: fields, joins, params.
     */
    public static function get_settings_sql($quizid): array {
        return [
            'ethiclens.enabled AS ethiclens_enabled, ' .
                'ethiclens.pii_format AS ethiclens_pii_format, ' .
                'ethiclens.practice_mode AS ethiclens_practice_mode, ' .
                'ethiclens.require_fullscreen AS ethiclens_require_fullscreen',
            'LEFT JOIN {quizaccess_ethiclens} ethiclens ON ethiclens.quizid = quiz.id',
            [],
        ];
    }
}
