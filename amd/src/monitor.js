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
 * EthicLens — Tab 2 Monitor (Quiz Tab)
 *
 * v0.6.0 — Thin shell architecture.
 *
 * AMD module loaded in the quiz attempt popup (Tab 2). This is a glue layer
 * that handles Moodle-specific concerns:
 *
 * 1. BroadcastChannel connection to Tab 1 ('ethiclens-quiz-{quizId}')
 * 2. Quiz submission/navigation detection and notifying Tab 1 lifecycle events
 * 3. Polling for the SDK and calling initStudentOverlay() which handles:
 *    - Camera/screen preview overlay
 *    - Chat relay with the proctor
 *    - Tab-switch detection + student alert emission
 *
 * All UI rendering (overlay, chat, etc.) is delegated to the SDK.
 * This module does NOT create any DOM elements; it only toggles body classes
 * that drive the server-side blocking shell rendered by rule.php (ADR-0022).
 *
 * Config received from PHP (rule.php::setup_attempt_page):
 *   - quizId: Moodle quiz ID (used for BroadcastChannel name)
 *   - overlayContainerId: DOM element ID for the student overlay container
 *
 * @module     quizaccess_ethiclens/monitor
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([
    'quizaccess_ethiclens/uuid',
    'quizaccess_ethiclens/tab2-session-end-policy',
    'quizaccess_ethiclens/monitor-message-policy',
    'quizaccess_ethiclens/monitor-overlay-episode',
    'quizaccess_ethiclens/monitor-overlay-retry'
], function(uuid, sessionEndPolicy, MonitorMessagePolicy, MonitorOverlayEpisode,
    MonitorOverlayRetry) {
    'use strict';

    /** @type {BroadcastChannel|null} */
    var channel = null;

    /** @type {string} Unique id for this page load (liveness scoping). */
    var tab2PageId = '';

    /** @type {string} Popup instance id, provided by the plugin at open time. */
    var tab2InstanceId = '';

    var TAB2_INSTANCE_STORAGE_PREFIX = 'ethiclens-tab2-instance-';

    /** @type {string} Overlay lifecycle: idle | initializing | ready | failed */
    var overlayState = 'idle';

    /** @type {number} SDK (re)load attempts made so far */
    var overlayAttempts = 0;

    /** @type {boolean} Whether the current failure episode was already alerted */
    var overlayFailureAlertSent = false;

    /** @type {Object|null} Persisted overlay failure episode */
    var overlayEpisode = null;

    /** @type {Object|null} Monitor config captured for async callbacks */
    var monitorConfig = null;

    /** @type {boolean} Whether Tab 1 has sent at least one state signal */
    var tab1Healthy = false;

    /** @type {boolean} Whether an unlock is waiting for the overlay to be ready */
    var pendingUnlock = false;

    /** @type {string|null} Verbatim shell HTML, used by the anti-tamper guard */
    var shellTemplate = null;

    /** @type {boolean} Whether the shell anti-tamper guard is armed */
    var shellGuardArmed = false;

    /** @type {MutationObserver|null} Shell anti-tamper observer */
    var shellGuardObserver = null;

    /** @type {number|null} Shell anti-tamper interval id */
    var shellGuardTimer = null;

    /** @type {boolean} Coalesces shell-guard checks per animation frame */
    var shellGuardRafPending = false;

    /** @type {boolean} Whether the shell has ever been seen in the DOM */
    var shellSeenInDom = false;

    /** @type {boolean} Whether the shell grace period has elapsed (revealed) */
    var shellRevealed = false;

    /** @type {boolean} True while the plugin itself mutates the shell DOM */
    var shellMutating = false;

    /** @type {string} Last emitted shell diagnostic signature (dedupe) */
    var lastShellDiagSignature = '';

    /** @type {number} Grace period before the server shell is shown (ms) */
    var SHELL_GRACE_MS = 3000;

    /** @type {number|null} Timer that reveals the shell after the grace period */
    var shellRevealTimer = null;

    /** @type {number} Tab-2 presence heartbeat interval (ms) */
    var TAB2_PRESENCE_HEARTBEAT_MS = 2000;

    /** @type {number|null} Adapter-owned presence heartbeat timer */
    var tab2PresenceTimer = null;

    /** @type {number} Consecutive checks with the shell missing */
    var shellMissingChecks = 0;

    /** @type {number} Max SDK load attempts before failing closed */
    var MAX_OVERLAY_ATTEMPTS = MonitorOverlayRetry.MAX_ATTEMPTS;

    /** @type {number} SDK availability poll interval (ms) */
    var SDK_POLL_INTERVAL_MS = MonitorOverlayRetry.POLL_INTERVAL_MS;

    /** @type {number} SDK availability poll attempts per load attempt (15s) */
    var SDK_POLL_MAX_ATTEMPTS = MonitorOverlayRetry.POLL_MAX_ATTEMPTS;

    /** @type {number} Gate integrity check interval (ms). */
    var FULLSCREEN_GATE_GUARD_MS = 500;


    /**
     * Delay before an automatic new retry cycle after a failed one. The cycle
     * itself is ~3 x 15s poll. Retries stay silent after the first failure
     * alert for the episode (the manual button is the fast path).
     * @type {number}
     */
    var OVERLAY_AUTO_RETRY_MS = MonitorOverlayRetry.AUTO_RETRY_MS;

    /** @type {boolean} Whether Tab 1 has been detected alive */
    var tab1Alive = false;

    /** @type {boolean} Whether disconnected state was confirmed */
    var lockEscalated = false;

    /** @type {boolean} Whether an auto-reload was already triggered */
    var autoReloadTriggered = false;

    /** @type {number|null} Grace timer ID before escalating lock */
    var disconnectGraceTimer = null;

    /** @type {boolean} Whether Tab 1 reload transition is pending */
    var reloadPending = false;

    /** @type {number} Timestamp of last tab1_reloading signal */
    var reloadSignalAt = 0;

    /** @type {boolean} Whether the session ended normally (terminal) */
    var sessionEnded = false;

    /** @type {number} Last chat message timestamp seen in Tab 2 */
    var tab2LastMessageTs = 0;

    // --- Opt-in fullscreen gate (ADR-0030) --------------------------------

    /** @type {boolean} Whether the gate is initialized for this page. */
    var fullscreenGateStarted = false;

    /** @type {HTMLElement|null} */
    var fullscreenGateEl = null;

    /** @type {string|null} Verbatim gate HTML for the anti-tamper guard */
    var fullscreenGateTemplate = null;

    /** @type {HTMLElement|null} */
    var fullscreenGateTitle = null;

    /** @type {HTMLElement|null} */
    var fullscreenGateProblem = null;

    /** @type {HTMLElement|null} */
    var fullscreenGateSkipButton = null;

    /** @type {HTMLElement|null} */
    var fullscreenGateSkipWrap = null;

    /** @type {Function|null} SDK fullscreen state unsubscribe. */
    var fullscreenGateUnsubscribe = null;

    /** @type {number|null} Gate integrity interval (not fullscreen detection). */
    var fullscreenGateGuardTimer = null;

    /** @type {number|null} Retry timer while the gate markup is injected. */
    var fullscreenGateInitTimer = null;

    /** @type {boolean} Student chose to continue without fullscreen. */
    var fullscreenGateSkip = false;

    /** @type {boolean} Skip alert already emitted for this page/session. */
    var fullscreenGateAlertSent = false;

    /** @type {boolean} Whether the gate overlay is currently active. */
    var fullscreenGateActive = false;

    /** @type {string} Reason passed to the skip alert. */
    var fullscreenGateSkipReason = 'manual';

    /** @type {Object|null} Monitor config captured for the gate. */
    var fullscreenGateConfig = null;

    /** @type {string} sessionStorage key for the skip flag. */
    var fullscreenGateSkipStorageKey = '';

    /** @type {string} sessionStorage key for the durable skip-seen marker. */
    var fullscreenGateSkipSeenStorageKey = '';

    /** @type {string} sessionStorage key for native fullscreen confirmation. */
    var fullscreenGateNativeStorageKey = '';

    /** @type {Element|null} Focus restored when the gate closes. */
    var fullscreenGatePreviousFocus = null;

    /** @type {Function|null} Gate keydown focus-trap handler. */
    var fullscreenGateKeydownHandler = null;

    /**
     * Whether verbose monitor diagnostics are enabled.
     *
     * Mirrors the SDK debug gate (`window.ETHICLENS_SDK_DEBUG`) so production
     * consoles stay clean; only `console.error` remains unfiltered.
     *
     * @returns {boolean} True when debug logging is enabled.
     */
    function isMonitorDebugEnabled() {
        try {
            return Boolean((window).ETHICLENS_SDK_DEBUG);
        } catch (e) {
            return false;
        }
    }

    /**
     * Gated `console.log` for monitor diagnostics.
     */
    function monLog() {
        if (!isMonitorDebugEnabled()) {
            return;
        }
        // eslint-disable-next-line no-console
        console.log.apply(console, arguments);
    }

    /**
     * Gated `console.warn` for monitor diagnostics.
     */
    function monWarn() {
        if (!isMonitorDebugEnabled()) {
            return;
        }
        // eslint-disable-next-line no-console
        console.warn.apply(console, arguments);
    }

    /**
     * sessionStorage key marking a normally-ended session for this quiz.
     *
     * Lets a Tab 2 reload after the session ended restore the unlocked state
     * instead of re-locking the quiz on init (Tab 1 no longer exists to send
     * the terminal message).
     *
     * Sibling contract: the SDK overlay bridge keeps its own equivalent marker
     * (`pa-session-ended-q<quizId>`, see student-overlay-bridge.ts
     * `sessionEndStorageKey`) so both surfaces survive the same reload. They
     * are reset together by `proctoring_ready`; keep them in sync.
     *
     * @param {number} quizId - Moodle quiz ID
     * @returns {string} Storage key
     */
    function sessionEndedStorageKey(quizId) {
        return 'ethiclens-tab2-session-ended-' + String(quizId);
    }

    /**
     * Persist/clear the terminal-ended marker for this quiz.
     *
     * @param {number} quizId - Moodle quiz ID
     * @param {boolean} ended - Whether the session ended normally
     */
    function setSessionEndedMarker(quizId, ended) {
        try {
            if (ended) {
                window.sessionStorage.setItem(sessionEndedStorageKey(quizId), '1');
            } else {
                window.sessionStorage.removeItem(sessionEndedStorageKey(quizId));
            }
        } catch (e) {
            // sessionStorage may be unavailable; non-fatal.
        }
    }

    /**
     * Read the terminal-ended marker for this quiz.
     *
     * @param {number} quizId - Moodle quiz ID
     * @returns {boolean} True when the session ended normally
     */
    function hasSessionEndedMarker(quizId) {
        try {
            return window.sessionStorage.getItem(sessionEndedStorageKey(quizId)) === '1';
        } catch (e) {
            return false;
        }
    }

    /**
     * sessionStorage key the SDK overlay bridge uses for its own end marker.
     *
     * Sibling contract (see `sessionEndedStorageKey`): the SDK persists its own
     * end marker (`pa-session-ended-q<quizId>`, see student-overlay-bridge.ts
     * `sessionEndStorageKey`) so a Tab-2 reload can restore the terminal panel.
     * Both markers must be cleared together when a new session starts.
     *
     * @param {number} quizId - Moodle quiz ID
     * @returns {string} Storage key
     */
    function sdkSessionEndedStorageKey(quizId) {
        return 'pa-session-ended-q' + String(quizId);
    }

    /**
     * Clear the SDK overlay bridge's persisted end marker.
     *
     * The monitor is the side that handles `proctoring_ready`, and on a Tab-2
     * that reloaded after a normal end the SDK bridge does not exist yet to
     * clear its own marker via `resumeFromSessionEnd`. Without this, rebuilding
     * the overlay would restore the terminal end panel from storage instead of
     * the live proctoring card. Keep the key in sync with the SDK.
     *
     * @param {number} quizId - Moodle quiz ID
     */
    function clearSdkSessionEndMarker(quizId) {
        try {
            window.sessionStorage.removeItem(sdkSessionEndedStorageKey(quizId));
        } catch (e) {
            // sessionStorage may be unavailable; non-fatal.
        }
    }

    /** @type {Function|null} Capturing listener used while lock is active */
    var interactionBlocker = null;

    /** @type {Function|null} Capturing keydown listener used while lock is active */
    var keydownBlocker = null;

    /**
     * Quiz interaction controls blocked while hard-lock is active.
     *
     * Keep this selector in sync with:
     * - ethiclens-platform/frontend/sdk/ui/student-overlay.ts
     * - quizaccess_ethiclens/styles_tab2_lock.css
     *
     * @type {string}
     */
    var QUIZ_INTERACTION_SELECTOR =
        '#responseform, ' +
        'form[action*="processattempt.php"], ' +
        'form[action*="processattempt"], ' +
        '.submitbtns, ' +
        '.mod_quiz-next-nav, ' +
        '.qn_buttons, ' +
        '.othernav, ' +
        '.que';

    /**
     * Return the stable id for this page load.
     *
     * The id lets Tab 1 distinguish a late unload from an old page (for example
     * a bfcache entry) from the page that is currently reporting presence.
     *
     * @returns {string} Page id.
     */
    function getTab2PageId() {
        if (!tab2PageId) {
            try {
                tab2PageId = uuid.safeRandomUUID();
            } catch (e) {
                tab2PageId = 'page-' + Date.now() + '-' + Math.random().toString(16).slice(2);
            }
        }
        return tab2PageId;
    }

    /**
     * Read the ownership id written by the plugin for this popup.
     *
     * @param {Object} config - Monitor config.
     * @returns {string} Instance id, or empty when unavailable.
     */
    function readTab2InstanceId(config) {
        try {
            var quizId = config && config.quizId || 0;
            return String(window.sessionStorage.getItem(
                TAB2_INSTANCE_STORAGE_PREFIX + String(quizId)
            ) || '');
        } catch (e) {
            return '';
        }
    }

    /**
     * Reload the instance id from storage. Never invents a new id.
     *
     * @param {Object} config - Monitor config.
     * @returns {boolean} True when an id is available.
     */
    function loadTab2InstanceId(config) {
        tab2InstanceId = readTab2InstanceId(config);
        return tab2InstanceId !== '';
    }

    /**
     * Show a blocking message when the popup has no ownership id.
     */
    function showTab2IdentityBlockedPanel() {
        if (!document.body || document.getElementById('ethiclens-tab2-identity-error')) {
            return;
        }
        var panel = document.createElement('div');
        panel.id = 'ethiclens-tab2-identity-error';
        panel.setAttribute('role', 'alert');
        panel.style.cssText = [
            'position:fixed',
            'inset:0',
            'z-index:2147483647',
            'display:flex',
            'align-items:center',
            'justify-content:center',
            'padding:24px',
            'background:#fff',
            'color:#111827',
            'font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif',
            'text-align:center'
        ].join(';');
        panel.textContent = monitorConfig && monitorConfig.str
            && monitorConfig.str.tab2_identity_lost || '';
        document.body.appendChild(panel);
        if (monitorConfig && monitorConfig.enableHardLock) {
            document.body.classList.add('ethiclens-tab2-locked');
            document.body.classList.remove('ethiclens-tab2-unlocked');
        }
    }

    /**
     * Send a message to Tab 1 via BroadcastChannel.
     *
     * @param {string} type - Message type
     * @param {Object} [data] - Additional data
     */
    function sendMessage(type, data) {
        if (!channel) {
            return false;
        }
        var blockId = monitorConfig && monitorConfig.blockId || '';
        try {
            return MonitorMessagePolicy.send(
                channel,
                type,
                data,
                blockId,
                tab2InstanceId,
                getTab2PageId(),
                Date.now()
            );
        } catch (e) {
            // Channel may be closed.
            // eslint-disable-next-line no-console
            monWarn('[EthicLens Monitor] Failed to send message:', e);
            return false;
        }
    }

    /**
     * Announce this page to Tab 1.
     *
     * Used on initial channel setup and again after a bfcache restore so Tab 1
     * can cancel a pending close and refresh its state.
     *
     * @param {boolean} [restored] - True after a bfcache restore.
     */
    function sendTab2Ready(restored) {
        sendMessage('tab2_ready', {
            attemptPage: !!(monitorConfig && monitorConfig.enableHardLock),
            sessionId: (monitorConfig && monitorConfig.blockId) || '',
            overlayState: overlayState,
            restored: restored === true
        });
    }

    /**
     * Announce that the Tab-2 document is loaded, before the SDK overlay boots.
     *
     * This is a raw liveness observation, not a second ready/overlay state. It
     * lets Tab 1 clear a closed episode before `initOverlay()` finishes; the
     * SDK still owns the recovery decision and alert emission.
     */
    function sendTab2Loaded() {
        sendMessage('tab2_loaded', {});
    }

    /**
     * Re-announce state that was discarded while the block id was unknown.
     *
     * Only ready/failed overlay states are replayed: idle/initializing would
     * otherwise be interpreted by Tab 1 as a successful ready transition.
     */
    function resyncBlockScopedMessages() {
        if (!monitorConfig || !monitorConfig.blockId) {
            return;
        }
        sendTab2Ready();
        if (overlayState === 'ready' || overlayState === 'failed') {
            sendMessage('tab2_overlay_state', {
                failed: overlayState === 'failed',
                sessionId: monitorConfig.blockId || ''
            });
        }
    }

    /**
     * Build the session/attempt scope attached to quiz lifecycle messages.
     *
     * @returns {{sessionId: string, attemptId: number}} Scope payload.
     */
    function getQuizFinishScope() {
        var config = monitorConfig || {};
        return {
            sessionId: config.blockId || '',
            attemptId: Number(config.attemptId || 0)
        };
    }

    /**
     * Resolve Tab-2 chat watermark isolated by quiz id.
     *
     * @param {number} quizId - Moodle quiz id
     * @returns {number} Last message timestamp in ms
     */
    function getLastMessageTsForQuiz(quizId) {
        if (tab2LastMessageTs > 0) {
            return tab2LastMessageTs;
        }

        try {
            var registry = window.__paTab2StateByQuiz || {};
            var state = registry[String(quizId)] || {};
            return Number(state.lastMessageTs || 0);
        } catch (_e) {
            return 0;
        }
    }

    /**
     * Check whether the event target belongs to quiz interaction controls.
     *
     * @param {EventTarget|null} target - Event target
     * @returns {boolean} True when target belongs to quiz controls
     */
    function isQuizInteractionTarget(target) {
        if (!target || !target.closest) {
            return false;
        }

        return !!target.closest(QUIZ_INTERACTION_SELECTOR);
    }

    /**
     * Check whether a keydown must stay available for browser/system actions.
     *
     * @param {KeyboardEvent} event - Keyboard event
     * @returns {boolean} True when this shortcut should remain allowed
     */
    function isAllowedBrowserShortcut(event) {
        var key = (event.key || '').toLowerCase();

        if (event.key === 'F5' || event.key === 'F12') {
            return true;
        }

        if (event.ctrlKey || event.metaKey) {
            return key === 'r' || key === 'i' || key === 'j' || key === 'u' ||
                key === 'c' || key === 'x' || key === 'v' || key === 'a';
        }

        return false;
    }

    /**
     * Block potentially dangerous interactions while Tab 2 is hard-locked.
     *
     * @param {Event} event - Browser event being captured
     */
    function blockInteraction(event) {
        if (!document.body || !document.body.classList.contains('ethiclens-tab2-locked')) {
            return;
        }

        if (!isQuizInteractionTarget(event.target)) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        if (typeof event.stopImmediatePropagation === 'function') {
            event.stopImmediatePropagation();
        }
    }

    /**
     * Block typing/enter shortcuts inside quiz controls while locked.
     *
     * Keeps browser/system shortcuts (reload, devtools, clipboard) available.
     *
     * @param {KeyboardEvent} event - Keyboard event being captured
     */
    function blockQuizKeydown(event) {
        if (!document.body || !document.body.classList.contains('ethiclens-tab2-locked')) {
            return;
        }

        if (isAllowedBrowserShortcut(event)) {
            return;
        }

        if (!isQuizInteractionTarget(event.target)) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        if (typeof event.stopImmediatePropagation === 'function') {
            event.stopImmediatePropagation();
        }
    }

    /**
     * Enable lock-time interaction guards.
     */
    function enableInteractionBlocker() {
        if (interactionBlocker || keydownBlocker) {
            return;
        }

        interactionBlocker = blockInteraction;
        keydownBlocker = blockQuizKeydown;
        document.addEventListener('click', interactionBlocker, true);
        document.addEventListener('submit', interactionBlocker, true);
        document.addEventListener('keydown', keydownBlocker, true);
    }

    /**
     * Disable lock-time interaction guards.
     */
    function disableInteractionBlocker() {
        if (!interactionBlocker && !keydownBlocker) {
            return;
        }

        if (interactionBlocker) {
            document.removeEventListener('click', interactionBlocker, true);
            document.removeEventListener('submit', interactionBlocker, true);
        }
        if (keydownBlocker) {
            document.removeEventListener('keydown', keydownBlocker, true);
        }
        interactionBlocker = null;
        keydownBlocker = null;
    }

    /**
     * Start lock escalation timer to detect disconnected load.
     *
     * If Tab 1 does not answer quickly, we keep lock active and wait for
     * a future reconnect signal from Tab 1.
     */
    function startDisconnectGraceTimer() {
        if (disconnectGraceTimer !== null) {
            return;
        }

        disconnectGraceTimer = window.setTimeout(function() {
            disconnectGraceTimer = null;
            if (!tab1Alive) {
                lockEscalated = true;
            }
        }, 1500);
    }

    /**
     * Lock Tab 2 interactions until Tab 1 is validated.
     *
     * @param {Object} config - Monitor config from PHP
     */
    function lockTab2(config) {
        if (!config.enableHardLock || !document.body) {
            return;
        }

        document.body.classList.add('ethiclens-tab2-locked');
        enableInteractionBlocker();
        startDisconnectGraceTimer();
        armShellGuard();
    }

    /**
     * Reload the page once when disconnected state recovers.
     *
     * @param {Object} config - Monitor config from PHP
     */
    function maybeAutoReloadOnReconnect(config) {
        if (!config.autoReloadOnReconnect || !lockEscalated || autoReloadTriggered) {
            return;
        }

        var storageKey = 'ethiclens-tab2-last-autoreload-' + String(config.quizId);
        var now = Date.now();
        var previous = Number(window.sessionStorage.getItem(storageKey) || '0');

        if (now - previous < 8000) {
            return;
        }

        autoReloadTriggered = true;
        window.sessionStorage.setItem(storageKey, String(now));
        window.location.reload();
    }

    /**
     * Accept fresh reconnect signals after tab1_reloading.
     *
     * @param {number|undefined} timestamp - Incoming message timestamp
     * @returns {boolean} True when unlock can proceed
     */
    function allowUnlockAfterReloadPending(timestamp) {
        if (!reloadPending) {
            return true;
        }

        if (typeof timestamp !== 'number' || timestamp < reloadSignalAt) {
            return false;
        }

        reloadPending = false;
        return true;
    }

    /**
     * Apply the unlocked DOM state for Tab 2.
     *
     * Removes the lock class, restores the unlocked marker and disarms the
     * capturing interaction guards. Needed because PHP pre-renders
     * `ethiclens-tab2-locked` on every attempt/summary load: a Tab 2 that
     * reloads or navigates after a terminal end must clear it again, or the
     * stylesheet's `pointer-events: none` strands the quiz controls. Safe to
     * call repeatedly.
     *
     * @param {Object} config - Monitor config from PHP
     */
    function applyUnlockedState(config) {
        if (!config.enableHardLock || !document.body) {
            return;
        }

        document.body.classList.remove('ethiclens-tab2-locked');
        document.body.classList.add('ethiclens-tab2-unlocked');
        disableInteractionBlocker();
        disarmShellGuard();
    }

    /**
     * Apply the locked DOM state for Tab 2 without arming the grace timer.
     *
     * Used for a terminal, involuntary stop (block cap / duplicate device)
     * where the attempt is still open and must stay blocked until a new
     * supervised session starts (ADR-0019).
     *
     * @param {Object} config - Monitor config from PHP
     */
    function applyLockedState(config) {
        if (!config.enableHardLock || !document.body) {
            return;
        }

        document.body.classList.remove('ethiclens-tab2-unlocked');
        document.body.classList.add('ethiclens-tab2-locked');
        enableInteractionBlocker();
        armShellGuard();
    }

    /**
     * Handle an end-of-session notification from Tab 1.
     *
     * Normal endings are terminal but leave the quiz usable so the student can
     * submit or review. An involuntary stop (block cap / duplicate device)
     * keeps the quiz blocked: the attempt is still open and no longer
     * supervised, and it must stay locked until a new session starts.
     *
     * @param {Object} config - Monitor config from PHP
     * @param {string} [reason] - Session end reason from Tab 1
     */
    function handleSessionEnded(config, reason) {
        if (sessionEnded) {
            // Terminal state is idempotent: the original broadcast and the
            // Tab-1 probe replay can both deliver `session_ended`.
            return;
        }
        sessionEnded = true;
        stopFullscreenGate();

        if (disconnectGraceTimer !== null) {
            window.clearTimeout(disconnectGraceTimer);
            disconnectGraceTimer = null;
        }

        reloadPending = false;
        lockEscalated = false;

        // The session is over: stop the presence heartbeat so Tab 1's watchdog
        // is not the one that flags the (now expected) end.
        stopTab2PresenceHeartbeat();

        // An involuntary stop (block cap / duplicate device / closed run) keeps
        // the quiz blocked. A proctor expel is also blocking in production
        // (billable): the attempt is still open and now unsupervised, so it must
        // stay locked until a new session starts. In demo/test/practice the
        // expel is a normal, non-blocking end (ADR-0023 §6). `run_closed` is
        // always blocking (ADR-0026) and, like the others here, must NOT
        // persist the "ended" marker (a reload must stay locked via PHP).
        var result = sessionEndPolicy.apply(reason, config.mode || '', {
            isOverlayReady: function() {
                return overlayState === 'ready';
            },
            applyLockedState: function() {
                applyLockedState(config);
            },
            cancelShellReveal: cancelShellReveal,
            revealShell: revealShell,
            setOverlayEnded: function() {
                overlayState = 'ended';
                setOverlayBodyState('ended');
            },
            setSessionEndedMarker: function() {
                setSessionEndedMarker(config.quizId, true);
            },
            unlock: function() {
                applyUnlockedState(config);
            }
        });
        if (result.blocked) {
            // Do NOT persist the "ended" marker: a Tab-2 reload must stay
            // locked (PHP re-renders the locked class) until Tab 1 starts a
            // new supervised session. Without the SDK overlay the shell is the
            // only surface, so the policy reveals it before this log.
            // eslint-disable-next-line no-console
            monLog('[EthicLens Monitor] Session stopped involuntarily — Tab 2 stays locked');
            return;
        }

        // eslint-disable-next-line no-console
        monLog('[EthicLens Monitor] Session ended — Tab 2 unlocked');
    }

    /**
     * Mark Tab 1 as alive and unlock Tab 2 safely.
     *
     * @param {Object} config - Monitor config from PHP
     */
    function unlockTab2(config) {
        if (sessionEnded) {
            return;
        }
        tab1Alive = true;
        setSessionEndedMarker(config.quizId, false);
        if (disconnectGraceTimer !== null) {
            window.clearTimeout(disconnectGraceTimer);
            disconnectGraceTimer = null;
        }

        applyUnlockedState(config);

        maybeAutoReloadOnReconnect(config);
    }

    /**
     * Request an unlock for an active session (fail-closed).
     *
     * The quiz only unlocks once the SDK overlay is ready. Until then the hard
     * lock (and the server-side shell) stay in place and the request is
     * remembered, so the overlay unlocks as soon as it becomes ready.
     *
     * @param {Object} config - Monitor config from PHP
     */
    function maybeUnlock(config) {
        if (sessionEnded) {
            return;
        }
        tab1Healthy = true;
        if (overlayState !== 'ready') {
            pendingUnlock = true;
            return;
        }
        pendingUnlock = false;
        unlockTab2(config);
    }

    /**
     * Project the SDK-owned fullscreen state into the navigation snapshot.
     *
     * The snapshot is taken during click/pagehide, before the document is
     * destroyed. getFullscreenState() is a synchronous read of the SDK store.
     * When the bridge is unavailable or destroyed, the snapshot omits the
     * fullscreen fields instead of assuming a windowed state; the SDK then
     * uses its stable grace. This intentionally replaces the previous boolean
     * that was always derived from the DOM.
     *
     * @returns {Object|null} Fullscreen projection, or null when unavailable
     */
    function readFullscreenSnapshot() {
        try {
            var api = window.EthicLens;
            if (!api || typeof api.getFullscreenState !== 'function') {
                return null;
            }
            var state = api.getFullscreenState();
            if (!state || state.available !== true) {
                return null;
            }
            var fullscreen = state.fullscreen === true;
            return {
                fullscreen: fullscreen,
                fullscreenMode: fullscreen
                    ? (state.native === true ? 'native' : 'api')
                    : 'unknown'
            };
        } catch (error) {
            return null;
        }
    }

    /**
     * Detect when the quiz is submitted/finished.
     *
     * Watches for navigation to the quiz summary or review page, and
     * intercepts the "Submit all and finish" confirmation.
     */
    function watchForQuizFinish() {
        /**
         * Whether a link only moves within the current quiz document.
         *
         * Moodle's Quiz navigation uses anchors such as
         * `attempt.php?attempt=818&cmid=3#question-818-5`. That changes the hash
         * but does not unload the page, so it must not be treated as a full
         * navigation. Only path/search/query changes are document navigations.
         *
         * @param {HTMLAnchorElement} link - Clicked link.
         * @returns {boolean} True for same-document hash links.
         */
        var isSameDocumentHashLink = function(link) {
            if (!link || !link.href || !link.hash) {
                return false;
            }
            try {
                var target = new URL(link.href, window.location.href);
                var current = new URL(window.location.href);
                return target.origin === current.origin
                    && target.pathname === current.pathname
                    && target.search === current.search;
            } catch (e) {
                return false;
            }
        };

        /**
         * Mark this page as navigating away to suppress focus-loss alerts.
         */
        var markNavigatingAway = function() {
            var snapshot = null;
            try {
                var geometry = {
                    width: window.outerWidth,
                    height: window.outerHeight,
                    x: window.screenX,
                    y: window.screenY
                };
                if (
                    Number.isFinite(geometry.width)
                    && Number.isFinite(geometry.height)
                    && Number.isFinite(geometry.x)
                    && Number.isFinite(geometry.y)
                    && geometry.width > 0
                    && geometry.height > 0
                ) {
                    snapshot = {
                        geometry: geometry,
                        devicePixelRatio: Number(window.devicePixelRatio) || 0
                    };
                    var fullscreenState = readFullscreenSnapshot();
                    if (fullscreenState) {
                        snapshot.fullscreen = fullscreenState.fullscreen;
                        snapshot.fullscreenMode = fullscreenState.fullscreenMode;
                    }
                }
            } catch (error) {
                snapshot = null;
            }
            sendMessage('tab2_navigating_away', {
                sessionId: (monitorConfig && monitorConfig.blockId) || '',
                snapshot: snapshot
            });
        };

        /**
         * Mark navigation intent when student clicks quiz page navigation.
         *
         * Covers next/previous/question-palette flows so Tab 1 can apply a
         * grace window and avoid false `tab2_closed` alerts.
         *
         * @param {MouseEvent} e - Captured click event.
         */
        var onQuizNavigationClick = function(e) {
            var target = e.target;
            if (!target || !target.closest) {
                return;
            }

            var link = target.closest('a[href]');

            // Question-palette anchors such as `#question-818-5` only move
            // the current document. Marking them as navigation would leave
            // Tab 2 in `isNavigatingAway` until pagehide, which never arrives.
            if (isSameDocumentHashLink(link)) {
                return;
            }

            if (target.closest('.mod_quiz-next-nav, .qn_buttons, .othernav')) {
                markNavigatingAway();
                return;
            }

            // Cover quiz links outside the standard next/previous controls,
            // such as summary and review links.
            if (link && link.href && link.href.indexOf('/mod/quiz/') !== -1) {
                markNavigatingAway();
            }
        };

        document.addEventListener('click', onQuizNavigationClick, true);
        // Do not mark `popstate` as navigation: same-document hash/back-forward
        // changes never unload the page. Real document navigations are covered
        // by pagehide/liveness page ids above.

        // Method 1: Mark the submit click as navigation only. The authoritative
        // close is server-side (attempt_submitted -> student-finish). Never send
        // quiz_finished here: a rejected submit would otherwise end supervision
        // and unlock Tab 2 while the attempt is still open.
        document.addEventListener('click', function(e) {
            var target = e.target;
            if (target && (
                target.getAttribute('data-action') === 'save' ||
                (target.classList && target.classList.contains('btn-primary') &&
                 target.closest('.confirmation-dialogue'))
            )) {
                // eslint-disable-next-line no-console
                monLog('[EthicLens Monitor] Quiz submission detected');
                markNavigatingAway();
            }
        }, true);

        // Method 1b: Any quiz form submit means page navigation.
        document.addEventListener('submit', function() {
            markNavigatingAway();
        }, true);

        // Method 2: Watch for page unload. `pagehide` is the authoritative
        // signal: `beforeunload` may be cancelled and does not prove unload.
        // A page entering bfcache is navigation, not a close.
        var tab2UnloadingSent = false;
        var markUnloading = function(event) {
            if (tab2UnloadingSent) {
                return;
            }
            if (event && event.persisted) {
                tab2UnloadingSent = true;
                markNavigatingAway();
                return;
            }
            tab2UnloadingSent = true;
            sendMessage('tab2_unloading', {
                sessionId: (monitorConfig && monitorConfig.blockId) || ''
            });
        };

        var markRestored = function(event) {
            if (!event || !event.persisted) {
                return;
            }
            tab2UnloadingSent = false;
            if (sessionEnded) {
                return;
            }
            // A bfcache restore does not run init() again. Give the restored
            // page a new liveness id: Tab 1 may already know this document's
            // old id as an older page (for example A -> B -> back to A).
            tab2PageId = '';
            loadTab2InstanceId(monitorConfig);
            if (!tab2InstanceId) {
                stopTab2PresenceHeartbeat();
                showTab2IdentityBlockedPanel();
                return;
            }
            // Re-announce this page so Tab 1 cancels a pending close and
            // refreshes the session. `restored` lets Tab 1 cancel a pending
            // Tab-1 navigation episode after a bfcache restore.
            sendTab2Ready(true);
            sendTab2Presence(true);
            startTab2PresenceHeartbeat();
        };

        window.addEventListener('pagehide', markUnloading);
        window.addEventListener('pageshow', markRestored);

        // Method 3: Check if we're on the review page (quiz already finished).
        if (window.location.href.indexOf('review.php') !== -1) {
            // eslint-disable-next-line no-console
            monLog('[EthicLens Monitor] Quiz review page detected — quiz is finished');
            // The review page survives the submission navigation, so it may
            // not have received the live session_ended message. Always stop
            // this tab's heartbeat, but only persist the terminal marker for a
            // review that matches the attempt this session supervised.
            if (monitorConfig) {
                sessionEnded = true;
                if (disconnectGraceTimer !== null) {
                    window.clearTimeout(disconnectGraceTimer);
                    disconnectGraceTimer = null;
                }
                stopTab2PresenceHeartbeat();
            }

            // review.php is terminal for Tab 1 only when its attempt matches
            // the attempt the session supervised. Zero/unknown is fail-closed.
            var pageAttemptId = Number(
                (monitorConfig && monitorConfig.attemptId) || 0
            );
            var currentAttemptId = Number(
                (monitorConfig && monitorConfig.currentAttemptId) || 0
            );
            var isSupervisedReview = pageAttemptId > 0 &&
                currentAttemptId > 0 &&
                pageAttemptId === currentAttemptId;
            if (isSupervisedReview && monitorConfig) {
                setSessionEndedMarker(monitorConfig.quizId, true);
                applyUnlockedState(monitorConfig);
                sendMessage('quiz_finished', getQuizFinishScope());
            } else {
                // eslint-disable-next-line no-console
                monLog('[EthicLens Monitor] Review page is not the supervised attempt; not finishing session');
            }
        }
    }

    /**
     * Set up the BroadcastChannel connection to Tab 1.
     *
     * @param {number} quizId - Moodle quiz ID
     * @param {Object} config - Monitor config from PHP
     */
    function setupChannel(quizId, config) {
        try {
            channel = new BroadcastChannel('ethiclens-quiz-' + quizId);

            channel.onmessage = function(event) {
                var msg = event.data;

                if (!msg || !msg.type) {
                    return;
                }

                if (msg.type === 'proctoring_ready') {
                    var adoptedBlockId = false;
                    if (!config.blockId && msg.sessionId) {
                        config.blockId = String(msg.sessionId);
                        adoptedBlockId = true;
                    }
                    var sessionMismatch = !!(
                        msg.sessionId &&
                        config.blockId &&
                        String(msg.sessionId) !== String(config.blockId)
                    );
                    if (sessionMismatch) {
                        // A different block id means either a stale popup from a
                        // previous attempt, or a new supervised session for the
                        // SAME still-open attempt (block cap / duplicate device
                        // left it open). Only the latter resumes: adopting the
                        // new session id lets the student continue without a
                        // popup reload, which otherwise tore down the live
                        // attempt page and raised a spurious tab2_closed. A
                        // normally-ended session persists its marker, so it is
                        // ignored and stays navigable by Tab 1. See ADR-0022.
                        var resumingSameAttempt = sessionEnded && !hasSessionEndedMarker(config.quizId);
                        if (!resumingSameAttempt) {
                            // eslint-disable-next-line no-console
                            monLog('[EthicLens Monitor] Ignoring proctoring_ready for another session');
                            return;
                        }
                        // Adopt the current session identity so later
                        // tab2_alive / tab2_ready answer with the live block and
                        // Tab 1 focuses (never reloads) this popup.
                        config.blockId = String(msg.sessionId);
                        adoptedBlockId = true;
                    }
                    if (!allowUnlockAfterReloadPending(msg.timestamp)) {
                        return;
                    }
                    // A new session started (repeated attempt): leave the
                    // terminal end state before unlocking.
                    var wasEnded = sessionEnded;
                    sessionEnded = false;
                    setSessionEndedMarker(config.quizId, false);
                    // A new supervised session may follow a terminal end; the
                    // gate was stopped there. Restart it for the live session.
                    initFullscreenGate(config);
                    if (overlayState !== 'ready' && overlayState !== 'initializing') {
                        // A live session must have the SDK overlay on screen.
                        // This covers two ended surfaces that both left the
                        // overlay absent: the terminal shell after an
                        // involuntary stop (`ended`), and a normally-ended
                        // session whose Tab 2 reloaded (`idle`, because `init()`
                        // skips the overlay while the ended marker is set, so
                        // the one-shot `overlayState === 'ended'` branch never
                        // fired). Reset the retry budget, drop the SDK's
                        // persisted end marker (its fresh bridge would otherwise
                        // restore the terminal panel), and rebuild.
                        overlayState = 'idle';
                        overlayAttempts = MonitorOverlayRetry.resetAttempts();
                        setOverlayBodyState(null);
                        clearSdkSessionEndMarker(config.quizId);
                        initOverlay(config);
                    }
                    if (wasEnded) {
                        // The adapter heartbeat stopped at the terminal end;
                        // resume it so Tab 1 does not infer a close.
                        startTab2PresenceHeartbeat();
                    }
                    // eslint-disable-next-line no-console
                    monLog('[EthicLens Monitor] Tab 1 is ready, room:', msg.roomName);
                    maybeUnlock(config);
                    if (adoptedBlockId) {
                        if (overlayEpisode) {
                            overlayEpisode.setBlockId(config.blockId || '');
                        }
                        // Re-announce messages discarded while the block id
                        // was unknown, so a legitimate initial tab2_ready is
                        // not lost.
                        resyncBlockScopedMessages();
                    }
                } else if (msg.type === 'connection_state' || msg.type === 'streams_ready') {
                    if (!allowUnlockAfterReloadPending(msg.timestamp)) {
                        return;
                    }
                    maybeUnlock(config);
                } else if (msg.type === 'signal_lost') {
                    // Safety net so signal-loss blocking also works without the
                    // SDK overlay (ADR-0022). The SDK bridge blocks its own
                    // overlay when present.
                    if (sessionEnded || reloadPending) {
                        return;
                    }
                    if (Object.keys(msg.lostSignals || {}).length > 0) {
                        applyLockedState(config);
                    }
                } else if (msg.type === 'signal_restored') {
                    if (sessionEnded || reloadPending) {
                        return;
                    }
                    if (
                        Object.keys(msg.lostSignals || {}).length === 0 &&
                        overlayState === 'ready' &&
                        tab1Healthy
                    ) {
                        applyUnlockedState(config);
                    }
                } else if (msg.type === 'session_ended') {
                    handleSessionEnded(config, msg.reason);
                } else if (msg.type === 'overlay_ready') {
                    // SDK reports the overlay is rendered: hide the fallback
                    // shell immediately, independently of the init promise /
                    // retry loop (ADR-0022).
                    // eslint-disable-next-line no-console
                    monLog('[EthicLens Monitor] overlay_ready received');
                    markOverlayReady('overlayReadySignal');
                } else if (msg.type === 'tab1_reloading') {
                    if (sessionEnded) {
                        return;
                    }
                    reloadPending = true;
                    reloadSignalAt = typeof msg.timestamp === 'number' ? msg.timestamp : Date.now();
                    lockTab2(config);
                } else if (msg.type === 'tab2_probe') {
                    if (msg.probeId) {
                        sendMessage('tab2_alive', {
                            probeId: msg.probeId,
                            lastMessageTs: getLastMessageTsForQuiz(quizId),
                            sessionId: config.blockId || ''
                        });
                    }
                } else if (msg.type === 'chat_history' && Array.isArray(msg.messages)) {
                    msg.messages.forEach(function(item) {
                        var ts = Number(item && item.timestamp ? item.timestamp : 0);
                        if (ts > tab2LastMessageTs) {
                            tab2LastMessageTs = ts;
                        }
                    });
                } else if (msg.type === 'tab2_ui_state_request') {
                    // Monitor-as-mirror contract: the overlay requests a
                    // round-trip after BroadcastChannel connects so it can
                    // reassert persisted UI state post-reload. This monitor
                    // only echoes back the snapshot it received, attaching
                    // the authoritative userId from Moodle config. It does
                    // NOT keep or enrich Tab 2 UI state. See the SDK side in
                    // frontend/sdk/ui/student-overlay-bridge.ts.
                    sendMessage('tab2_ui_state', {
                        userId: config.userId || 0,
                        minimized: !!msg.minimized,
                        expandedHeight: typeof msg.expandedHeight === 'number' ? msg.expandedHeight : null,
                        chatScrollTop: typeof msg.chatScrollTop === 'number' ? msg.chatScrollTop : null,
                        unreadCount: typeof msg.unreadCount === 'number' ? msg.unreadCount : 0
                    });
                }
                // Note: chat_receive, connection_state, and streams_ready are handled
                // by the StudentOverlayBridge (within the SDK). Both listeners coexist
                // on the same BroadcastChannel — each ignores the other's message types.
            };

            // Tell Tab 1 the document is loaded before the overlay exists. The
            // SDK's liveness reducer decides whether this closes a pending
            // tab2_closed episode; the plugin does not emit the recovery.
            sendTab2Loaded();

            // Tell Tab 1 we're alive, and whether this is the real attempt page
            // (attempt/summary) rather than the start-attempt confirmation page.
            // Tab 1 uses this to tell "attempt active" from "preflight ready".
            // `sessionId` (block id) lets Tab 1 reject a stale popup; `pageId`
            // lets it reject a late unload from an older page.
            sendTab2Ready();

            // eslint-disable-next-line no-console
            monLog('[EthicLens Monitor] BroadcastChannel connected for quiz', quizId);
        } catch (e) {
            // eslint-disable-next-line no-console
            monWarn('[EthicLens Monitor] BroadcastChannel not supported:', e);
        }
    }

    // =========================================================================
    // Student overlay initialization.
    // =========================================================================

    /**
     * Toggle the body classes that drive the server-side blocking shell.
     *
     * The shell (rendered by rule.php) is visible while Tab 2 is hard-locked and
     * the SDK overlay is not ready. `ready` hides it in favour of the SDK
     * overlay; `failed` keeps it visible with the terminal copy. See ADR-0022.
     *
     * @param {string|null} state One of 'ready', 'retrying', 'failed', 'ended', or null.
     */
    function setOverlayBodyState(state) {
        if (!document.body) {
            return;
        }
        document.body.classList.remove(
            'ethiclens-overlay-ready',
            'ethiclens-overlay-retrying',
            'ethiclens-overlay-ended'
        );
        if (state === 'ready') {
            document.body.classList.add('ethiclens-overlay-ready');
        } else if (state === 'ended') {
            document.body.classList.add('ethiclens-overlay-ended');
        } else if (state === 'retrying' || state === 'failed') {
            document.body.classList.add('ethiclens-overlay-retrying');
        }
        // Other states keep the initial connecting panel; the SDK owns the
        // connection UI once its overlay is up.
        // Clear any inline visibility override on the shell so the state CSS
        // governs it (a leftover inline `display:flex` would beat the CSS that
        // hides the shell once the overlay is ready).
        var shellEl = document.getElementById('ethiclens-tab2-shell');
        if (shellEl) {
            shellEl.style.cssText = '';
        }
        // eslint-disable-next-line no-console
        monLog('[EthicLens Monitor] shell state → ' + (state || 'connecting'));
        logShellDiagnostics();
    }

    /**
     * Emit a deduped diagnostic line with the shell state and body classes.
     *
     * Only runs while the shell guard is armed (blocked / not ready) and debug
     * is enabled, so an incident captures the exact shell/overlay state without
     * keeping a timer alive for the whole page.
     */
    function logShellDiagnostics() {
        if (!isMonitorDebugEnabled() || !document.body) {
            return;
        }
        var el = document.getElementById('ethiclens-tab2-shell');
        var display = el ? window.getComputedStyle(el).display : 'absent';
        var body = document.body.classList;
        var signature = [
            'state=' + overlayState,
            'display=' + display,
            'locked=' + body.contains('ethiclens-tab2-locked'),
            'visible=' + body.contains('ethiclens-shell-visible'),
            'present=' + body.contains('ethiclens-shell-present'),
            'ready=' + body.contains('ethiclens-overlay-ready'),
            'retrying=' + body.contains('ethiclens-overlay-retrying'),
            'ended=' + body.contains('ethiclens-overlay-ended'),
            'sdk=' + (typeof window.EthicLens !== 'undefined')
        ].join(' ');
        if (signature === lastShellDiagSignature) {
            return;
        }
        lastShellDiagSignature = signature;
        // eslint-disable-next-line no-console
        monLog('[EthicLens Monitor][diag] ' + signature);
    }

    /**
     * Whether the shell diagnostic interval is currently running.
     * @type {number|null}
     */
    var shellDiagTimer = null;

    /**
     * Start the 1s shell diagnostic interval (only when debug is enabled and the
     * shell guard is armed, i.e. Tab 2 is blocked / overlay not ready).
     */
    function startShellDiagnostics() {
        if (!isMonitorDebugEnabled() || shellDiagTimer !== null) {
            return;
        }
        logShellDiagnostics();
        shellDiagTimer = setInterval(logShellDiagnostics, 1000);
    }

    /**
     * Stop the shell diagnostic interval (overlay ready and Tab 2 unlocked).
     */
    function stopShellDiagnostics() {
        if (shellDiagTimer !== null) {
            clearInterval(shellDiagTimer);
            shellDiagTimer = null;
        }
    }

    /**
     * Reveal the server-side shell after the grace period.
     *
     * The shell (backdrop + card) stays hidden while the SDK has a chance to
     * become ready, so the normal case never covers the quiz. If the overlay is
     * ready first, the timer is cancelled and the shell never shows. The CSS
     * `pointer-events` lock stays active the whole time.
     */
    function scheduleShellReveal() {
        if (shellRevealTimer !== null) {
            return;
        }
        shellRevealTimer = setTimeout(function() {
            shellRevealTimer = null;
            if (sessionEnded || overlayState === 'ready') {
                // eslint-disable-next-line no-console
                monLog('[EthicLens Monitor] shell reveal skipped (state=' + overlayState + ')');
                return;
            }
            revealShell();
            // eslint-disable-next-line no-console
            monLog('[EthicLens Monitor] shell revealed after ' + SHELL_GRACE_MS + 'ms grace');
            logShellDiagnostics();
        }, SHELL_GRACE_MS);
    }

    /**
     * Cancel a pending shell reveal (overlay became ready first).
     */
    function cancelShellReveal() {
        if (shellRevealTimer !== null) {
            clearTimeout(shellRevealTimer);
            shellRevealTimer = null;
        }
    }

    /**
     * Make the server-side shell visible immediately (idempotent).
     *
     * Used by the grace-period timer and by a terminal session end
     * (`limit_reached` / `duplicate_identity`) that can arrive before the grace
     * period elapses. In the latter case the timer would be skipped
     * (`sessionEnded`) and the quiz would stay locked with no visible panel, so
     * the shell must be revealed directly (ADR-0022).
     */
    function revealShell() {
        if (!document.body) {
            return;
        }
        shellRevealed = true;
        document.body.classList.add('ethiclens-shell-visible');
        document.body.classList.add('ethiclens-shell-present');
    }

    /**
     * Send one adapter-owned Tab-2 presence beat.
     *
     * `hidden` lets Tab 1 distinguish a throttled background tab from a real
     * close: WebKit/Safari slows or suspends timers in hidden/minimized tabs,
     * so a missing heartbeat there is not proof that the tab disappeared.
     *
     * @param {boolean} [restored] - True for the first beat after a bfcache restore.
     */
    function sendTab2Presence(restored) {
        sendMessage('tab2_presence', {
            sessionId: (monitorConfig && monitorConfig.blockId) || '',
            hidden: !!document.hidden,
            restored: restored === true
        });
    }

    /**
     * Start the adapter-owned Tab-2 presence heartbeat.
     *
     * Tab 1 infers "Tab-2 closed" from missing presence. Relying only on the
     * SDK heartbeat means a dead SDK makes Tab 1 believe Tab 2 is gone; the
     * adapter owns the transport, so it keeps beating regardless of the
     * overlay state (ADR-0022).
     */
    function startTab2PresenceHeartbeat() {
        stopTab2PresenceHeartbeat();
        sendTab2Presence();
        tab2PresenceTimer = setInterval(sendTab2Presence, TAB2_PRESENCE_HEARTBEAT_MS);
        // Report visibility changes immediately: this event is not throttled
        // like the heartbeat interval, so Tab 1 learns about a minimize before
        // its presence watchdog fires.
        document.addEventListener('visibilitychange', sendTab2Presence);
    }

    /**
     * Stop the adapter-owned Tab-2 presence heartbeat.
     */
    function stopTab2PresenceHeartbeat() {
        if (tab2PresenceTimer !== null) {
            clearInterval(tab2PresenceTimer);
            tab2PresenceTimer = null;
        }
        document.removeEventListener('visibilitychange', sendTab2Presence);
    }

    /**
     * Arm the shell anti-tamper guard.
     *
     * Mirrors the SDK blocking-overlay guard: a MutationObserver over the body
     * plus a 500ms interval rebuild the server-side shell if the student deletes
     * or hides it from devtools. Only the visual panel is restored (ADR-0022);
     * a tamper event emits a one-shot alert. The guard only runs while the shell
     * is expected to be visible (hard-locked and overlay not ready).
     */
    function armShellGuard() {
        if (!shellTemplate) {
            var existing = document.getElementById('ethiclens-tab2-shell');
            if (existing) {
                shellTemplate = existing.outerHTML;
            }
        }
        shellGuardArmed = true;
        if (!shellGuardObserver && document.body) {
            shellGuardObserver = new MutationObserver(function(mutations) {
                // Only react to mutations that involve the shell itself. The
                // plugin's own SDK retry (script injection) and unrelated body
                // churn must not trigger a tamper check (ADR-0022).
                if (!isShellMutation(mutations)) {
                    return;
                }
                scheduleShellGuardCheck();
            });
            shellGuardObserver.observe(document.body, {
                childList: true,
                subtree: true,
                attributes: true,
                attributeFilter: ['style', 'class']
            });
        }
        if (!shellGuardTimer) {
            shellGuardTimer = setInterval(enforceShellNow, 500);
        }
        startShellDiagnostics();
    }

    /**
     * Whether a mutation batch involves the server-side shell.
     *
     * @param {MutationRecord[]} mutations - Observed mutations
     * @returns {boolean} True when the shell (or its host body class) changed.
     */
    function isShellMutation(mutations) {
        for (var i = 0; i < mutations.length; i++) {
            var m = mutations[i];
            if (m.type === 'attributes') {
                // Only care about the body class/style (lock + state classes).
                if (m.target === document.body) {
                    return true;
                }
                continue;
            }
            var nodes = [];
            if (m.addedNodes) {
                for (var a = 0; a < m.addedNodes.length; a++) {
                    nodes.push(m.addedNodes[a]);
                }
            }
            if (m.removedNodes) {
                for (var r = 0; r < m.removedNodes.length; r++) {
                    nodes.push(m.removedNodes[r]);
                }
            }
            for (var n = 0; n < nodes.length; n++) {
                var node = nodes[n];
                if (node && node.nodeType === 1) {
                    if (node.id === 'ethiclens-tab2-shell' ||
                        (typeof node.querySelector === 'function' &&
                            node.querySelector('#ethiclens-tab2-shell'))) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Disarm the shell anti-tamper guard.
     */
    function disarmShellGuard() {
        shellGuardArmed = false;
        if (shellGuardObserver) {
            shellGuardObserver.disconnect();
            shellGuardObserver = null;
        }
        if (shellGuardTimer) {
            clearInterval(shellGuardTimer);
            shellGuardTimer = null;
        }
        shellGuardRafPending = false;
        shellMissingChecks = 0;
        stopShellDiagnostics();
    }

    /**
     * Coalesce shell-guard mutation bursts into one check per frame.
     */
    function scheduleShellGuardCheck() {
        if (shellGuardRafPending) {
            return;
        }
        shellGuardRafPending = true;
        window.requestAnimationFrame(function() {
            shellGuardRafPending = false;
            enforceShellNow();
        });
    }

    /**
     * Rebuild/hide-fix the shell if it was tampered with.
     */
    function enforceShellNow() {
        if (!shellGuardArmed || !document.body || shellMutating) {
            return;
        }
        // Overlay ready: the shell is intentionally hidden; do not fight the SDK.
        if (document.body.classList.contains('ethiclens-overlay-ready')) {
            return;
        }

        // Safety net: if the SDK overlay node is present, the SDK is up and the
        // fallback shell must go, regardless of how/when monitor learned it.
        if (document.getElementById('pa-student-overlay')) {
            // eslint-disable-next-line no-console
            monLog('[EthicLens Monitor] overlay node detected — marking ready (presence)');
            markOverlayReady('presence');
            return;
        }

        var el = document.getElementById('ethiclens-tab2-shell');
        if (!el) {
            // Absence is only tampering once the shell has been seen in the DOM
            // and stays missing for two consecutive checks (a single miss can be
            // a startup/re-insert order race, not tampering).
            if (shellSeenInDom && shellTemplate) {
                shellMissingChecks++;
                if (shellMissingChecks >= 2) {
                    shellMissingChecks = 0;
                    restoreShell('element_removed');
                }
            }
            return;
        }
        shellMissingChecks = 0;
        shellSeenInDom = true;

        // armShellGuard() can run before the shell js_init_code inserts it.
        // Capture the first server-rendered node so a later tamper can still
        // rebuild the shell from its template.
        if (!shellTemplate) {
            shellTemplate = el.outerHTML;
        }

        // Visibility depends on the lock class; restore it if it was removed.
        // In a terminal ended state the shell must stay visible with the
        // session-ended copy, so keep re-asserting both the lock and the ended
        // state class (a non-ended, non-ready overlay keeps the connecting panel).
        if (!document.body.classList.contains('ethiclens-tab2-locked')) {
            document.body.classList.add('ethiclens-tab2-locked');
        }
        if (overlayState === 'ended') {
            if (!document.body.classList.contains('ethiclens-overlay-ended')) {
                document.body.classList.add('ethiclens-overlay-ended');
            }
        }
        // The shell is only *meant* to be visible once it has been revealed
        // (grace elapsed) and the overlay is not ready; otherwise a hidden shell
        // is intentional (grace period or overlay ready) and must not be
        // "restored". A prior bug set `display:flex` inline during the grace
        // period, which then beat the CSS that hides the shell once ready.
        var shouldBeVisible = shellRevealed &&
            !document.body.classList.contains('ethiclens-overlay-ready');

        if (shouldBeVisible) {
            if (!document.body.classList.contains('ethiclens-shell-visible')) {
                document.body.classList.add('ethiclens-shell-visible');
            }
            if (!document.body.classList.contains('ethiclens-shell-present')) {
                document.body.classList.add('ethiclens-shell-present');
            }
            var styles = window.getComputedStyle(el);
            if (
                styles.display === 'none' ||
                styles.visibility === 'hidden' ||
                styles.opacity === '0' ||
                el.style.display === 'none'
            ) {
                // Clear any inline override so the state CSS governs again.
                // Never set display:flex inline: it would beat the CSS that
                // intentionally hides the shell once the overlay is ready.
                el.style.cssText = '';
            }
        }
    }

    /**
     * Re-insert the shell verbatim from the stored template.
     *
     * @param {string} trigger - Tamper trigger recorded in the alert.
     */
    function restoreShell(trigger) {
        if (!shellTemplate || !document.body) {
            return;
        }
        shellMutating = true;
        try {
            var existing = document.getElementById('ethiclens-tab2-shell');
            if (existing && existing.parentNode) {
                existing.parentNode.removeChild(existing);
            }
            document.body.insertAdjacentHTML('afterbegin', shellTemplate);
            document.body.classList.add('ethiclens-tab2-locked');
            document.body.classList.add('ethiclens-shell-present');
        } finally {
            shellMutating = false;
        }
        shellSeenInDom = true;
        // eslint-disable-next-line no-console
        monWarn('[EthicLens Monitor] Shell tampering detected (' + trigger + ') — rebuilt');
    }

    // =========================================================================
    // Opt-in fullscreen gate (ADR-0030)
    // =========================================================================

    /**
     * Read a sessionStorage value defensively.
     *
     * @param {string} key - Storage key
     * @returns {string} Stored value or empty string
     */
    function fullscreenGateStorageGet(key) {
        try {
            return window.sessionStorage.getItem(key) || '';
        } catch (e) {
            return '';
        }
    }

    /**
     * Write a sessionStorage value defensively.
     *
     * @param {string} key - Storage key
     * @param {string} value - Value to store
     */
    function fullscreenGateStorageSet(key, value) {
        try {
            window.sessionStorage.setItem(key, value);
        } catch (e) {
            // Private mode / storage disabled: the gate still works for this page.
        }
    }

    /**
     * Whether the current platform is macOS/iOS.
     *
     * @returns {boolean} True for Apple platforms
     */
    function isMacOs() {
        return /Mac|iPhone|iPad|iPod/.test(navigator.userAgent || '');
    }

    /**
     * Persist the first-paint fullscreen hint for the next request.
     *
     * Native fullscreen survives navigation, but the server cannot read
     * sessionStorage. A short-lived cookie lets rule.php skip the dark
     * first-paint backdrop before the body is parsed. It is only a visual
     * bootstrap hint; the SDK still owns detection and the gate stays
     * fail-closed.
     *
     * @param {string} kind native|skip|empty to clear
     */
    function setFullscreenBootstrapCookie(kind) {
        if (!fullscreenGateConfig) {
            return;
        }
        var base = String(fullscreenGateConfig.quizId || 0)
            + '-' + String(fullscreenGateConfig.blockId || '');
        var value = kind ? kind + '-' + base : '';
        var secure = window.location && window.location.protocol === 'https:'
            ? '; Secure'
            : '';
        var cookie = 'ethiclens_fullscreen_bootstrap=' + value
            + '; path=/; SameSite=Lax' + secure;
        if (!kind) {
            cookie += '; Max-Age=0';
        }
        try {
            document.cookie = cookie;
        } catch (e) {
            // Storage/cookie restrictions: the footer fallback still applies.
        }
    }

    /**
     * Whether the current platform is Linux.
     *
     * @returns {boolean} True for Linux/X11
     */
    function isLinux() {
        return /Linux|X11/.test(navigator.userAgent || '');
    }

    /**
     * List the gate's visible focusable controls for the focus trap.
     *
     * @returns {HTMLElement[]} Visible focusable controls
     */
    function fullscreenGateFocusables() {
        var candidates = [
            fullscreenGateProblem,
            fullscreenGateSkipButton
        ];
        return candidates.filter(function(element) {
            return !!element
                && !element.disabled
                && !element.hidden
                && element.offsetParent !== null;
        });
    }

    /**
     * Trap Tab inside the gate. Escape is intentionally left to the browser so
     * the student can still exit fullscreen if the gate itself is not rendered.
     *
     * @param {KeyboardEvent} event - Keydown event
     */
    function onFullscreenGateKeydown(event) {
        if (event.key !== 'Tab') {
            return;
        }
        var focusables = fullscreenGateFocusables();
        if (!focusables.length) {
            return;
        }
        var current = focusables.indexOf(document.activeElement);
        var next = event.shiftKey
            ? (current <= 0 ? focusables.length - 1 : current - 1)
            : (current === -1 || current === focusables.length - 1 ? 0 : current + 1);
        event.preventDefault();
        focusables[next].focus();
    }

    /**
     * Show the gate overlay and move focus to the neutral title.
     */
    function showFullscreenGate() {
        if (
            sessionEnded
            || fullscreenGateSkip
            || !document.body
            || !fullscreenGateEl
        ) {
            return;
        }
        var wasActive = document.body.classList.contains('ethiclens-fullscreen-required');
        document.body.classList.add('ethiclens-fullscreen-required');
        fullscreenGateEl.setAttribute('aria-hidden', 'false');
        if (!wasActive) {
            fullscreenGateActive = true;
            fullscreenGatePreviousFocus = document.activeElement;
            window.setTimeout(function() {
                if (
                    fullscreenGateTitle
                    && document.body.classList.contains('ethiclens-fullscreen-required')
                ) {
                    fullscreenGateTitle.focus();
                }
            }, 0);
        }
    }

    /**
     * Hide the gate overlay and restore focus when possible.
     */
    function hideFullscreenGate() {
        if (document.body) {
            document.body.classList.remove('ethiclens-fullscreen-required');
        }
        if (fullscreenGateEl) {
            fullscreenGateEl.setAttribute('aria-hidden', 'true');
        }
        if (
            fullscreenGateActive
            && fullscreenGatePreviousFocus
            && document.body
            && document.body.contains(fullscreenGatePreviousFocus)
        ) {
            try {
                fullscreenGatePreviousFocus.focus();
            } catch (e) {
                // Best effort.
            }
        }
        fullscreenGateActive = false;
        fullscreenGatePreviousFocus = null;
    }

    /**
     * Reveal the "continue without fullscreen" fallback.
     *
     * @param {string} reason - manual (kept for the canonical alert shape)
     */
    function revealFullscreenGateSkip(reason) {
        if (fullscreenGateSkip || !fullscreenGateSkipWrap) {
            return;
        }
        fullscreenGateSkipReason = reason || 'manual';
        fullscreenGateSkipWrap.hidden = false;
        if (fullscreenGateEl) {
            fullscreenGateEl.setAttribute(
                'aria-describedby',
                'ethiclens-fullscreen-gate-message ethiclens-fullscreen-gate-skip-warning'
            );
        }
        if (fullscreenGateSkipButton) {
            fullscreenGateSkipButton.focus();
        }
    }

    /**
     * Reveal the skip fallback when the student explicitly asks for help.
     */
    function onFullscreenGateProblem() {
        revealFullscreenGateSkip('manual');
    }

    /**
     * Emit the canonical skip alert (best effort via Tab 1).
     *
     * @param {Object} config - Monitor config
     * @param {string} reason - manual|request_failed|api_unavailable
     */
    function emitFullscreenSkippedAlert(config, reason) {
        if (fullscreenGateAlertSent || !config) {
            return false;
        }
        var eventId;
        try {
            eventId = uuid.safeRandomUUID();
        } catch (error) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens Monitor] Could not generate fullscreen skip alert id:', error);
            return false;
        }
        var sent = sendMessage('student_alert', {
            eventId: eventId,
            alarmType: 'fullscreen_skipped',
            severity: 'medium',
            description: 'Student continued without fullscreen',
            occurredAtMs: Date.now(),
            studentIdentity: 'student-' + String(config.userId || 0),
            alarmParams: {
                reason: reason || 'manual',
                platform: isMacOs() ? 'macos' : (isLinux() ? 'linux' : 'windows')
            }
        });
        if (!sent) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens Monitor] fullscreen_skipped could not be sent; keeping the gate visible');
            return false;
        }
        fullscreenGateAlertSent = true;
        return true;
    }

    /**
     * Persist the skip for the session and unlock the quiz.
     */
    function onFullscreenGateSkip() {
        if (fullscreenGateSkip) {
            return;
        }
        if (!emitFullscreenSkippedAlert(fullscreenGateConfig, fullscreenGateSkipReason)) {
            return;
        }
        fullscreenGateSkip = true;
        setFullscreenBootstrapCookie('skip');
        fullscreenGateStorageSet(fullscreenGateSkipStorageKey, '1');
        // Durable marker: the SDK uses this to emit fullscreen_entered when the
        // student re-enters fullscreen after a skip, even without a prior exit.
        fullscreenGateStorageSet(fullscreenGateSkipSeenStorageKey, '1');
        // Keep the SDK subscription and gate markup alive. A stable fullscreen
        // entry re-arms enforcement and clears the skip for the session.
        hideFullscreenGate();
    }

    /**
     * Re-arm monitoring after a skipped student enters fullscreen again.
     *
     * The proctor may ask the student to re-enter fullscreen after the skip
     * alert. Once that happens, the original policy applies again: a later
     * exit re-shows the gate (the SDK bridge emits fullscreen_exited). The skip
     * flag is cleared so navigation on later quiz pages does not bypass the
     * gate.
     *
     * @param {boolean} native - Whether the stable entry used native fullscreen
     */
    function rearmFullscreenGate(native) {
        fullscreenGateSkip = false;
        fullscreenGateStorageSet(fullscreenGateSkipStorageKey, '0');
        fullscreenGateAlertSent = false;
        fullscreenGateSkipReason = 'manual';
        if (fullscreenGateSkipWrap) {
            fullscreenGateSkipWrap.hidden = true;
        }
        if (fullscreenGateEl) {
            fullscreenGateEl.setAttribute(
                'aria-describedby',
                'ethiclens-fullscreen-gate-message'
            );
        }
        setFullscreenBootstrapCookie(native ? 'native' : '');
        if (native) {
            fullscreenGateStorageSet(fullscreenGateNativeStorageKey, '1');
        }
        hideFullscreenGate();
        // eslint-disable-next-line no-console
        monLog('[EthicLens Monitor] Fullscreen gate re-armed after skip');
    }

    /**
     * Whether the native-fullscreen marker allows a bootstrap without a gate
     * flash. The marker is only consumed while the overlay is ready.
     *
     * @returns {boolean} True when the marker is present
     */
    function hasNativeBootstrapMarker() {
        return fullscreenGateStorageGet(fullscreenGateNativeStorageKey) === '1';
    }

    /**
     * Apply the safe default gate state when the overlay becomes ready.
     *
     * Visible is the default; skip and a native bootstrap marker are the only
     * reasons to start hidden. Stable SDK state is applied immediately after.
     */
    function applyDefaultFullscreenGate() {
        if (!fullscreenGateStarted || sessionEnded || overlayState !== 'ready') {
            return;
        }
        if (fullscreenGateSkip || hasNativeBootstrapMarker()) {
            hideFullscreenGate();
            return;
        }
        // The student may already be in fullscreen before the overlay is ready
        // (for example they pressed F11 while "Opening your exam" was visible).
        // In that case keep the gate hidden instead of flashing the shortcut
        // instructions until the first stable sample arrives. The SDK owns the
        // detection; this only reads its projected state.
        var api = window.EthicLens;
        var state = api && typeof api.getFullscreenState === 'function'
            ? api.getFullscreenState()
            : null;
        if (state && state.available === true && state.fullscreen === true) {
            hideFullscreenGate();
            return;
        }
        showFullscreenGate();
    }

    /**
     * Apply the SDK projected fullscreen state to the visual gate.
     *
     * The monitor never detects fullscreen itself. Stable:false keeps the
     * current visual state; the ready default is visible unless skip/native.
     *
     * @param {Object|null} state - Projected fullscreen state
     */
    function onFullscreenState(state) {
        if (!fullscreenGateStarted || sessionEnded || overlayState !== 'ready') {
            return;
        }
        enforceFullscreenGate();
        if (!state || state.available !== true) {
            // A ready overlay with an unavailable bridge is the fail-closed
            // case. If the overlay is not ready this function returns above.
            showFullscreenGate();
            return;
        }
        if (state.stable !== true) {
            return;
        }
        if (state.fullscreen === true) {
            setFullscreenBootstrapCookie(state.native === true ? 'native' : '');
            if (fullscreenGateSkip) {
                rearmFullscreenGate(state.native === true);
            }
            if (state.native === true) {
                fullscreenGateStorageSet(fullscreenGateNativeStorageKey, '1');
            }
            hideFullscreenGate();
            return;
        }
        setFullscreenBootstrapCookie('');
        fullscreenGateStorageSet(fullscreenGateNativeStorageKey, '0');
        if (!fullscreenGateSkip) {
            showFullscreenGate();
        }
    }

    /**
     * Stop the current state subscription, if any.
     */
    function stopFullscreenStateSubscription() {
        if (fullscreenGateUnsubscribe) {
            try {
                fullscreenGateUnsubscribe();
            } catch (e) {
                // A replaced SDK store may already be gone.
            }
            fullscreenGateUnsubscribe = null;
        }
    }

    /**
     * Refresh the state subscription without repainting the gate.
     *
     * Called from every path that marks the overlay ready and when the gate is
     * restarted on an already-ready overlay. Reinjection replaces
     * window.EthicLens and its store, so the old subscription is cancelled and
     * the new one is followed by an immediate state read.
     *
     * @param {Object} config - Monitor config from PHP
     */
    function refreshFullscreenStateSubscription(config) {
        if (sessionEnded || !fullscreenGateStarted || !config || !config.requireFullScreen) {
            return;
        }
        stopFullscreenStateSubscription();
        var api = window.EthicLens;
        var available = !!(
            api
            && api.capabilities
            && api.capabilities.fullscreenState === true
            && typeof api.getFullscreenState === 'function'
            && typeof api.subscribeFullscreenState === 'function'
        );
        if (!available) {
            monWarn('[EthicLens Monitor] fullscreenState capability is unavailable');
            if (overlayState === 'ready') {
                showFullscreenGate();
            }
            return;
        }
        fullscreenGateUnsubscribe = api.subscribeFullscreenState(onFullscreenState);
        onFullscreenState(api.getFullscreenState());
    }

    /**
     * Apply the ready default and subscribe for a transition to ready.
     *
     * @param {Object} config - Monitor config from PHP
     */
    function syncFullscreenGateForReady(config) {
        if (sessionEnded || !fullscreenGateStarted || !config || !config.requireFullScreen) {
            return;
        }
        applyDefaultFullscreenGate();
        refreshFullscreenStateSubscription(config);
    }

    /**
     * Stop the gate, remove listeners and hide the overlay.
     */
    function stopFullscreenGate() {
        stopFullscreenStateSubscription();
        setFullscreenBootstrapCookie('');
        if (fullscreenGateInitTimer !== null) {
            window.clearInterval(fullscreenGateInitTimer);
            fullscreenGateInitTimer = null;
        }
        if (fullscreenGateGuardTimer !== null) {
            window.clearInterval(fullscreenGateGuardTimer);
            fullscreenGateGuardTimer = null;
        }
        if (fullscreenGateProblem) {
            fullscreenGateProblem.removeEventListener('click', onFullscreenGateProblem);
        }
        if (fullscreenGateSkipButton) {
            fullscreenGateSkipButton.removeEventListener('click', onFullscreenGateSkip);
        }
        if (fullscreenGateKeydownHandler && fullscreenGateEl) {
            fullscreenGateEl.removeEventListener('keydown', fullscreenGateKeydownHandler);
            fullscreenGateKeydownHandler = null;
        }
        hideFullscreenGate();
        if (document.body) {
            document.body.classList.remove('ethiclens-fullscreen-gate-armed');
        }
        fullscreenGateStarted = false;
    }

    /**
     * Bind the gate's element references, OS hints and local handlers.
     *
     * Shared by initial initialization and the anti-tamper restore path. The
     * window/document listeners are deliberately not included here so a
     * rebuild never registers them twice.
     *
     * @param {HTMLElement} gate - The gate root element
     */
    function bindFullscreenGateElements(gate) {
        fullscreenGateEl = gate;
        fullscreenGateTitle = document.getElementById('ethiclens-fullscreen-gate-title');
        fullscreenGateProblem = document.getElementById('ethiclens-fullscreen-gate-problem');
        fullscreenGateSkipButton = document.getElementById('ethiclens-fullscreen-gate-skip');
        fullscreenGateSkipWrap = document.getElementById('ethiclens-fullscreen-gate-skip-wrap');
        if (fullscreenGateSkipWrap) {
            fullscreenGateSkipWrap.hidden = true;
        }

        // OS-specific shortcut hint. Both are server-rendered; JS hides one.
        var mac = isMacOs();
        var windowsHint = document.getElementById('ethiclens-fullscreen-gate-hint-windows');
        var macHint = document.getElementById('ethiclens-fullscreen-gate-hint-macos');
        if (windowsHint) {
            windowsHint.hidden = mac;
        }
        if (macHint) {
            macHint.hidden = !mac;
        }

        if (fullscreenGateProblem) {
            fullscreenGateProblem.addEventListener('click', onFullscreenGateProblem);
        }
        if (fullscreenGateSkipButton) {
            fullscreenGateSkipButton.addEventListener('click', onFullscreenGateSkip);
        }

        fullscreenGateKeydownHandler = onFullscreenGateKeydown;
        gate.addEventListener('keydown', fullscreenGateKeydownHandler);
    }

    /**
     * Rebuild the gate after it has been removed, replaced or stripped of its
     * controls. The template is the server-rendered markup captured at init;
     * reinserting it alone is not enough, so handlers are rebound.
     */
    function restoreFullscreenGate() {
        if (
            !fullscreenGateStarted
            || sessionEnded
            || !fullscreenGateTemplate
            || !document.body
        ) {
            return;
        }

        var existing = document.getElementById('ethiclens-fullscreen-gate');
        if (existing && existing.parentNode) {
            existing.parentNode.removeChild(existing);
        }
        document.body.insertAdjacentHTML('afterbegin', fullscreenGateTemplate);
        var gate = document.getElementById('ethiclens-fullscreen-gate');
        if (!gate) {
            return;
        }

        bindFullscreenGateElements(gate);
        fullscreenGateActive = false;
        fullscreenGatePreviousFocus = null;
        if (document.body.classList.contains('ethiclens-fullscreen-required')) {
            showFullscreenGate();
        } else {
            hideFullscreenGate();
        }
        // eslint-disable-next-line no-console
        monWarn('[EthicLens Monitor] Fullscreen gate restored after tampering');
    }

    /**
     * Keep the gate present and visible while the page is locked for fullscreen.
     */
    function enforceFullscreenGate() {
        if (!fullscreenGateStarted || sessionEnded) {
            return;
        }

        var gate = document.getElementById('ethiclens-fullscreen-gate');
        var problem = document.getElementById('ethiclens-fullscreen-gate-problem');
        var skip = document.getElementById('ethiclens-fullscreen-gate-skip');
        if (!gate || !problem || !skip || gate !== fullscreenGateEl) {
            restoreFullscreenGate();
            return;
        }

        if (document.body && document.body.classList.contains('ethiclens-fullscreen-required')) {
            var styles = window.getComputedStyle(gate);
            if (
                styles.display === 'none' ||
                styles.visibility === 'hidden' ||
                styles.opacity === '0' ||
                gate.style.display === 'none'
            ) {
                gate.style.cssText = '';
            }
        }
    }

    /**
     * Initialize the opt-in fullscreen gate for Tab 2.
     *
     * Idempotent. The server renders the markup; this only binds behaviour and
     * starts the stable-state evaluator. If the student already skipped the
     * gate in this session, the gate stays hidden but the evaluator keeps
     * watching: a later stable fullscreen entry re-arms enforcement.
     *
     * @param {Object} config - Monitor config from PHP
     */
    function initFullscreenGate(config) {
        if (
            fullscreenGateStarted
            || sessionEnded
            || !config
            || !config.enableHardLock
            || !config.requireFullScreen
        ) {
            return;
        }
        var gate = document.getElementById('ethiclens-fullscreen-gate');
        if (!gate) {
            // Moodle can execute monitor.init() before the inline gate markup
            // injection. Retry briefly so the gate never stays visible with its
            // shortcut instructions when the student is already fullscreen.
            if (fullscreenGateInitTimer === null) {
                fullscreenGateInitTimer = window.setInterval(function() {
                    if (fullscreenGateStarted || sessionEnded) {
                        window.clearInterval(fullscreenGateInitTimer);
                        fullscreenGateInitTimer = null;
                        return;
                    }
                    if (document.getElementById('ethiclens-fullscreen-gate')) {
                        window.clearInterval(fullscreenGateInitTimer);
                        fullscreenGateInitTimer = null;
                        initFullscreenGate(config);
                    }
                }, 100);
            }
            return;
        }
        if (fullscreenGateInitTimer !== null) {
            window.clearInterval(fullscreenGateInitTimer);
            fullscreenGateInitTimer = null;
        }

        fullscreenGateStarted = true;
        fullscreenGateConfig = config;
        if (document.body) {
            document.body.classList.add('ethiclens-fullscreen-gate-armed');
        }
        fullscreenGateSkipStorageKey = 'ethiclens-fullscreen-skipped-'
            + String(config.quizId || 0) + '-' + String(config.blockId || '');
        fullscreenGateSkipSeenStorageKey = 'ethiclens-fullscreen-skip-seen-'
            + String(config.quizId || 0) + '-' + String(config.blockId || '');
        fullscreenGateNativeStorageKey = 'ethiclens-fullscreen-native-'
            + String(config.quizId || 0) + '-' + String(config.blockId || '');
        // A resumed/new session on the same page must be able to emit its own
        // skip alert and start from a clean stable-state timer.
        fullscreenGateAlertSent = false;
        fullscreenGateSkipReason = 'manual';
        fullscreenGateSkip = fullscreenGateStorageGet(fullscreenGateSkipStorageKey) === '1';

        fullscreenGateTemplate = gate.outerHTML;
        bindFullscreenGateElements(gate);

        // The gate is rendered visible by PHP when the setting is on. Move
        // focus to the neutral title so Enter cannot open the skip fallback by
        // accident; Tab then reaches "Not working?" deliberately.
        if (
            document.body
            && document.body.classList.contains('ethiclens-fullscreen-required')
            && fullscreenGateTitle
            && !fullscreenGateSkip
        ) {
            window.setTimeout(function() {
                if (
                    fullscreenGateTitle
                    && document.body.classList.contains('ethiclens-fullscreen-required')
                ) {
                    fullscreenGateTitle.focus();
                }
            }, 0);
        }

        // The overlay owns the screen until it is ready; the gate starts hidden
        // so an overlay failure never paints both surfaces. When the overlay is
        // already ready (session restart), apply the ready rule and subscribe
        // now. The interval only repairs tampered gate DOM; it never detects
        // fullscreen.
        hideFullscreenGate();
        if (fullscreenGateGuardTimer === null) {
            fullscreenGateGuardTimer = window.setInterval(
                enforceFullscreenGate,
                FULLSCREEN_GATE_GUARD_MS
            );
        }
        if (overlayState === 'ready') {
            syncFullscreenGateForReady(config);
        }

        // eslint-disable-next-line no-console
        monLog('[EthicLens Monitor] Fullscreen gate initialized');
    }

    /**
     * Initialize the student overlay by calling the SDK's initStudentOverlay().
     *
     * The SDK script is loaded asynchronously by rule.php, so we poll for
     * window.EthicLens to become available. If the bundle never appears (or the
     * overlay fails to initialize), the script is re-injected and retried. All
     * attempts exhausted leaves Tab 2 locked (fail-closed, ADR-0022).
     *
     * @param {Object} config - Monitor config from PHP
     */
    function initOverlay(config) {
        if (sessionEnded || overlayState === 'ready' || overlayState === 'initializing' || overlayState === 'ended') {
            return;
        }
        monitorConfig = config;
        startOverlayAttempt();
    }

    /**
     * Run one overlay load attempt: poll for the SDK, call initStudentOverlay.
     */
    function startOverlayAttempt() {
        var config = monitorConfig;
        if (
            !config ||
            sessionEnded ||
            overlayState === 'ready' ||
            overlayState === 'failed' ||
            overlayState === 'ended'
        ) {
            return;
        }
        overlayState = 'initializing';

        var attempts = 0;

        var poll = function() {
            attempts++;

            if (sessionEnded) {
                return;
            }

            if (window.EthicLens && typeof window.EthicLens.initStudentOverlay === 'function') {
                // eslint-disable-next-line no-console
                monLog('[EthicLens Monitor] SDK available, initializing student overlay');

                var sdkI18n = config.sdkI18n || {locale: '', strings: {}};
                if (isReloadNavigation()) {
                    sdkI18n = applyReloadDisconnectedCopyOverride(sdkI18n, config);
                }

                window.EthicLens.initStudentOverlay({
                    quizId: config.quizId,
                    userId: config.userId,
                    blockId: config.blockId || '',
                    containerId: config.overlayContainerId || 'ethiclens-overlay-container',
                    timezone: config.timezone,
                    mode: config.mode || '',
                    maxDuration: config.maxDuration || 0,
                    demoExpiresAt: config.demoExpiresAt || 0,
                    requireFullScreen: !!config.requireFullScreen,
                    pageId: getTab2PageId(),
                    i18n: {
                        locale: sdkI18n.locale || '',
                        strings: sdkI18n.strings || {}
                    }
                }).then(function() {
                    onOverlayReady(config);
                }).catch(function(err) {
                    // eslint-disable-next-line no-console
                    console.error('[EthicLens Monitor] Failed to initialize student overlay:', err);
                    onOverlayAttemptFailed();
                });
                return;
            }

            if (attempts >= SDK_POLL_MAX_ATTEMPTS) {
                // eslint-disable-next-line no-console
                monWarn('[EthicLens Monitor] SDK not available after max attempts — retrying');
                onOverlayAttemptFailed();
                return;
            }

            setTimeout(poll, SDK_POLL_INTERVAL_MS);
        };

        poll();
    }

    /**
     * Emit the single overlay-recovered student alert.
     *
     * @param {number} failedForMs - Duration of the failed episode.
     */
    function emitOverlayRecoveredAlert(failedForMs) {
        if (!channel || failedForMs === null) {
            return;
        }
        var config = monitorConfig || {};
        var eventId;
        try {
            eventId = uuid.safeRandomUUID();
        } catch (error) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens Monitor] Could not generate overlay-recovered alert id:', error);
            return;
        }
        sendMessage('student_alert', {
            eventId: eventId,
            alarmType: 'tab2_overlay_recovered',
            severity: 'low',
            description: 'Proctoring overlay recovered',
            occurredAtMs: Date.now(),
            studentIdentity: 'student-' + String(config.userId || 0),
            alarmParams: {
                failed_for_ms: failedForMs
            }
        });
    }

    /**
     * Restore an active overlay failure from the current block's storage.
     */
    function restoreOverlayEpisode() {
        if (!overlayEpisode || !monitorConfig) {
            return;
        }
        overlayEpisode.setBlockId(monitorConfig.blockId || '');
        if (overlayEpisode.hasFailure()) {
            overlayState = 'failed';
            overlayFailureAlertSent = overlayEpisode.wasAlertSent();
            setOverlayBodyState('failed');
            sendMessage('tab2_overlay_state', {
                failed: true,
                sessionId: monitorConfig.blockId || ''
            });
            window.setTimeout(autoRetryOverlay, OVERLAY_AUTO_RETRY_MS);
        }
    }

    /**
     * Mark the overlay as ready (idempotent).
     *
     * Called from the `initStudentOverlay` promise, from the SDK's direct
     * `overlay_ready` BroadcastChannel signal, and as a safety net when the SDK
     * overlay node is present. Idempotent so any of them can win the race.
     *
     * @param {string} [source] - Which path triggered readiness.
     */
    function markOverlayReady(source) {
        if (overlayState === 'ready') {
            // Repeated ready signals/reinjections must only refresh the state
            // subscription; they must not repaint the gate or steal focus.
            refreshFullscreenStateSubscription(monitorConfig);
            return;
        }
        var failedForMs = overlayEpisode ? overlayEpisode.recovery() : null;
        overlayState = 'ready';
        overlayFailureAlertSent = false;
        cancelShellReveal();
        setOverlayBodyState('ready');
        disarmShellGuard();
        // Clear any overlay-failed annotation on Tab 1.
        sendMessage('tab2_overlay_state', {
            failed: false,
            sessionId: (monitorConfig && monitorConfig.blockId) || ''
        });
        // eslint-disable-next-line no-console
        monLog('[EthicLens Monitor] Student overlay ready (via ' + (source || 'unknown') + ')');
        if (failedForMs !== null) {
            emitOverlayRecoveredAlert(failedForMs);
        }
        var config = monitorConfig;
        syncFullscreenGateForReady(config);
        if (pendingUnlock && tab1Healthy && !sessionEnded && config) {
            pendingUnlock = false;
            unlockTab2(config);
        }
    }

    /**
     * Mark the overlay as ready and release a pending unlock.
     *
     * @param {Object} config - Monitor config from PHP
     */
    function onOverlayReady(config) {
        monitorConfig = config || monitorConfig;
        // markOverlayReady refreshes the subscription on an already-ready
        // overlay without repainting the gate.
        markOverlayReady('initPromise');
    }

    /**
     * Handle a failed overlay attempt: re-inject the SDK bundle and retry, or
     * fail closed (keep the lock and show the terminal shell).
     */
    function onOverlayAttemptFailed() {
        if (sessionEnded) {
            return;
        }
        stopFullscreenStateSubscription();
        hideFullscreenGate();
        var retryStep = MonitorOverlayRetry.failureStep(overlayAttempts);
        overlayAttempts = retryStep.attempts;
        if (overlayEpisode) {
            overlayEpisode.beginFailure();
        }
        // Alert on the first confirmed failure (after the first 15s poll) so
        // the proctor is not left waiting for the full retry cycle. The later
        // attempts stay silent but still re-inject the SDK.
        emitOverlayFailedAlert();
        sendMessage('tab2_overlay_state', {
            failed: true,
            sessionId: (monitorConfig && monitorConfig.blockId) || ''
        });
        var canReinject = retryStep.shouldReinject && monitorConfig && monitorConfig.sdkUrl;
        if (canReinject) {
            // eslint-disable-next-line no-console
            monWarn(
                '[EthicLens Monitor] Re-injecting SDK bundle (attempt ' +
                (overlayAttempts + 1) + ' of ' + MAX_OVERLAY_ATTEMPTS + ')'
            );
            // Reflect that we are retrying (not stuck "connecting") as soon as
            // a non-terminal attempt fails.
            if (overlayState !== 'ready' && overlayState !== 'ended') {
                overlayState = 'retrying';
                setOverlayBodyState('retrying');
            }
            reinjectSdkScript(monitorConfig);
            setTimeout(startOverlayAttempt, retryStep.retryDelayMs);
            return;
        }
        overlayState = 'failed';
        setOverlayBodyState('failed');
        // eslint-disable-next-line no-console
        console.error('[EthicLens Monitor] Student overlay unavailable after retries — Tab 2 stays locked (fail-closed)');
        // Keep retrying automatically so a transient outage recovers. The
        // failed panel stays visible (no flicker) while retrying.
        setTimeout(autoRetryOverlay, OVERLAY_AUTO_RETRY_MS);
    }

    /**
     * Start a new retry cycle without clearing the failed panel.
     */
    function autoRetryOverlay() {
        // Only auto-retry from the terminal failed state; if a manual retry or
        // recovery already moved on, do nothing.
        if (sessionEnded || overlayState !== 'failed') {
            return;
        }
        overlayAttempts = MonitorOverlayRetry.resetAttempts();
        overlayState = 'idle';
        startOverlayAttempt();
    }

    /**
     * Emit a `tab2_overlay_failed` student alert via Tab 1.
     *
     * One per failure episode: it fires the first time the retry prompt is
     * painted and stays silent on automatic retries until the overlay recovers.
     * A reopen starts a new page/episode and may alert again if it still fails.
     * Best-effort: if Tab 1 is also gone the message is dropped (no backend
     * fallback). The event id is unique per emission so ingestion does not
     * dedupe distinct episodes. See ADR-0022.
     */
    function emitOverlayFailedAlert() {
        if (overlayFailureAlertSent || !channel) {
            return;
        }
        var config = monitorConfig || {};
        var eventId;
        try {
            eventId = uuid.safeRandomUUID();
        } catch (error) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens Monitor] Could not generate overlay-failed alert id:', error);
            return;
        }
        var sent = sendMessage('student_alert', {
            eventId: eventId,
            alarmType: 'tab2_overlay_failed',
            severity: 'high',
            description: 'Proctoring overlay failed to load in the quiz tab',
            occurredAtMs: Date.now(),
            studentIdentity: 'student-' + String(config.userId || 0),
            alarmParams: {
                attempts: overlayAttempts
            }
        });
        if (sent) {
            overlayFailureAlertSent = true;
            if (overlayEpisode) {
                overlayEpisode.markAlertSent();
            }
        }
    }

    /**
     * Re-inject the SDK bundle script to recover from a failed initial load.
     *
     * @param {Object} config - Monitor config from PHP (must include sdkUrl)
     */
    function reinjectSdkScript(config) {
        if (!config.sdkUrl) {
            return;
        }
        var previous = document.getElementById('ethiclens-sdk-retry');
        if (previous && previous.parentNode) {
            previous.parentNode.removeChild(previous);
        }
        var script = document.createElement('script');
        script.id = 'ethiclens-sdk-retry';
        script.src = config.sdkUrl +
            (config.sdkUrl.indexOf('?') === -1 ? '?' : '&') +
            'ethiclens_retry=' + Date.now();
        shellMutating = true;
        try {
            document.head.appendChild(script);
        } finally {
            shellMutating = false;
        }
    }

    /**
     * Detect whether current load was triggered by a page reload.
     *
     * @returns {boolean} True when browser navigation type is reload.
     */
    function isReloadNavigation() {
        try {
            if (window.performance && typeof window.performance.getEntriesByType === 'function') {
                var entries = window.performance.getEntriesByType('navigation');
                if (entries && entries.length > 0 && entries[0].type === 'reload') {
                    return true;
                }
            }

            if (window.performance && window.performance.navigation) {
                return window.performance.navigation.type === 1;
            }
        } catch (e) {
            // Ignore and use fallback false.
        }

        return false;
    }

    /**
     * Reuse the "session interrupted" copy for reload-disconnected start.
     *
     * This keeps the same wording across both pathways:
     * 1) Tab 1 drops while Tab 2 is open.
     * 2) Tab 2 reloads while Tab 1 is still down.
     *
     * @param {Object} sdkI18n - Original SDK i18n payload
     * @param {Object} config - Monitor config with localized fallback strings
     * @returns {Object} Cloned i18n payload with overridden init-copy keys
     */
    function applyReloadDisconnectedCopyOverride(sdkI18n, config) {
        var sourceStrings = sdkI18n && sdkI18n.strings ? sdkI18n.strings : {};
        var strings = Object.assign({}, sourceStrings);

        strings['sdk.overlay.block.init.title'] =
            strings['sdk.overlay.block.session.interrupted.title'] ||
            config.str.session_interrupted_title;
        strings['sdk.overlay.block.init.message'] =
            strings['sdk.overlay.block.session.interrupted.message'] ||
            config.str.session_interrupted_message;
        strings['sdk.overlay.block.waiting.initialization'] =
            strings['sdk.overlay.block.waiting.connection'] ||
            config.str.session_interrupted_waiting;

        return {
            locale: sdkI18n && sdkI18n.locale ? sdkI18n.locale : '',
            strings: strings
        };
    }

    return {
        /**
         * Initialize the monitor module for Tab 2.
         *
         * Called by Moodle's RequireJS via js_call_amd() from
         * rule.php::setup_attempt_page().
         *
         * @param {Object} config - Configuration from PHP
         * @param {number} config.quizId - Moodle quiz ID
         * @param {string} [config.overlayContainerId] - Container element ID for student overlay
         */
        init: function(config) {
            // Unconditional breadcrumb: lets a future incident distinguish
            // "the AMD module never ran" from "init failed". See ADR-0022.
            window.__ethiclensMonitorBooted = true;

            // Config is normally provided via global bootstrap to avoid the
            // js_call_amd() payload-size warning in developer mode.
            if ((!config || !config.quizId) && window.ethiclensMonitorConfig) {
                config = window.ethiclensMonitorConfig;
            }

            if (!config || !config.quizId) {
                // eslint-disable-next-line no-console
                console.error('[EthicLens Monitor] Missing quiz configuration');
                return;
            }

            monitorConfig = config;

            var episodeStorage = null;
            try {
                episodeStorage = window.sessionStorage;
            } catch (storageError) {
                episodeStorage = null;
            }
            overlayEpisode = MonitorOverlayEpisode.create({
                storage: episodeStorage,
                quizId: config.quizId,
                now: function() {
                    return Date.now();
                }
            });

            // eslint-disable-next-line no-console
            monLog('[EthicLens Monitor] Initializing for quiz', config.quizId);

            // If the session already ended normally (Tab 2 reloaded or navigated
            // after the end), do not re-lock: the quiz must stay usable to
            // submit/review. PHP re-renders the locked class on every page load,
            // so clear it explicitly here.
            if (hasSessionEndedMarker(config.quizId)) {
                sessionEnded = true;
                applyUnlockedState(config);
            } else {
                lockTab2(config);
            }

            // The opt-in fullscreen gate starts before the SDK overlay is
            // ready; the hard-lock shell covers it until the overlay is up.
            if (!sessionEnded) {
                initFullscreenGate(config);
            }

            var hasTabInstance = loadTab2InstanceId(config);
            if (!hasTabInstance && !sessionEnded) {
                showTab2IdentityBlockedPanel();
                return;
            }

            // 1. Set up BroadcastChannel.
            setupChannel(config.quizId, config);
            restoreOverlayEpisode();

            // 2. Adapter-owned presence heartbeat: keeps Tab 1 from mistaking a
            //    dead SDK for a closed Tab 2.
            if (!sessionEnded) {
                startTab2PresenceHeartbeat();
            }

            // 3. Reveal the server-side shell only after a short grace period.
            scheduleShellReveal();

            // 4. Watch for quiz submission and unload lifecycle.
            watchForQuizFinish();

            // 5. Initialize student overlay (polls for SDK availability),
            //    unless we are on the review page (quiz already finished).
            if (window.location.href.indexOf('review.php') === -1) {
                initOverlay(config);
            }

            window.ethiclensMonitorConfig = config;
        }
    };
});
