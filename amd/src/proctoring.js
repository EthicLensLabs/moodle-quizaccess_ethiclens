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
 * EthicLens — Moodle AMD Loader (Tab 1: Proctoring Tab)
 *
 * v0.6.0 — Thin shell architecture.
 *
 * This module is a GLUE LAYER between Moodle and the EthicLens SDK.
 * It handles only Moodle-specific concerns:
 *   - Reading config from the PHP-rendered data attribute
 *   - Acceptance checkbox validation + binding the server-rendered
 *     "Start setup" button (Phase 1)
 *   - Loading the SDK script
 *   - Starting a session via the backend API
 *   - Setting the Moodle SESSION flag via AJAX (so prevent_access() allows through)
 *   - Hiding the prevent_access message by stable ID selector
 *   - Reserving/opening the quiz popup from a user gesture (Safari-safe)
 *   - BroadcastChannel relay between Tab 1 and Tab 2
 *
 * ALL UI rendering after Phase 1 is delegated to the SDK:
 *   - Camera/mic/screen permissions UI
 *   - Error states
 *   - Active session state (warning banner + "Continue quiz" button)
 *   - The plugin appends the "Continue quiz" button and opens the popup from
 *     its click, staying inside Safari's transient user activation.
 *
 * Config is read from the data-config attribute on #ethiclens-setup-panel
 * (set by rule.php). The attribute is removed after parsing for security.
 *
 * @module     quizaccess_ethiclens/proctoring
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([
    'quizaccess_ethiclens/uuid',
    'quizaccess_ethiclens/tab2-popup-href',
    'quizaccess_ethiclens/tab2-popup-recovery',
    'quizaccess_ethiclens/tab2-liveness-adapter',
    'quizaccess_ethiclens/tab2-liveness-bridge',
    'quizaccess_ethiclens/tab2-instance',
    'quizaccess_ethiclens/tab2-terminal-replay'
], function(uuid, Tab2PopupHref, Tab2PopupRecovery, Tab2LivenessAdapter, Tab2LivenessBridge,
    Tab2Instance, Tab2TerminalReplay) {
    'use strict';

    var SDK_SCRIPT_ID = 'ethiclens-sdk';

    /** @type {boolean} Whether SDK initialization has started */
    var sdkInitStarted = false;

    /**
     * Whether the current attempt reached an active proctoring session
     * (i.e. `onReady` fired). Distinguishes a genuine end-of-session from a
     * preflight lease expiry, where the backend releases the reservation
     * before the student ever starts.
     *
     * @type {boolean}
     */
    var proctoringActive = false;

    /** @type {boolean} Whether reload notice was already sent */
    var tab1ReloadNoticeSent = false;

    /** @type {Function|null} Handler used for reload pre-notice */
    var tab1ReloadNoticeHandler = null;

    /** @type {Function|null} Cleanup handler for Tab 2 presence watchdog state */
    var tab2PresenceCleanup = null;

    /** @type {Function|null} Re-broadcast Tab 1 session state to Tab 2 */
    var tab2StateSync = null;

    /**
     * Retained terminal session-end payload.
     *
     * BroadcastChannel does not buffer messages. If the session ends while Tab 2
     * (quiz popup) is still loading, its single `session_ended` broadcast is
     * lost and Tab 2 stays on the initial blocking overlay. Keeping the payload
     * in memory lets Tab 1 replay it when Tab 2 asks for the session state.
     *
     * @type {{reason?: string, message?: string, title?: string, hint?: string,
     *     sessionId?: string, timestamp?: number}|null}
     */
    var terminalSessionEnd = null;

    /**
     * Clear the retained terminal state and release any terminal responder.
     *
     * Called when a new supervised session starts so a stale end state can
     * never leak into the fresh session.
     */
    function resetTerminalSessionEnd() {
        terminalSessionEnd = null;
        if (window._ethicLensChannel) {
            try {
                window._ethicLensChannel.close();
            } catch (err) {
                // Ignore: the channel may already be closing.
            }
            window._ethicLensChannel = null;
        }
    }

    /**
     * Replay the retained terminal state to a Tab-2 probe, if it applies.
     *
     * @param {BroadcastChannel} target Channel used to answer the probe.
     * @param {Object} message Incoming probe message.
     * @returns {boolean} True when a replay was sent.
     */
    function replayTerminalToChannel(target, message) {
        if (
            !terminalSessionEnd
            || !message
            || !Tab2TerminalReplay.shouldReplay(message.type)
            || !Tab2TerminalReplay.matchesSession(terminalSessionEnd, message.sessionId)
        ) {
            return false;
        }
        try {
            target.postMessage(Tab2TerminalReplay.buildReplay(terminalSessionEnd));
            return true;
        } catch (err) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens] Failed to replay terminal session state:', err);
            return false;
        }
    }

    /**
     * Retain a terminal payload and ensure a responder channel exists.
     *
     * @param {number|string} quizId Quiz id used for the BroadcastChannel name.
     * @param {Object} payload Terminal session-end payload.
     */
    function retainTerminalSessionEnd(quizId, payload) {
        terminalSessionEnd = payload;
        if (window._ethicLensChannel) {
            return;
        }
        if (!quizId) {
            return;
        }
        try {
            var responder = new BroadcastChannel('ethiclens-quiz-' + quizId);
            responder.onmessage = function(event) {
                replayTerminalToChannel(responder, event.data);
            };
            window._ethicLensChannel = responder;
        } catch (err) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens] Failed to create terminal responder channel:', err);
        }
    }

    /** @type {{probeId: string, resolve: Function, timer: number}|null} Pending Tab 2 probe */
    var pendingTab2Probe = null;

    /** @type {boolean} Whether the expel attempt-submit request was sent */
    var attemptFinishRequested = false;

    /** @type {boolean} Whether the Tab-1 audio failure was already logged */
    var notificationSoundFailureLogged = false;

    /** @type {string} Fixed window name shared by every quiz-popup open path */
    var QUIZ_POPUP_NAME = 'quizpopup';

    /** @type {Window|null} Reserved or live quiz popup handle */
    var quizPopupWindow = null;

    /** @type {number} Opening/recovery time for the next popup focus grace */
    var tab2PendingFocusGraceAt = 0;

    /** @type {string} Page id from before an in-flight Tab-2 navigation */

    /** @type {Object|null} Raw Tab-2 geometry snapshot for the navigation episode */

    /** @type {boolean} Whether a popup open/probe flow is already running */
    var quizPopupOpenInFlight = false;

    /** @type {number} Monotonic generation for each reserved/replaced popup */
    var popupGeneration = 0;

    /** @type {boolean} Whether the Continue quiz path asked for holding observation */
    var holdingObservationRequested = false;

    /** @type {Function|null} Arm the Tab-1 observer on the current holding page */
    var tab1HoldingObserverArm = null;

    /** @type {Function|null} Flush/stop the holding observer before navigation */
    var tab1HoldingObserverFinalize = null;

    /** @type {string} Session id for the pre-init Tab-1 observer start */
    var tab1ObserverSessionId = '';

    /** @type {number} Quiz id for the pre-init Tab-1 observer fullscreen policy */
    var tab1ObserverQuizId = 0;

    /** @type {boolean} Fullscreen policy for the pre-init Tab-1 observer */
    var tab1ObserverRequireFullScreen = false;

    /** @type {string} Session id for the SDK liveness observer */
    var tab2LivenessSessionId = '';

    /** @type {Object|null} Popup that owns the current liveness observer */
    var tab2LivenessStartedPopup = null;

    /** @type {string} Expected popup instance for the active observer */
    var tab2LivenessExpectedInstanceId = '';

    /** @type {boolean} Terminal fail-closed latch for liveness */
    var tab2LivenessFailed = false;

    /** @type {boolean} Whether the fail-closed UI/channel was finalized */
    var tab2LivenessFailureFinalized = false;

    /** @type {Error|*} Last liveness failure */
    var tab2LivenessFailureError = null;

    /** @type {Object} Single plugin-side adapter state for overlay and liveness */
    var tab2AdapterState = {
        liveness: null,
        overlayReady: false,
        overlayFailed: false
    };

    /** @type {string} Last effective Tab2AdapterState projection */
    var tab2AdapterLastKey = '';

    /** @type {Object|null} Config captured for the fail-closed panel */
    var tab2LivenessConfig = null;

    /** @type {Object} Forwarding bridge bound to the current session scope */
    var tab2LivenessBridge = null;

    /**
     * Resolve the SDK Tab-1 observer API with its capability check.
     *
     * @returns {Object|null} The SDK global, or null when the capability is missing.
     */
    function getSdkTab1ObserverApi() {
        if (
            !window.EthicLens
            || !window.EthicLens.capabilities
            || window.EthicLens.capabilities.tab1Observer !== true
            || typeof window.EthicLens.startTab1Observer !== 'function'
            || typeof window.EthicLens.notifyTab1Observer !== 'function'
            || typeof window.EthicLens.stopTab1Observer !== 'function'
        ) {
            return null;
        }
        return window.EthicLens;
    }

    /** Re-arm the one-shot early focus recovery for a new popup navigation. */
    function resetTab1InitialFocusRecovery() {
        if (
            window.EthicLens
            && typeof window.EthicLens.resetTab1InitialFocusRecovery === 'function'
        ) {
            window.EthicLens.resetTab1InitialFocusRecovery();
        }
    }

    /**
     * Arm the Tab-1 observer across a reused/loaded popup navigation, before
     * the real attempt page emits `tab2_ready`. This lets the early focus
     * recovery fire while the page is loading, not after the overlay SDK.
     *
     * @param {Window} popup - Quiz popup being navigated
     */
    function armEarlyFocusObserver(popup) {
        if (!popup || popup.closed || tab2SessionFinished) {
            return;
        }
        resetTab1InitialFocusRecovery();
        var api = getSdkTab1ObserverApi();
        var sessionId = String(tab1ObserverSessionId || '');
        if (!api || !sessionId) {
            // eslint-disable-next-line no-console
            console.warn(
                '[EthicLens] Tab-1 early focus observer not armed: '
                + 'missing SDK API or sessionId'
            );
            return;
        }
        api.startTab1Observer({
            popup: popup,
            pageId: 'holding:' + popupGeneration,
            sessionId: sessionId,
            mode: 'holding',
            initialFocusRecovery: true,
            quizId: tab1ObserverQuizId,
            requireFullScreen: tab1ObserverRequireFullScreen,
            graceMs: 0
        });
    }

    /**
     * Start the holding observer as soon as the popup is reserved, before the
     * SDK init promise resolves. Pre-runtime alerts are queued by the SDK.
     *
     * @param {Window} popup - Reserved holding popup.
     */
    function startTab1HoldingObserver(popup) {
        if (
            !holdingObservationRequested
            || !popup
            || popup.closed
            || tab2SessionFinished
            || !isQuizPopupHolding(popup)
        ) {
            return;
        }
        var api = getSdkTab1ObserverApi();
        if (!api) {
            return;
        }
        var sessionId = String(tab1ObserverSessionId || '');
        if (!sessionId) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens] Tab-1 holding observer not started: missing sessionId');
            return;
        }
        var options = {
            popup: popup,
            pageId: 'holding:' + popupGeneration,
            sessionId: sessionId,
            mode: 'holding',
            // The holding page is the earliest point to report a recovered
            // focus, before the real attempt page (and the overlay SDK) loads.
            initialFocusRecovery: true,
            quizId: tab1ObserverQuizId,
            requireFullScreen: tab1ObserverRequireFullScreen
        };
        if (tab2PendingFocusGraceAt) {
            options.popupOpenedAt = tab2PendingFocusGraceAt;
            tab2PendingFocusGraceAt = 0;
        } else {
            // Re-arms after page navigation must not inherit the opening
            // focus grace; only a newly reserved popup gets it.
            options.graceMs = 0;
        }
        // A new holding popup must re-arm the one-shot early recovery even
        // when the supervision session id is reused.
        resetTab1InitialFocusRecovery();
        api.startTab1Observer(options);
        // eslint-disable-next-line no-console
        console.log('[EthicLens] Tab-1 holding observer armed:', options.pageId);
    }

    /** @type {number|null} 1 s probe while the popup has no presence yet */

    /** @type {Object} Pure reducer state for the pre-ready popup probe */

    /** @type {Object|null} Pre-ready alert waiting for the SDK runtime */

    /** @type {string} Session id the popup was last navigated for */
    var quizPopupLaunchedSessionId = '';

    /** @type {Function|null} Retry handler used by the blocked-popup banner */
    var quizPopupRetry = null;

    /** @type {Function|null} Reopen handler for a completed adjustment */
    var quizPopupReopen = null;

    /**
     * Whether Tab 2 reported that the attempt was submitted.
     *
     * Module-level so onFocusQuizPopup() cannot reopen the quiz during the
     * small window between submission and the quiz_finished message.
     *
     * @type {boolean}
     */
    var tab2SessionFinished = false;

    /** @type {Object|null} Popup reserved by the final preflight click */
    var preflightReservedPopup = null;

    /** @type {number|null} Safety timer for an unconsumed preflight reservation */
    var preflightReservationTimer = null;

    /** @type {number|null} Pending Continue quiz attention check */
    var continueQuizAttentionTimer = null;

    // =========================================================================
    // Notification sound (Tab 1).
    // =========================================================================

    /**
     * Unlock Web Audio synchronously inside a trusted user gesture.
     *
     * Safari/WebKit starts an AudioContext suspended when it is created outside
     * a gesture. The SDK owns the beep but is loaded after the "Start setup"
     * click, so this bootstraps a shared context that the SDK adopts through
     * `window.__ethiclensNotificationAudioContext`.
     *
     * Must be called directly from a click/keydown handler (not after an
     * `await`), otherwise the gesture token is gone.
     */
    function primeNotificationAudioFromGesture() {
        try {
            if (window.EthicLens && typeof window.EthicLens.primeNotificationAudio === 'function') {
                window.EthicLens.primeNotificationAudio();
                return;
            }

            var AudioContextCtor = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextCtor) {
                return;
            }

            var ctx = window.__ethiclensNotificationAudioContext;
            if (!ctx || ctx.state === 'closed') {
                ctx = new AudioContextCtor();
                window.__ethiclensNotificationAudioContext = ctx;
            }

            if (ctx.state !== 'running' && typeof ctx.resume === 'function') {
                var resumeResult = ctx.resume();
                if (resumeResult && typeof resumeResult.catch === 'function') {
                    resumeResult.catch(function() {
                        // The next gesture can retry.
                    });
                }
            }

            // A one-sample silent source forces the graph to start on Safari.
            var buffer = ctx.createBuffer(1, 1, ctx.sampleRate || 44100);
            var source = ctx.createBufferSource();
            source.buffer = buffer;
            source.connect(ctx.destination);
            source.start(0);
        } catch (err) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens] Failed to prime notification audio:', err);
        }
    }

    /**
     * Attempt the Tab-1 chat beep.
     *
     * @returns {boolean} true when the SDK can own the sound for this chat.
     *          false only when the loaded SDK predates the shared helper, so
     *          Tab 2 keeps its legacy beep.
     */
    function tryPlayTab1ChatSound() {
        if (!window.EthicLens || typeof window.EthicLens.playChatNotification !== 'function') {
            return false;
        }

        try {
            var played = window.EthicLens.playChatNotification();
            if (!played && !notificationSoundFailureLogged) {
                notificationSoundFailureLogged = true;
                // eslint-disable-next-line no-console
                console.warn('[EthicLens] Chat notification is owned by Tab 1 but its ' +
                    'AudioContext is not running; this message will be silent.');
            }
        } catch (err) {
            if (!notificationSoundFailureLogged) {
                notificationSoundFailureLogged = true;
                // eslint-disable-next-line no-console
                console.warn('[EthicLens] Chat notification sound failed in Tab 1:', err);
            }
        }

        // The SDK has the capability. Do not ask Tab 2 to play a second beep,
        // even when this attempt failed: the failure is logged and observed.
        return true;
    }

    // =========================================================================
    // Browser support pre-check.
    // =========================================================================

    /**
     * Check whether the browser can run EthicLens.
     *
     * livekit-client requires the Web Streams API (WritableStream /
     * ReadableStream). Browsers without native Streams (Safari < 13.1,
     * Firefox < 113) cannot run the SDK. This check runs BEFORE loading
     * the SDK script so we never attempt to parse a bundle that uses
     * ES2020 syntax the browser doesn't understand (e.g. iOS 12 Safari).
     *
     * MUST use only ES5-compatible syntax so it works on old browsers.
     *
     * @returns {boolean} true if the browser is supported
     */
    function isBrowserSupported() {
        return (
            typeof WritableStream === 'function' &&
            typeof ReadableStream === 'function'
        );
    }

    // =========================================================================
    // SDK loading.
    // =========================================================================

    /**
     * Load the EthicLens SDK script.
     *
     * @param {Object} config - Plugin configuration (uses config.sdkUrl)
     * @returns {Promise} Resolves when SDK is loaded
     */
    function loadSDK(config) {
        var sdkUrl = config.sdkUrl;
        return new Promise(function(resolve, reject) {
            if (window.EthicLens) {
                resolve();
                return;
            }
            if (document.getElementById(SDK_SCRIPT_ID)) {
                var checkInterval = setInterval(function() {
                    if (window.EthicLens) {
                        clearInterval(checkInterval);
                        resolve();
                    }
                }, 100);
                return;
            }
            var script = document.createElement('script');
            script.id = SDK_SCRIPT_ID;
            script.src = sdkUrl;
            script.async = true;
            script.onload = function() {
                if (window.EthicLens) {
                    resolve();
                } else {
                    reject(new Error(config.str.error_sdk_not_found));
                }
            };
            script.onerror = function() {
                reject(new Error(config.str.error_sdk_load_failed));
            };
            document.head.appendChild(script);
        });
    }

    // =========================================================================
    // Backend API.
    // =========================================================================

    /**
     * Call the local Moodle proxy to start a session securely.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @returns {Promise<Object>} Session data with livekit_token, ws_url, room_name, etc.
     */
    function startSession(config) {
        var params = new URLSearchParams();
        params.append('quizid', config.quizId);
        params.append('cmid', config.cmid);
        params.append('courseid', config.courseId);
        params.append('sesskey', config.sesskey);

        return fetch(config.ajaxStartSessionUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body: params.toString(),
            credentials: 'same-origin'
        }).then(function(response) {
            if (!response.ok) {
                return response.json().then(function(data) {
                    var msg = data.message || data.error || data.detail || ('HTTP ' + response.status);
                    var startErr = new Error(msg);
                    // Preserve the backend business code (e.g. REVOCATION_PENDING)
                    // so the caller can offer a targeted retry instead of treating
                    // a transient condition as a hard error (ADR-0019).
                    if (data.error_code) {
                        startErr.code = data.error_code;
                    }
                    throw startErr;
                }).catch(function(parseErr) {
                    if (parseErr.message && parseErr.message.indexOf('HTTP') !== 0) {
                        throw parseErr;
                    }
                    throw new Error(config.str.error_session_start_failed + ' (HTTP ' + response.status + ')');
                });
            }
            return response.json();
        }).then(function(data) {
            if (!data.success) {
                throw new Error(data.error || config.str.error_session_start_failed);
            }
            return data.data; // The actual session data is inside the 'data' property
        });
    }

    /**
     * Release the reserved preflight license immediately on student cancel.
     *
     * Best-effort: the backend aborts the un-started reservation (refund),
     * revokes its preflight tokens and removes both student identities. If the
     * call fails, the preflight lease + reconciler is the safety net.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @returns {Promise<Object>} Parsed response (ignored by the caller)
     */
    function releasePreflight(config) {
        var params = new URLSearchParams();
        params.append('quizid', config.quizId);
        params.append('cmid', config.cmid);
        params.append('courseid', config.courseId);
        params.append('sesskey', config.sesskey);

        return fetch(config.ajaxReleasePreflightUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body: params.toString(),
            credentials: 'same-origin'
        }).then(function(response) {
            return response.json().catch(function() {
                return { success: false };
            });
        }).catch(function() {
            // Network error: the lease/reconciler releases it later.
            return { success: false };
        });
    }

    /**
     * Consume the student's open attempt after a production proctor expel.
     *
     * Tab 1 is the stable LiveKit client (it never navigates during the exam)
     * and receives the `expelled` end directly, so it — not Tab 2 — owns this
     * call: a Tab-2 relay can be dropped while the quiz page reloads between
     * questions, which would leave the attempt open forever. The endpoint is
     * sesskey-gated and resolves the attempt server-side from the session user.
     *
     * Best-effort and once-only: a missing/already-finished attempt is a no-op
     * server-side, and a failure never blocks the expel UX (the teacher can
     * close the attempt manually). See ADR-0023 §6 / lesson #32.
     *
     * @param {Object} config - Configuration from PHP plugin
     */
    function finishAttempt(config) {
        if (attemptFinishRequested || !config || !config.ajaxFinishAttemptUrl) {
            return;
        }
        attemptFinishRequested = true;

        var params = new URLSearchParams();
        params.append('quizid', config.quizId);
        params.append('cmid', config.cmid);
        params.append('courseid', config.courseId);
        params.append('sesskey', config.sesskey);

        fetch(config.ajaxFinishAttemptUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body: params.toString(),
            credentials: 'same-origin'
        }).then(function(response) {
            return response.json().catch(function() {
                return { success: false };
            });
        }).then(function(data) {
            // eslint-disable-next-line no-console
            console.log('[EthicLens] Expel attempt-submit result:', data);
        }).catch(function(err) {
            // Best-effort: the attempt stays open and the teacher can close it.
            // eslint-disable-next-line no-console
            console.warn('[EthicLens] Expel attempt-submit failed:', err);
        });
    }

    // =========================================================================
    // Moodle integration helpers.
    // =========================================================================

    /**
     * Notify Moodle that proctoring is ready (AJAX call).
     *
     * Sets the SESSION flag so prevent_access() allows the student through
     * when startattempt.php checks access server-side.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @param {string} token - LiveKit token
     * @param {string} room - LiveKit room name
     * @returns {Promise} Resolves when the session flag is set
     */
    function notifyProctoringReady(config, token, room) {
        var params = new URLSearchParams();
        params.append('quizid', config.quizId);
        params.append('cmid', config.cmid);
        params.append('courseid', config.courseId);
        params.append('sesskey', config.sesskey);
        params.append('token', token || '');
        params.append('room', room || '');

        return fetch(config.ajaxUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body: params.toString(),
            credentials: 'same-origin'
        }).then(function(response) {
            return response.json();
        }).then(function(data) {
            if (!data.success) {
                throw new Error(data.error || config.str.error_proctoring_ready_failed);
            }
            return data;
        });
    }

    /**
     * Hide the prevent_access message rendered by Moodle.
     *
     * Uses a stable ID selector (#pa-prevent-msg) set by prevent_access()
     * in rule.php, avoiding fragile text-content matching.
     *
     * @param {string} selector - CSS selector for the prevent message element
     */
    function hidePreventMessage(selector) {
        var el = document.querySelector(selector);
        if (el) {
            // The prevent message is rendered inside a <p> by Moodle.
            // Hide the parent <p> (or whatever wrapper Moodle uses).
            var wrapper = el.closest('p') || el.parentElement;
            if (wrapper) {
                wrapper.style.display = 'none';
            }
        }
    }

    /**
     * Hide Moodle-owned setup elements inside the panel.
     *
     * Hides the title, instructions, checkbox, and start button while keeping
     * the panel wrapper and SDK container visible. This allows the SDK to
     * continue rendering its "active session" UI (warning banner, "Continue
     * quiz" button, reconnecting state) inside the container.
     *
     * @param {Object} config - Configuration from PHP plugin
     */
    function hideSetupElements(config) {
        var panel = document.getElementById('ethiclens-setup-panel');
        if (!panel) {
            return;
        }

        // Hide the card title (h4).
        var title = panel.querySelector('.card-title');
        if (title) {
            title.style.display = 'none';
        }

        // Hide the instructions block (div.mb-3 before the checkbox).
        var checkbox = document.getElementById(config.checkboxId);
        if (checkbox) {
            var checkboxWrapper = checkbox.closest('.form-check');
            // The instructions div is the sibling before the checkbox wrapper.
            if (checkboxWrapper && checkboxWrapper.previousElementSibling) {
                var instructions = checkboxWrapper.previousElementSibling;
                if (instructions.classList.contains('mb-3')) {
                    instructions.style.display = 'none';
                }
            }
            // Hide the checkbox wrapper itself.
            if (checkboxWrapper) {
                checkboxWrapper.style.display = 'none';
            }
        }

        // Hide the "Start setup" button.
        var startBtn = document.getElementById('ethiclens-start-setup-btn');
        if (startBtn) {
            startBtn.style.display = 'none';
        }
    }

    /**
     * Restore the Moodle-owned setup elements hidden by
     * {@link hideSetupElements}: card title, instructions, acceptance checkbox
     * and the "Start setup" button.
     *
     * Called on terminal ends where the student may start a new supervised
     * session in place (block cap, preflight lease expiry, duplicate device), so
     * the full Phase 1 reappears with the SDK status message rendered below —
     * the same pattern used for demo/test/practice ends — and no Tab 1 reload
     * is required (ADR-0019).
     *
     * @param {Object} config - Configuration from PHP plugin
     */
    function showSetupElements(config) {
        var panel = document.getElementById('ethiclens-setup-panel');
        if (!panel) {
            return;
        }

        // Restore the card title (h4).
        var title = panel.querySelector('.card-title');
        if (title) {
            title.style.display = '';
        }

        // Restore the instructions block and the acceptance checkbox.
        var checkbox = document.getElementById(config.checkboxId);
        if (checkbox) {
            var checkboxWrapper = checkbox.closest('.form-check');
            if (checkboxWrapper && checkboxWrapper.previousElementSibling) {
                var instructions = checkboxWrapper.previousElementSibling;
                if (instructions.classList.contains('mb-3')) {
                    instructions.style.display = '';
                }
            }
            if (checkboxWrapper) {
                checkboxWrapper.style.display = '';
            }
        }

        // Restore the "Start setup" button.
        var startBtn = document.getElementById('ethiclens-start-setup-btn');
        if (startBtn) {
            startBtn.style.display = '';
        }
    }

    /**
     * Build the window.open feature string for the quiz popup.
     *
     * Every open path (reserve, navigate, retry) must use the exact same string:
     * Safari may treat a named window with different features as a new window,
     * which is what produced duplicate tabs.
     *
     * The core `openpopup()` helper only rewrites `width`/`height` tokens that
     * already exist, and this module builds its own options string (it does not
     * inherit `popup_action`'s default size), so we append the screen sizing
     * here. Without it the popup opens at the browser default size (v0.8.1
     * regression).
     *
     * @param {Object} config - Configuration from PHP plugin
     * @returns {string} window.open feature string
     */
    function buildPopupOptions(config) {
        var screenObj = window.screen || {};
        var width = screenObj.availWidth || 1280;
        var height = screenObj.availHeight || 800;
        var base = config.popupOptions || '';
        return (base ? base + ',' : '') + 'width=' + width + ',height=' + height;
    }

    /**
     * Read a popup-related localized string from the plugin config.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @param {string} key - Config string key
     * @returns {string} Localized string
     */
    function popupString(config, key) {
        if (config && config.str && config.str[key]) {
            return config.str[key];
        }
        return '';
    }

    /**
     * Whether the popup already contains a navigated page.
     *
     * Cross-origin access errors mean the window exists and is loaded (the quiz
     * lives on the same Moodle origin in practice, but the opener may still hit
     * a security error while the popup is navigating).
     *
     * @param {Window|null} popup - Popup handle
     * @returns {boolean} True when the popup is not a blank reservation
     */
    function isQuizPopupLoaded(popup) {
        if (!popup || popup.closed) {
            return false;
        }
        try {
            return Tab2PopupHref.isQuizPopupHref(popup.location.href);
        } catch (accessErr) {
            return true;
        }
    }

    /**
     * Whether the popup still contains the local holding document.
     *
     * The location may already point at startattempt.php while the navigation
     * request is pending; the document marker is the reliable signal.
     *
     * @param {Window|null} popup - Popup handle
     * @returns {boolean} True when the holding document is still loaded
     */
    function isQuizPopupHolding(popup) {
        if (!popup || popup.closed) {
            return false;
        }
        try {
            var doc = popup.document;
            return !!(
                doc
                && doc.documentElement
                && doc.documentElement.getAttribute('data-ethiclens-holding') === '1'
            );
        } catch (accessErr) {
            return false;
        }
    }

    /**
     * Whether a loaded popup is parked on a page EthicLens may re-navigate.
     *
     * Mirrors Moodle's own popup behaviour: core re-opens the named `quizpopup`
     * with the start-attempt URL on every Attempt/Continue click, so a popup
     * left on the login page after the Moodle session expired recovers. The
     * only exception EthicLens needs is a popup that is positively a live quiz
     * surface (attempt/summary/review), because reloading it would tear down a
     * live attempt (lesson #29). Reading the location of a cross-origin popup
     * throws; that cannot be a live quiz page (the quiz is same-origin), so it
     * is recoverable.
     *
     * @param {Window|null} popup - Popup handle
     * @returns {boolean} True when the popup should be navigated, not focused
     */
    function isQuizPopupRecoverable(popup) {
        return Tab2PopupRecovery.isPopupRecoverable(popup);
    }

    /**
     * Whether the popup's sessionStorage can be read/written from Tab 1.
     *
     * A cross-origin popup (e.g. an SSO/IdP login page) throws on any access.
     * Its instance identity cannot be established until it is back on the
     * Moodle origin.
     *
     * @param {Window|null} popup - Popup handle
     * @returns {boolean} True when sessionStorage is reachable
     */
    function canAccessPopupSessionStorage(popup) {
        try {
            return typeof popup.sessionStorage.length === 'number';
        } catch (accessError) {
            return false;
        }
    }

    /**
     * Re-home a cross-origin popup on a static same-origin holding page.
     *
     * A cross-origin popup (typically an SSO/IdP login) cannot be inspected or
     * tagged through sessionStorage. Close + window.open is blocked by Safari's
     * popup blocker even inside the click gesture, so navigate the existing
     * window instead: a script-initiated navigation is not popup-blocked and
     * the static holding page shares the Moodle origin again. The ready step
     * then writes the popup identity and navigates it to the quiz.
     *
     * @param {Window} popup - Cross-origin popup to re-home
     * @param {Object} config - Configuration from PHP plugin
     * @returns {boolean} True when the navigation was requested
     */
    function rehomeCrossOriginQuizPopup(popup, config) {
        if (!config || !config.popupHoldingUrl) {
            return false;
        }
        // If this handle already owned a liveness observer, stop it before the
        // intentional navigation so the re-home is not reported as a student
        // closing Tab 2. attachTab2Liveness() restarts it after the ready step.
        if (tab2LivenessStartedPopup === popup) {
            if (window.EthicLens
                && typeof window.EthicLens.stopTab2LivenessObserver === 'function') {
                try {
                    window.EthicLens.stopTab2LivenessObserver();
                } catch (stopError) {
                    // Best-effort: the popup is being re-homed anyway.
                }
            }
            tab2LivenessStartedPopup = null;
        }
        try {
            // replace() avoids a back-button entry pointing at the IdP; fall
            // back to the href setter, which is always allowed cross-origin.
            popup.location.replace(config.popupHoldingUrl);
            return true;
        } catch (replaceError) {
            try {
                popup.location.href = config.popupHoldingUrl;
                return true;
            } catch (assignError) {
                return false;
            }
        }
    }

    /**
     * Write the local holding page shown while the ready flag is persisted.
     *
     * The page is written synchronously right after `window.open()` so the
     * reserved popup never shows an empty white window. It is same-origin
     * (about:blank), so it can be replaced later by `startAttemptUrl`.
     *
     * @param {Window} popup - Reserved popup handle
     * @param {Object} config - Configuration from PHP plugin
     */
    function writeQuizPopupHoldingPage(popup, config) {
        try {
            var doc = popup.document;
            if (!doc) {
                return;
            }
            doc.open();
            doc.write(
                '<!DOCTYPE html><html data-ethiclens-holding="1"><head><meta charset="utf-8">' +
                '<meta name="viewport" content="width=device-width, initial-scale=1">' +
                '</head><body></body></html>'
            );
            doc.close();

            var title = popupString(config, 'popup_preparing');
            doc.title = title;

            var body = doc.body;
            if (!body) {
                return;
            }
            body.style.cssText = 'margin:0;min-height:100vh;display:flex;' +
                'align-items:center;justify-content:center;background:#f8fafc;' +
                'color:#0f172a;font-family:-apple-system,BlinkMacSystemFont,' +
                '"Segoe UI",Roboto,sans-serif;';

            var style = doc.createElement('style');
            style.textContent = '@keyframes ethiclens-popup-spin{to{transform:rotate(360deg)}}';
            body.appendChild(style);

            var box = doc.createElement('div');
            box.style.cssText = 'text-align:center;padding:24px;max-width:420px;';

            var spinner = doc.createElement('div');
            spinner.style.cssText = 'width:28px;height:28px;margin:0 auto 16px;' +
                'border:3px solid #cbd5e1;border-top-color:#2563eb;border-radius:50%;' +
                'animation:ethiclens-popup-spin .8s linear infinite;';
            box.appendChild(spinner);

            var message = doc.createElement('p');
            message.textContent = title;
            message.style.cssText = 'margin:0;font-size:16px;font-weight:600;';
            box.appendChild(message);

            body.appendChild(box);
        } catch (writeErr) {
            // A cross-origin or already-closed window cannot be painted; the
            // later navigation still works, so this is non-fatal.
        }
    }

    /**
     * Return the SDK liveness API when it is available.
     *
     * @returns {Object|null}
     */
    function getTab2LivenessApi() {
        return window.EthicLens || null;
    }

    /**
     * Apply the single plugin-side adapter state, deduplicating by fields.
     *
     * @param {Object} liveness - SDK liveness projection.
     * @param {boolean} overlayReady - Whether the overlay is ready.
     * @param {boolean} overlayFailed - Whether the overlay failed.
     */
    function applyTab2AdapterState(liveness, overlayReady, overlayFailed) {
        tab2AdapterState.liveness = liveness || tab2AdapterState.liveness;
        tab2AdapterState.overlayReady = overlayReady === true;
        tab2AdapterState.overlayFailed = overlayFailed === true;
        var key = Tab2LivenessBridge.stateKey(
            tab2AdapterState.liveness,
            tab2AdapterState.overlayReady,
            tab2AdapterState.overlayFailed
        );
        if (key === tab2AdapterLastKey) {
            return;
        }
        tab2AdapterLastKey = key;
    }

    /**
     * Terminal fail-closed path for SDK liveness errors.
     *
     * @param {Object} config - Plugin configuration.
     * @param {Error|*} error - The originating error.
     */
    function failClosedTab2Liveness(config, error) {
        tab2LivenessConfig = config || tab2LivenessConfig;
        if (error) {
            tab2LivenessFailureError = error;
        }
        tab2LivenessFailed = true;
        if (tab2LivenessFailureFinalized) {
            return;
        }
        var resolvedConfig = tab2LivenessConfig || {};
        var api = getTab2LivenessApi();
        if (api && typeof api.stopTab2LivenessObserver === 'function') {
            try {
                api.stopTab2LivenessObserver();
            } catch (stopError) {
                // The fail-closed panel below is the observable path.
            }
        }
        quizPopupRetry = null;
        quizPopupReopen = null;
        var panel = document.getElementById('ethiclens-active-session')
            || document.getElementById(resolvedConfig.containerId || '');
        var continueButton = document.getElementById('pa-continue-btn');
        var channel = window._ethicLensChannel || null;
        // Preflight reserve has no channel/Continue yet. Defer until onReady
        // has created them, otherwise the terminal UI would be invisible.
        if (!channel || !continueButton) {
            return;
        }
        tab2LivenessFailureFinalized = true;
        var strings = resolvedConfig.str || {};
        if (Tab2LivenessAdapter) {
            Tab2LivenessAdapter.failClosedTab2Liveness({
                document: document,
                panel: panel,
                continueButton: continueButton,
                channel: channel,
                title: strings.liveness_unavailable_title,
                message: strings.liveness_unavailable_message,
                reloadLabel: strings.liveness_unavailable_reload,
                error: error
            });
        } else {
            renderErrorAlert(
                resolvedConfig,
                strings.liveness_unavailable_message
            );
        }
        if (continueButton) {
            continueButton.disabled = true;
        }
        // eslint-disable-next-line no-console
        console.error('[EthicLens] Tab-2 liveness failed closed', error);
    }

    /** @returns {boolean} Whether the SDK exposes the Tab-2 liveness API. */
    function hasTab2LivenessCapabilities() {
        return Boolean(
            Tab2LivenessAdapter
            && typeof Tab2LivenessAdapter.hasCapabilities === 'function'
            && Tab2LivenessAdapter.hasCapabilities(getTab2LivenessApi())
        );
    }

    /**
     * Report that the student reopened the popup from Tab 1.
     *
     * This is a raw observation from the Continue quiz gesture, not a
     * page-liveness claim: the popup may still be loading its holding
     * document. The SDK decides whether it closes a pending tab2_closed
     * episode.
     *
     * @param {string} [sessionId] - Live session id.
     * @param {string} [tabInstanceId] - Reserved popup instance id.
     * @returns {boolean} True when the SDK accepted the reopen.
     */
    function markTab2Reopened(sessionId, tabInstanceId) {
        if (!tab2LivenessBridge) {
            return false;
        }
        return tab2LivenessBridge.markReopened(sessionId, tabInstanceId);
    }

    /**
     * Storage key for this quiz's popup instance id.
     *
     * @param {Object} config - Plugin configuration.
     * @returns {string} Storage key.
     */
    function tab2InstanceStorageKey(config) {
        return Tab2Instance.storageKey(config && config.quizId || 0);
    }

    /**
     * Read the popup instance id written by the plugin.
     *
     * @param {Window} popup - Quiz popup.
     * @param {Object} config - Plugin configuration.
     * @returns {string} Instance id, or empty.
     */
    function readTab2InstanceId(popup, config) {
        try {
            return String(popup.sessionStorage.getItem(tab2InstanceStorageKey(config)) || '');
        } catch (error) {
            return '';
        }
    }

    /**
     * Write a new popup instance id.
     *
     * @param {Window} popup - Quiz popup.
     * @param {Object} config - Plugin configuration.
     * @param {string} instanceId - Instance id.
     * @returns {boolean} True when written.
     */
    function writeTab2InstanceId(popup, config, instanceId) {
        try {
            popup.sessionStorage.setItem(tab2InstanceStorageKey(config), instanceId);
            return true;
        } catch (error) {
            return false;
        }
    }

    /**
     * Create a new popup instance id.
     *
     * @returns {string} Instance id.
     */
    function newTab2InstanceId() {
        try {
            return uuid.safeRandomUUID();
        } catch (error) {
            return 'tab-' + Date.now() + '-' + Math.random().toString(16).slice(2);
        }
    }

    /**
     * Start the SDK liveness observer for a reserved popup.
     *
     * @param {Window} popup - Quiz popup.
     * @param {Object} config - Plugin configuration.
     * @param {string} expectedTabInstanceId - Popup instance id.
     * @returns {boolean} True when liveness is attached for this popup.
     */
    function attachTab2Liveness(popup, config, expectedTabInstanceId) {
        if (!popup || popup.closed || tab2LivenessFailed) {
            return false;
        }
        if (tab2LivenessStartedPopup === popup) {
            return true;
        }
        if (!tab2LivenessSessionId || !hasTab2LivenessCapabilities()
            || !expectedTabInstanceId) {
            failClosedTab2Liveness(
                config,
                new Error('Tab-2 liveness capabilities or popup identity unavailable')
            );
            return false;
        }
        tab2LivenessConfig = config;
        var started = Tab2LivenessAdapter.startTab2LivenessSafely({
            api: getTab2LivenessApi(),
            panel: document.getElementById('ethiclens-active-session'),
            continueButton: document.getElementById('pa-continue-btn'),
            channel: window._ethicLensChannel || null,
            title: config && config.str && config.str.liveness_unavailable_title,
            message: config && config.str && config.str.liveness_unavailable_message,
            reloadLabel: config && config.str && config.str.liveness_unavailable_reload,
            observerOptions: {
                popup: popup,
                quizId: config.quizId,
                sessionId: tab2LivenessSessionId,
                scopeMode: 'strict',
                expectedTabInstanceId: expectedTabInstanceId,
                initialOverlayFailed: tab2AdapterState.overlayFailed,
                onStateChange: function(state) {
                    applyTab2AdapterState(
                        state,
                        tab2AdapterState.overlayReady,
                        tab2AdapterState.overlayFailed
                    );
                },
                onError: function(error) {
                    failClosedTab2Liveness(config, error);
                }
            }
        });
        if (!started) {
            failClosedTab2Liveness(
                config,
                new Error('Tab-2 liveness observer failed to start')
            );
            return false;
        }
        tab2LivenessStartedPopup = popup;
        tab2LivenessExpectedInstanceId = expectedTabInstanceId;
        return true;
    }

    /**
     * Reserve or reuse the named quiz popup inside a user gesture.
     *
     * Must be called synchronously from the click handler, before any `await`,
     * promise or AudioContext work: Safari only allows `window.open()` while the
     * gesture is still on the stack. Reusing a fixed name and feature string
     * means a second call returns the same window instead of opening another.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @returns {{popup: Window|null, created: boolean, loaded: boolean, blocked: boolean,
     *          tabInstanceId: string, recoverable: boolean, crossOriginReset: boolean}}
     *          Reservation result; `blocked` is true when the browser refused it.
     *          `recoverable` is true when a loaded popup must be re-navigated.
     *          `crossOriginReset` is true when a cross-origin popup was re-homed
     *          on the holding page and must be finalized after ready.
     */
    function reserveQuizPopup(config) {
        if (tab2LivenessFailed || !hasTab2LivenessCapabilities()) {
            failClosedTab2Liveness(
                config,
                new Error('Tab-2 liveness capabilities are unavailable')
            );
            return {popup: null, created: false, loaded: false, blocked: true, recoverable: false, crossOriginReset: false};
        }
        // Prefer the handle we already own: repeated clicks then never call
        // window.open() again (some browsers create a second window when the
        // feature string differs from the original open).
        var popup = quizPopupWindow && !quizPopupWindow.closed ? quizPopupWindow : null;
        var createdPopup = !popup;

        if (!popup) {
            try {
                popup = window.open('', QUIZ_POPUP_NAME, buildPopupOptions(config));
            } catch (openErr) {
                popup = null;
            }
        }

        if (!popup || popup.closed) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens] Quiz popup was blocked by the browser');
            return {popup: null, created: false, loaded: false, blocked: true, recoverable: false, crossOriginReset: false};
        }

        var loaded = isQuizPopupLoaded(popup);
        // A loaded popup on a non-quiz page (e.g. the Moodle login after the
        // session expired) must be re-navigated, not brought to the front.
        var recoverable = loaded && isQuizPopupRecoverable(popup);
        // A cross-origin recoverable popup (typically an SSO/IdP login page)
        // cannot be inspected or tagged through sessionStorage. Re-home the
        // existing window on a static same-origin holding page (no close +
        // window.open, which Safari blocks) and finalize its identity at ready.
        if (recoverable && !canAccessPopupSessionStorage(popup)) {
            if (!rehomeCrossOriginQuizPopup(popup, config)) {
                // Close the unidentifiable popup so the banner retry can open a
                // clean window on the next gesture.
                try {
                    popup.close();
                } catch (closeError) {
                    // It may already be closed.
                }
                if (quizPopupWindow === popup) {
                    quizPopupWindow = null;
                }
                // eslint-disable-next-line no-console
                console.warn('[EthicLens] Quiz popup was blocked by the browser');
                return {popup: null, created: false, loaded: false, blocked: true, recoverable: false, crossOriginReset: false};
            }
            quizPopupWindow = popup;
            return {
                popup: popup,
                created: true,
                loaded: false,
                blocked: false,
                recoverable: false,
                tabInstanceId: '',
                crossOriginReset: true
            };
        }
        var holding = !loaded || isQuizPopupHolding(popup);
        var isNewPopup = createdPopup && !loaded && !isQuizPopupHolding(popup);
        var instanceDecision = Tab2Instance.resolve(
            readTab2InstanceId(popup, config),
            isNewPopup,
            newTab2InstanceId
        );
        var instanceId = instanceDecision.id;
        if (instanceDecision.write && !writeTab2InstanceId(popup, config, instanceId)) {
            failClosedTab2Liveness(
                config,
                new Error('Could not persist the Tab-2 popup identity')
            );
            try {
                popup.close();
            } catch (closeError) {
                // The popup may already be closed or inaccessible.
            }
            return {popup: null, created: false, loaded: false, blocked: true, recoverable: false, crossOriginReset: false};
        }
        if (!loaded) {
            writeQuizPopupHoldingPage(popup, config);
            tab2PendingFocusGraceAt = Date.now();
        } else if (!holding) {
            holdingObservationRequested = false;
        }
        quizPopupWindow = popup;
        // Bring the freshly created popup to the front now, while the click's
        // activation (if any) is still available; Firefox may otherwise leave
        // it behind Tab 1 until the later navigation. A recoverable page (e.g.
        // the Moodle login after an expired session) stays in the background
        // and is navigated to the quiz once the ready step completes.
        if (!recoverable) {
            focusQuizPopup(popup);
        }
        if (!attachTab2Liveness(popup, config, instanceId)) {
            if (quizPopupWindow === popup) {
                quizPopupWindow = null;
            }
            try {
                popup.close();
            } catch (closeErr) {
                // The popup may already be closed or inaccessible.
            }
            return {popup: null, created: false, loaded: false, blocked: true, recoverable: false, crossOriginReset: false};
        }
        if (holding) {
            // Every local holding is observed, including the preflight
            // reservation and the automatic post-ready open. The arm callback
            // may not exist yet during preflight; setupBroadcastChannel()
            // retries from the stored flag and initial geometry.
            holdingObservationRequested = true;
            startTab1HoldingObserver(popup);
        }

        return {
            popup: popup,
            created: !loaded,
            loaded: loaded,
            blocked: false,
            tabInstanceId: instanceId,
            recoverable: recoverable,
            crossOriginReset: false
        };
    }

    /**
     * Recover a lost named popup without navigating it.
     *
     * Only call this from an explicit user gesture, and only when the
     * Continue quiz reopen path is unavailable. It calls window.open() to
     * probe the named window, so using it before continueQuiz() consumes the
     * gesture's single popup allowance and makes the real open get blocked.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @returns {Window|null} Existing/recovered popup handle, or null.
     */
    function recoverQuizPopupReference(config) {
        if (quizPopupWindow && !quizPopupWindow.closed) {
            return quizPopupWindow;
        }
        var popup = null;
        try {
            popup = window.open('', QUIZ_POPUP_NAME, buildPopupOptions(config));
        } catch (error) {
            popup = null;
        }
        if (!popup || popup.closed) {
            quizPopupWindow = null;
            return null;
        }
        // A new named window is created as about:blank. Do not adopt it:
        // closing it avoids leaving an empty regression window, then the
        // existing Continue quiz path owns the real fallback.
        if (!isQuizPopupLoaded(popup)) {
            try {
                popup.close();
            } catch (closeErr) {
                // It was already closed or cannot be closed by script.
            }
            quizPopupWindow = null;
            return null;
        }
        quizPopupWindow = popup;
        tab2PendingFocusGraceAt = Date.now();
        return popup;
    }

    /**
     * Focus a reserved or live quiz popup.
     *
     * @param {Window|null} popup - Popup handle
     * @returns {boolean} True when focus was attempted
     */
    function focusQuizPopup(popup) {
        if (!popup || popup.closed) {
            return false;
        }

        var refocus = function() {
            if (!popup || popup.closed) {
                return;
            }
            try {
                popup.focus();
            } catch (refocusErr) {
                // Focus is best-effort; the popup still exists.
            }
        };

        try {
            popup.focus();
        } catch (focusErr) {
            // Some browsers reject focus outside a gesture; retry on a tick.
        }
        // Firefox can drop the first focus request while the new document is
        // being created. Re-assert it once the current task has finished.
        window.setTimeout(refocus, 0);
        return true;
    }

    /**
     * Navigate the reserved or existing popup to the start-attempt URL.
     *
     * Navigating an already-open window is not subject to the popup blocker, so
     * this is safe even after an async ready/probe step.
     *
     * @param {Window|null} popup - Popup handle
     * @param {Object} config - Configuration from PHP plugin
     * @returns {boolean} True when navigation was requested
     */
    function navigateQuizPopup(popup, config) {
        if (!popup || popup.closed) {
            return false;
        }
        try {
            // Keep the holding observer armed across the navigation request:
            // "Opening your exam" stays visible while startattempt is loading,
            // which is exactly the window the teacher must be able to see. The
            // observer is finalized when Tab 2 (or its overlay) reaches the
            // real attempt page, or when the popup is closed/cleaned up.
            //
            // A reused/loaded popup (Tab 2 survived a Tab-1 reload) has no
            // local holding page, so arm the early recovery observer here,
            // before the attempt page loads, instead of waiting for
            // `tab2_ready`.
            if (!holdingObservationRequested) {
                armEarlyFocusObserver(popup);
            }
            popup.location.href = config.startAttemptUrl;
            focusQuizPopup(popup);
            // Firefox may lose focus while the attempt page replaces the
            // holding document; re-assert it after the navigation starts.
            window.setTimeout(function() {
                focusQuizPopup(popup);
            }, 400);
            return true;
        } catch (navErr) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens] Failed to navigate the quiz popup:', navErr);
            return false;
        }
    }

    /**
     * Ensure the visible blocked-popup banner exists.
     *
     * Safari only shows a subtle toolbar notice when it blocks a popup, which
     * students miss. This banner is the explicit fallback: it explains how to
     * allow popups for the site and offers a retry button that runs inside a
     * real user gesture (the only path Safari accepts).
     *
     * @param {Object} config - Configuration from PHP plugin
     * @returns {HTMLElement} Banner element
     */
    function ensureQuizPopupBlockedBanner(config) {
        var existing = document.getElementById('ethiclens-popup-blocked-banner');
        if (existing) {
            return existing;
        }

        var parent = document.getElementById('ethiclens-active-session') ||
            document.getElementById('ethiclens-setup-panel') ||
            document.body;
        if (!parent) {
            return null;
        }

        var banner = document.createElement('div');
        banner.id = 'ethiclens-popup-blocked-banner';
        banner.className = 'alert alert-warning mt-2';
        banner.setAttribute('role', 'alert');
        banner.style.marginTop = '0.75rem';

        var title = document.createElement('strong');
        title.textContent = popupString(
            config,
            'popup_blocked_title'
        );
        banner.appendChild(title);

        var message = document.createElement('div');
        message.textContent = popupString(
            config,
            'popup_blocked_message'
        );
        message.style.marginTop = '0.25rem';
        banner.appendChild(message);

        var retry = document.createElement('button');
        retry.id = 'ethiclens-popup-retry-btn';
        retry.type = 'button';
        retry.className = 'btn btn-primary btn-sm mt-2';
        retry.textContent = popupString(config, 'popup_blocked_retry');
        retry.addEventListener('click', function() {
            if (typeof quizPopupRetry === 'function') {
                // Runs synchronously inside this click, so Safari allows the
                // window.open() performed by reserveQuizPopup().
                quizPopupRetry();
            }
        });
        banner.appendChild(retry);

        parent.appendChild(banner);
        return banner;
    }

    /**
     * Show the blocked-popup banner.
     *
     * @param {Object} config - Configuration from PHP plugin
     */
    function showQuizPopupBlockedBanner(config) {
        var banner = ensureQuizPopupBlockedBanner(config);
        if (banner) {
            banner.style.display = '';
        }
    }

    /**
     * Hide the blocked-popup banner after a successful open/focus.
     */
    function hideQuizPopupBlockedBanner() {
        var banner = document.getElementById('ethiclens-popup-blocked-banner');
        if (banner && banner.parentNode) {
            banner.parentNode.removeChild(banner);
        }
    }

    /** Duration of the one-shot Continue quiz attention cue (ms). */
    var CONTINUE_QUIZ_ATTENTION_MS = 2600;

    /** Delay before checking whether the popup stayed in the background. */
    var CONTINUE_QUIZ_ATTENTION_DELAY_MS = 1500;

    /** Close a preflight holding popup if onReady never consumes it (5 min). */
    var PREFLIGHT_POPUP_CLEANUP_MS = 300000;

    /** CSS class that starts the one-shot Continue quiz attention cue. */
    var CONTINUE_QUIZ_ATTENTION_CLASS = 'ethiclens-continue-quiz-attention';

    /**
     * Draw attention to the plugin-owned "Continue quiz" button.
     *
     * The quiz popup auto-open is best-effort, so this visual cue is the
     * fallback when the exam tab stays in the background (notably Firefox/X11).
     * It never moves focus and is removed when the student clicks the button.
     *
     * @param {HTMLButtonElement|null} [button] - Button to pulse
     */
    function pulseContinueQuizButton(button) {
        var btn = button || document.getElementById('pa-continue-btn');
        if (!btn || btn.disabled) {
            return;
        }

        // Restart the one-shot animation even if a previous pulse is running.
        btn.classList.remove(CONTINUE_QUIZ_ATTENTION_CLASS);
        btn.getBoundingClientRect();
        btn.classList.add(CONTINUE_QUIZ_ATTENTION_CLASS);

        var clear = function() {
            btn.classList.remove(CONTINUE_QUIZ_ATTENTION_CLASS);
            btn.removeEventListener('click', clear);
        };
        btn.addEventListener('click', clear);
        window.setTimeout(clear, CONTINUE_QUIZ_ATTENTION_MS);
    }

    /**
     * Pulse the Continue quiz button after a popup open when Tab 1 still has
     * focus. A foreground popup takes focus away from Tab 1, so the check is a
     * reliable "the quiz tab stayed in the background" signal.
     */
    function scheduleContinueQuizAttention() {
        if (continueQuizAttentionTimer !== null) {
            window.clearTimeout(continueQuizAttentionTimer);
        }
        continueQuizAttentionTimer = window.setTimeout(function() {
            continueQuizAttentionTimer = null;
            if (!document.hasFocus()) {
                return;
            }
            var popup = quizPopupWindow;
            if (!popup || popup.closed) {
                return;
            }
            pulseContinueQuizButton();
        }, CONTINUE_QUIZ_ATTENTION_DELAY_MS);
    }

    /**
     * Close a reserved holding window after the ready step fails.
     *
     * Only closes a window this flow created (`created`), never a live Tab 2
     * that was merely reused.
     *
     * @param {Object|null} reserved - Reservation returned by reserveQuizPopup()
     */
    function closeReservedQuizPopup(reserved) {
        if (!reserved || !reserved.created || !reserved.popup || reserved.popup.closed) {
            return;
        }
        holdingObservationRequested = false;
        if (typeof tab1HoldingObserverFinalize === 'function') {
            tab1HoldingObserverFinalize(false);
        }
        try {
            reserved.popup.close();
        } catch (closeErr) {
            // The student may have closed it already; nothing to do.
        }
        if (quizPopupWindow === reserved.popup) {
            quizPopupWindow = null;
        }
    }

    /**
     * Clear the safety timer for an unconsumed preflight reservation.
     */
    function clearPreflightReservationTimer() {
        if (preflightReservationTimer !== null) {
            window.clearTimeout(preflightReservationTimer);
            preflightReservationTimer = null;
        }
    }

    /**
     * Close a preflight holding popup that onReady never consumed.
     */
    function closePreflightReservation() {
        clearPreflightReservationTimer();
        closeReservedQuizPopup(preflightReservedPopup);
        preflightReservedPopup = null;
    }

    /**
     * Ask whether the *current* session's Tab 2 is already alive.
     *
     * A stale popup from a previous attempt answers the probe with its own
     * (different) session id; that must not count as alive, otherwise Tab 1
     * would focus the wrong tab and never open the current session's popup.
     *
     * @param {BroadcastChannel|null} channel - Current quiz channel
     * @param {string} sessionId - Current session identity (block id)
     * @returns {Promise<string>} 'alive' | 'stale' | 'unknown'
     */
    function probeTab2Alive(channel, sessionId) {
        if (!channel) {
            return Promise.resolve('unknown');
        }

        return new Promise(function(resolve) {
            var probeId = String(Date.now()) + '-' + String(Math.floor(Math.random() * 1000000));
            var timeoutMs = 1000;

            var timer = window.setTimeout(function() {
                if (pendingTab2Probe && pendingTab2Probe.probeId === probeId) {
                    pendingTab2Probe = null;
                    resolve('unknown');
                }
            }, timeoutMs);

            pendingTab2Probe = {
                probeId: probeId,
                sessionId: String(sessionId || ''),
                resolve: resolve,
                timer: timer
            };

            try {
                channel.postMessage({
                    type: 'tab2_probe',
                    probeId: probeId,
                    timestamp: Date.now()
                });
            } catch (err) {
                window.clearTimeout(timer);
                pendingTab2Probe = null;
                resolve('unknown');
            }
        });
    }

    /**
     * Open the quiz popup for the current session, choosing resume vs new.
     *
     * When the student has **no open attempt** (server-authoritative, from the
     * ready response) the popup must be navigated to the start-attempt URL to
     * create a fresh one. Probing instead would be wrong: a stale popup from the
     * finished attempt can answer `tab2_alive` with the current session id (the
     * monitor adopts the new block), so it would be focused and the student
     * would be left on the finished attempt page — whose next navigation throws
     * `attemptalreadyclosed`. This is the multi-attempt / proctor-expel case.
     *
     * With an open attempt (first attempt after preflight has no attempt yet,
     * but a Tab-1 reload mid-attempt does) the probe decides: focus a live
     * popup, or open one. See lesson #29 (block cap / duplicate resume in place).
     *
     * A popup parked on a non-quiz page (typically the Moodle login after the
     * session expired overnight) is always re-navigated to the start-attempt
     * URL, mirroring Moodle's own `openpopup()` behaviour. Only a popup that is
     * positively on a live quiz surface (attempt/summary/review) is focused,
     * because reloading that would tear down a live attempt.
     *
     * `reserved` is the popup handle obtained synchronously in the triggering
     * click (Safari popup-blocker safe). Auto-open paths pass `null`; in that
     * case the window is reserved after the probe, which browsers may block —
     * that is what the visible banner fallback is for.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @param {BroadcastChannel|null} channel - Current quiz channel
     * @param {string} sessionId - Current session identity (block id)
     * @param {boolean} hasOpenAttempt - Whether the user has an unfinished attempt
     * @param {Object|null} [reserved] - Reservation returned by reserveQuizPopup()
     */
    function openQuizPopupForSession(config, channel, sessionId, hasOpenAttempt, reserved) {
        if (tab2LivenessFailed) {
            closeReservedQuizPopup(reserved);
            return;
        }
        if (quizPopupOpenInFlight) {
            // A second click reuses the same named window; let the running flow
            // finish so we never queue a duplicate open.
            return;
        }

        quizPopupOpenInFlight = true;

        var finish = function() {
            quizPopupOpenInFlight = false;
        };

        var reservation = function() {
            return reserved || reserveQuizPopup(config);
        };

        var openFreshOrFocusLaunched = function(current, force) {
            if (!current || !current.popup || current.popup.closed) {
                finish();
                showQuizPopupBlockedBanner(config);
                return;
            }

            var sameSession = quizPopupLaunchedSessionId === String(sessionId || '');
            if (!force && sameSession && !current.created) {
                // Already launched for this session: focus instead of reloading
                // the attempt on a repeated "Continue quiz" click.
                if (focusQuizPopup(current.popup)) {
                    hideQuizPopupBlockedBanner();
                } else {
                    showQuizPopupBlockedBanner(config);
                }
                finish();
                return;
            }

            if (!current.tabInstanceId
                || !attachTab2Liveness(current.popup, config, current.tabInstanceId)) {
                closeReservedQuizPopup(current);
                finish();
                return;
            }
            if (navigateQuizPopup(current.popup, config)) {
                quizPopupLaunchedSessionId = String(sessionId || '');
                hideQuizPopupBlockedBanner();
            } else {
                showQuizPopupBlockedBanner(config);
            }
            finish();
        };

        // Complete a cross-origin re-home: once the static holding page is
        // same-origin, write the popup identity, paint the localized holding
        // and navigate to the quiz. Retries briefly because the navigation may
        // still be committing when the ready step runs.
        var finalizeCrossOriginReset = function(current, attempt) {
            var tries = typeof attempt === 'number' ? attempt : 0;
            if (!current || !current.popup || current.popup.closed) {
                finish();
                showQuizPopupBlockedBanner(config);
                return;
            }
            if (canAccessPopupSessionStorage(current.popup)) {
                var instanceId = newTab2InstanceId();
                if (!writeTab2InstanceId(current.popup, config, instanceId)) {
                    // Close the re-homed popup so the retry banner can open a
                    // clean window on the next gesture.
                    try {
                        current.popup.close();
                    } catch (closeError) {
                        // It may already be closed.
                    }
                    if (quizPopupWindow === current.popup) {
                        quizPopupWindow = null;
                    }
                    finish();
                    showQuizPopupBlockedBanner(config);
                    return;
                }
                writeQuizPopupHoldingPage(current.popup, config);
                quizPopupWindow = current.popup;
                openFreshOrFocusLaunched({
                    popup: current.popup,
                    created: true,
                    loaded: false,
                    blocked: false,
                    recoverable: false,
                    crossOriginReset: false,
                    tabInstanceId: instanceId
                }, true);
                return;
            }
            if (tries >= 20) {
                // ~2 s. Give up to the visible banner rather than leaving the
                // student on a popup we cannot identify.
                try {
                    current.popup.close();
                } catch (closeError) {
                    // It may already be closed.
                }
                if (quizPopupWindow === current.popup) {
                    quizPopupWindow = null;
                }
                finish();
                showQuizPopupBlockedBanner(config);
                return;
            }
            window.setTimeout(function() {
                finalizeCrossOriginReset(current, tries + 1);
            }, 100);
        };

        // A cross-origin popup was re-homed during the preflight click. Finish
        // it now that the ready flag is persisted (startattempt.php will be
        // allowed and redirect to the open attempt).
        if (reserved && reserved.crossOriginReset) {
            // eslint-disable-next-line no-console
            console.log('[EthicLens] Cross-origin Tab 2 — finalizing identity');
            finalizeCrossOriginReset(reserved, 0);
            return;
        }

        // A popup reserved by the preflight click may already be parked on a
        // non-quiz page (typically the Moodle login after an expired session).
        // Recover it immediately instead of waiting for the probe to time out;
        // Moodle's own openpopup() always re-navigates the named window.
        if (reserved && reserved.popup && !reserved.popup.closed
            && isQuizPopupRecoverable(reserved.popup)) {
            // eslint-disable-next-line no-console
            console.log('[EthicLens] Recoverable Tab 2 — navigating to the quiz');
            openFreshOrFocusLaunched(reserved, true);
            return;
        }

        if (!hasOpenAttempt) {
            // eslint-disable-next-line no-console
            console.log('[EthicLens] No open attempt — opening start-attempt popup');
            var fresh = reservation();
            if (fresh && fresh.crossOriginReset) {
                finalizeCrossOriginReset(fresh, 0);
                return;
            }
            openFreshOrFocusLaunched(
                fresh,
                isQuizPopupRecoverable(fresh && fresh.popup)
            );
            return;
        }

        probeTab2Alive(channel, sessionId).then(function(status) {
            var current = reservation();
            if (!current || !current.popup || current.popup.closed) {
                finish();
                showQuizPopupBlockedBanner(config);
                return;
            }

            // A cross-origin popup re-homed during the probe is finalized after
            // the ready step, never focused as if it were a live quiz page.
            if (current.crossOriginReset) {
                // eslint-disable-next-line no-console
                console.log('[EthicLens] Cross-origin Tab 2 — finalizing identity');
                finalizeCrossOriginReset(current, 0);
                return;
            }

            // The popup may have changed while the probe ran (e.g. a reload
            // landed on the login page). Re-evaluate before trusting `status`.
            if (isQuizPopupRecoverable(current.popup)) {
                // eslint-disable-next-line no-console
                console.log('[EthicLens] Recoverable Tab 2 — navigating to the quiz');
                openFreshOrFocusLaunched(current, true);
                return;
            }

            if (status === 'alive') {
                // eslint-disable-next-line no-console
                console.log('[EthicLens] Tab 2 already alive — focusing existing popup');
                if (focusQuizPopup(current.popup)) {
                    hideQuizPopupBlockedBanner();
                } else {
                    showQuizPopupBlockedBanner(config);
                }
                finish();
                return;
            }

            if (status === 'stale') {
                // eslint-disable-next-line no-console
                console.log('[EthicLens] Stale Tab 2 — navigating current session popup');
                openFreshOrFocusLaunched(current);
                return;
            }

            // Inconclusive (timeout): never reload a popup that already has a
            // page; only navigate a blank reservation. Recoverable pages were
            // navigated above, so a loaded popup here is a live quiz surface.
            // eslint-disable-next-line no-console
            console.log('[EthicLens] Tab 2 probe inconclusive — focusing loaded popup if present');
            if (!current.created) {
                if (focusQuizPopup(current.popup)) {
                    hideQuizPopupBlockedBanner();
                } else {
                    showQuizPopupBlockedBanner(config);
                }
                finish();
                return;
            }
            openFreshOrFocusLaunched(current);
        }).catch(function(probeErr) {
            // eslint-disable-next-line no-console
            console.warn('[EthicLens] Tab 2 probe failed:', probeErr);
            finish();
            showQuizPopupBlockedBanner(config);
        });
    }

    // =========================================================================
    // BroadcastChannel setup.
    // =========================================================================

    /**
     * Run and clear the active Tab-2 presence cleanup callback.
     */
    function clearTab2PresenceCleanup() {
        if (!tab2PresenceCleanup) {
            return;
        }
        tab2PresenceCleanup();
        tab2PresenceCleanup = null;
    }

    /**
     * Set up BroadcastChannel for Tab 1 ↔ Tab 2 communication.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @param {Object} sessionData - Session data from startSession()
     * @param {Object} sessionScope - Live session scope (mode/maxDuration/demoExpiresAt)
     * @returns {BroadcastChannel|null} The channel, or null if not supported
     */
    function setupBroadcastChannel(config, sessionData, sessionScope) {
        try {
            clearTab2PresenceCleanup();
            // Defense in depth: a new channel always starts with the finished
            // guard clear, even if startSDKInit() was bypassed by a retry.
            tab2SessionFinished = false;
            var channel = new BroadcastChannel('ethiclens-quiz-' + config.quizId);
            /**
             * Whether Tab 2 reported that its overlay never initialized.
             *
             * Set from the `tab2_overlay_state` message (monitor.js). Used to
             * annotate the single terminal `tab2_closed` alert with
             * `cause=overlay_failed`. The recovered alert is owned by monitor.js.
             * See ADR-0022.
             */

            /**
             * Whether a liveness message belongs to the current session.
             *
             * Tab 2 tags `tab2_presence`/`tab2_unloading`/`tab2_navigating_away`
             * with its block id. A message from a previous block (e.g. the
             * plugin navigating a stale popup to the new session) must not count
             * as this session's presence/close. Untagged senders are accepted
             * for compatibility.
             *
             * @param {string} [sessionId] - Sender block id.
             * @returns {boolean} True when the message is for the live session.
             */
            var isCurrentSession = function(sessionId) {
                if (!sessionId || !sessionScope.sessionId) {
                    return true;
                }
                return String(sessionId) === String(sessionScope.sessionId);
            };

            /**
             * Whether a message comes from the active popup instance.
             *
             * @param {string} [tabInstanceId] - Sender popup instance id.
             * @returns {boolean} True only for the active instance.
             */
            var isCurrentTabInstance = function(tabInstanceId) {
                return Boolean(
                    tab2LivenessExpectedInstanceId
                    && tabInstanceId
                    && String(tabInstanceId) === String(tab2LivenessExpectedInstanceId)
                );
            };

            /**
             * Strict scope check for terminal messages.
             *
             * Unlike liveness messages, quiz_finished must never be accepted
             * without a block id: an untagged or stale review tab could
             * otherwise end the live session. Missing scope is fail-closed.
             *
             * @param {string} [sessionId] - Sender block id.
             * @returns {boolean} True only for the live session.
             */
            var isCurrentSessionScoped = function(sessionId) {
                if (!sessionId || !sessionScope.sessionId) {
                    return false;
                }
                return String(sessionId) === String(sessionScope.sessionId);
            };

            tab2LivenessBridge = Tab2LivenessBridge.create({
                now: function() {
                    return Date.now();
                },
                isCurrentSession: isCurrentSession,
                notify: function(event) {
                    var api = getTab2LivenessApi();
                    if (api && typeof api.notifyTab2Liveness === 'function') {
                        return api.notifyTab2Liveness(event) === true;
                    }
                    return false;
                }
            });

            /** @returns {Object|null} SDK Tab-1 observer API when available. */
            var getTab1ObserverApi = function() {
                return getSdkTab1ObserverApi();
            };

            /**
             * Build the SDK observer options and consume the pending focus grace.
             *
             * @param {string} pageId - Tab-2 page id.
             * @param {string} mode - holding|attempt|unknown.
             * @param {Window} popup - Quiz popup.
             * @returns {Object} Options for startTab1Observer.
             */
            var buildTab1ObserverOptions = function(pageId, mode, popup) {
                var sessionId = String(sessionScope.sessionId || '');
                if (!sessionId) {
                    // eslint-disable-next-line no-console
                    console.warn('[EthicLens] Tab-1 observer not started: missing sessionId');
                    return null;
                }
                var options = {
                    popup: popup || quizPopupWindow,
                    pageId: pageId ? String(pageId) : '',
                    sessionId: sessionId,
                    mode: mode,
                    // Emit an early focus recovery from Tab 1 while Tab 2 is
                    // loading, before the Tab-2 overlay SDK initializes. The
                    // agent only publishes it if it had an open episode.
                    initialFocusRecovery: true,
                    quizId: config.quizId,
                    requireFullScreen: config.requireFullScreen === true
                };
                if (tab2PendingFocusGraceAt) {
                    options.popupOpenedAt = tab2PendingFocusGraceAt;
                    tab2PendingFocusGraceAt = 0;
                } else {
                    // Grace belongs to the opening/recovery of a popup, not
                    // to every page arm after navigation.
                    options.graceMs = 0;
                }
                return options;
            };

            /**
             * Stop the SDK Tab-1 observer.
             *
             * @param {string} [reason] - Diagnostic reason.
             * @param {boolean} [resetForNavigation] - Reset the reducer for navigation.
             */
            var stopTab1FocusObserver = function(reason, resetForNavigation) {
                var api = getTab1ObserverApi();
                if (!api) {
                    return;
                }
                if (reason) {
                    // eslint-disable-next-line no-console
                    console.log('[EthicLens] Tab-1 focus observer stop:', reason, !!resetForNavigation);
                }
                if (resetForNavigation) {
                    api.notifyTab1Observer({type: 'navigation'});
                } else {
                    api.stopTab1Observer();
                }
            };

            /**
             * Start the SDK Tab-1 observer for a real attempt page.
             *
             * @param {string} pageId - Tab-2 page id.
             */
            var startTab1FocusObserver = function(pageId) {
                if (
                    !proctoringActive
                    || tab2SessionFinished
                    || tab2AdapterState.overlayReady
                    || !pageId
                    || !quizPopupWindow
                    || quizPopupWindow.closed
                    || !isQuizPopupLoaded(quizPopupWindow)
                ) {
                    return;
                }
                var api = getTab1ObserverApi();
                if (!api) {
                    // eslint-disable-next-line no-console
                    console.error('[EthicLens] Tab-1 observer API unavailable');
                    return;
                }
                var options = buildTab1ObserverOptions(pageId, 'attempt', quizPopupWindow);
                if (!options) {
                    return;
                }
                api.startTab1Observer(options);
                // eslint-disable-next-line no-console
                console.log('[EthicLens] Tab-1 focus observer armed:', pageId);
            };

            /**
             * Start the observer after a presence/ready event when eligible.
             *
             * @param {string} pageId - Current Tab-2 page id.
             */
            var maybeStartTab1FocusObserver = function(pageId) {
                if (proctoringActive && !tab2AdapterState.overlayReady) {
                    startTab1FocusObserver(pageId);
                }
            };

            /**
             * Arm the SDK observer on the explicit Continue quiz holding page.
             *
             * @param {Window} popup - Reserved popup showing the holding page.
             */
            tab1HoldingObserverArm = function(popup) {
                startTab1HoldingObserver(popup);
            };

            /**
             * Flush/stop the SDK holding observer.
             *
             * @param {boolean} flushPending - Whether to flush a pending gesture.
             */
            tab1HoldingObserverFinalize = function(flushPending) {
                var api = getTab1ObserverApi();
                if (api) {
                    if (flushPending) {
                        api.notifyTab1Observer({type: 'navigation'});
                    } else {
                        api.stopTab1Observer();
                    }
                }
                holdingObservationRequested = false;
                // eslint-disable-next-line no-console
                console.log('[EthicLens] Tab-1 holding observer finalized:', {
                    flushPending: !!flushPending
                });
            };

            /**
             * Record the first failed state for the current failure episode.
             *
             * @param {string} sessionId - Sender block id.
             * @param {string} pageId - Sender page id.
             * @param {string} tabInstanceId - Sender popup instance id.
             * @returns {boolean} True when accepted by the SDK scope.
             */
            var markTab2OverlayFailed = function(sessionId, pageId, tabInstanceId) {
                if (!tab2LivenessBridge || !tab2LivenessBridge.notifyOverlayState(
                    sessionId,
                    pageId,
                    true,
                    tabInstanceId
                )) {
                    return false;
                }
                tab2AdapterState.overlayReady = false;
                var api = getTab1ObserverApi();
                if (api) {
                    api.notifyTab1Observer({type: 'overlay_failed'});
                }
                if (tab2AdapterState.overlayFailed) {
                    return true;
                }
                tab2AdapterState.overlayFailed = true;
                applyTab2AdapterState(
                    tab2AdapterState.liveness,
                    tab2AdapterState.overlayReady,
                    tab2AdapterState.overlayFailed
                );
                maybeStartTab1FocusObserver(pageId);
                return true;
            };

            /**
             * Mark the overlay ready and hand control to the SDK observer.
             *
             * @param {string} sessionId - Sender block id.
             * @param {string} pageId - Sender page id.
             * @param {string} tabInstanceId - Sender popup instance id.
             * @returns {boolean} True when accepted by the SDK scope.
             */
            var markTab2OverlayReady = function(sessionId, pageId, tabInstanceId) {
                if (!tab2LivenessBridge || !tab2LivenessBridge.notifyOverlayState(
                    sessionId,
                    pageId,
                    false,
                    tabInstanceId
                )) {
                    return false;
                }
                tab2AdapterState.overlayReady = true;
                tab2PendingFocusGraceAt = 0;
                tab2AdapterState.overlayFailed = false;
                applyTab2AdapterState(
                    tab2AdapterState.liveness,
                    tab2AdapterState.overlayReady,
                    tab2AdapterState.overlayFailed
                );

                var api = getTab1ObserverApi();
                if (api) {
                    api.notifyTab1Observer({
                        type: 'overlay_ready',
                        pageId: pageId
                    });
                }

                return true;
            };

            /**
             * Track latest Tab-2 liveness signal and clear close confirmation.
             *
             * Timestamps are recorded on reception in Tab 1. Tab-2 clocks are
             * never compared across windows.
             *
             * @param {string} [sessionId] - Sender block id (optional).
             * @param {string} [pageId] - Sender page id (optional).
             * @param {boolean} [hidden] - Whether Tab 2 reports itself hidden.
             * @param {boolean} [restored] - True for the first beat after a bfcache restore.
             * @param {string} [tabInstanceId] - Sender popup instance id.
             * @returns {boolean} True when the signal was accepted.
             */
            var markTab2Presence = function(sessionId, pageId, hidden, restored, tabInstanceId) {
                if (!isCurrentSession(sessionId)) {
                    return false;
                }
                if (!tab2LivenessBridge) {
                    return false;
                }
                return tab2LivenessBridge.markPresence(
                    sessionId, pageId, hidden, restored, tabInstanceId
                );
            };

            /**
             * Mark explicit Tab-2 recovery and clear closure latch.
             *
             * @param {string} [sessionId] - Sender block id (optional).
             * @param {string} [pageId] - Sender page id (optional).
             * @param {boolean} [restored] - True for a bfcache-ready signal.
             * @param {string} [tabInstanceId] - Sender popup instance id.
             * @returns {boolean} True when the recovery was accepted.
             */
            var markTab2Recovered = function(sessionId, pageId, restored, tabInstanceId) {
                if (!isCurrentSession(sessionId)) {
                    return false;
                }
                if (!tab2LivenessBridge) {
                    return false;
                }
                return tab2LivenessBridge.markRecovered(
                    sessionId, pageId, restored === true, tabInstanceId
                );
            };

            /**
             * Mark that Tab 2 is intentionally navigating within the quiz flow.
             *
             * @param {string} [sessionId] - Sender block id (optional).
             * @param {string} [pageId] - Sender page id (optional).
             * @param {Object} [snapshot] - Raw Tab-2 geometry/fullscreen snapshot.
             * @param {string} [tabInstanceId] - Sender popup instance id.
             */
            var markTab2SoftNavigation = function(sessionId, pageId, snapshot, tabInstanceId) {
                if (!tab2LivenessBridge) {
                    return;
                }
                tab2LivenessBridge.markSoftNavigation(
                    sessionId, pageId, snapshot, tabInstanceId
                );
            };

            /**
             * Schedule a short confirmation window before emitting `tab2_closed`
             * from explicit unload signals.
             *
             * @param {string} [sessionId] - Sender block id (optional).
             * @param {string} [pageId] - Sender page id (optional).
             * @param {string} [tabInstanceId] - Sender popup instance id.
             */
            var scheduleTab2UnloadingConfirm = function(sessionId, pageId, tabInstanceId) {
                if (!tab2LivenessBridge) {
                    return;
                }
                tab2LivenessBridge.markUnloading(sessionId, pageId, tabInstanceId);
            };

            /**
             * Stop and clear Tab-2 presence watchdog state.
             */
            var cleanupTab2PresenceWatchdog = function() {
                holdingObservationRequested = false;
                stopTab1FocusObserver('cleanup');
                tab1HoldingObserverArm = null;
                tab1HoldingObserverFinalize = null;
                tab2PendingFocusGraceAt = 0;
                tab2AdapterState.overlayFailed = false;
                tab2AdapterState.overlayReady = false;
                if (window.EthicLens && typeof window.EthicLens.stopTab2LivenessObserver === 'function') {
                    try {
                        window.EthicLens.stopTab2LivenessObserver();
                    } catch (stopError) {
                        // Cleanup is best-effort; the module is being torn down.
                    }
                }
                tab2LivenessStartedPopup = null;
                tab2LivenessExpectedInstanceId = '';
                tab2LivenessBridge = null;
                tab2StateSync = null;
            };

            tab2PresenceCleanup = cleanupTab2PresenceWatchdog;

            // Wake listeners are owned by the SDK liveness observer.

            /**
             * Re-send current runtime state and in-memory chat history to Tab 2.
             *
             * Used both when Tab 2 initially connects and when it explicitly asks
             * for a state refresh after Tab 1 reload/reconnect windows.
             */
            var syncTab2State = function() {
                channel.postMessage({
                    type: 'streams_ready',
                    timestamp: Date.now()
                });
                if (window.EthicLens && typeof window.EthicLens.getState === 'function') {
                    channel.postMessage({
                        type: 'connection_state',
                        state: window.EthicLens.getState(),
                        timestamp: Date.now()
                    });
                }
                channel.postMessage({
                    type: 'proctoring_ready',
                    quizId: config.quizId,
                    roomName: sessionData.room_name,
                    sessionId: sessionScope.sessionId || '',
                    timestamp: Date.now()
                });
                // Session scope refresh: an already-open Tab 2 keeps the scope
                // captured when it loaded, so a new session (student repeated
                // the attempt from a reloaded Tab 1 without closing the popup)
                // must re-broadcast the fresh demo/practice window.
                channel.postMessage({
                    type: 'session_scope',
                    mode: sessionScope.mode || '',
                    maxDuration: sessionScope.maxDuration || 0,
                    demoExpiresAt: sessionScope.demoExpiresAt || 0,
                    timestamp: Date.now()
                });
            };

            tab2StateSync = syncTab2State;

            tab1ReloadNoticeHandler = function() {
                if (tab1ReloadNoticeSent) {
                    return;
                }

                tab1ReloadNoticeSent = true;
                try {
                    channel.postMessage({
                        type: 'tab1_reloading',
                        timestamp: Date.now()
                    });
                } catch (err) {
                    // eslint-disable-next-line no-console
                    console.warn('[EthicLens] Failed to notify Tab 2 before reload:', err);
                }
            };

            window.addEventListener('pagehide', tab1ReloadNoticeHandler);

            channel.onmessage = function(event) {
                var msg = event.data;

                // Terminal session state: answer Tab-2 state probes with the
                // retained `session_ended` payload and ignore every other
                // message. The sole broadcast may have raced a still-loading
                // Tab 2, so the probe replay is what stops it from staying on
                // the initial blocking overlay. A new session clears this via
                // resetTerminalSessionEnd() before its channel is rebuilt.
                if (terminalSessionEnd) {
                    replayTerminalToChannel(channel, msg);
                    return;
                }

                if (msg.type === 'tab2_loaded') {
                    // Raw early signal from monitor.js. It is instance-scoped
                    // rather than block-scoped because the block id may not be
                    // known yet; the SDK still owns the recovery decision.
                    if (!isCurrentTabInstance(msg.tabInstanceId)) {
                        return;
                    }
                    if (
                        msg.sessionId
                        && !isCurrentSessionScoped(msg.sessionId)
                    ) {
                        return;
                    }
                    markTab2Recovered(
                        sessionScope.sessionId,
                        msg.pageId,
                        false,
                        msg.tabInstanceId
                    );
                    return;
                }

                if (msg.type === 'tab2_ready') {
                    if (
                        msg.sessionId &&
                        sessionScope.sessionId &&
                        String(msg.sessionId) !== String(sessionScope.sessionId)
                    ) {
                        // A stale Tab 2 from a previous attempt connected: ignore
                        // it so it cannot mark this session active or get synced.
                        // eslint-disable-next-line no-console
                        console.log('[EthicLens] Ignoring stale Tab 2 (session mismatch)');
                        return;
                    }
                    var wasNavigationPending = tab2AdapterState.liveness
                        && tab2AdapterState.liveness.navigationPending;
                    if (!markTab2Recovered(
                        msg.sessionId, msg.pageId, msg.restored, msg.tabInstanceId
                    )) {
                        // eslint-disable-next-line no-console
                        console.log('[EthicLens] Ignoring stale Tab 2 ready:', {
                            pageId: msg.pageId || ''
                        });
                        return;
                    }
                    if (msg.attemptPage) {
                        // Tab 2 reached the real attempt page (not the
                        // start-attempt confirmation): the deferred production
                        // unlock has run, so the session is truly active.
                        proctoringActive = true;
                    }
                    if (msg.overlayState === 'ready') {
                        markTab2OverlayReady(
                            msg.sessionId, msg.pageId, msg.tabInstanceId
                        );
                    } else {
                        tab2AdapterState.overlayReady = false;
                        maybeStartTab1FocusObserver(msg.pageId);
                    }
                    // Tab 2 has connected — re-send critical messages so Tab 2
                    // can initialize the overlay correctly.
                    // eslint-disable-next-line no-console
                    console.log('[EthicLens] Tab 2 ready — re-sending streams_ready and connection_state', {
                        pageId: msg.pageId || '',
                        wasNavigationPending: wasNavigationPending
                    });
                    try {
                        syncTab2State();
                    } catch (err) {
                        // eslint-disable-next-line no-console
                        console.warn('[EthicLens] Failed to re-send messages to Tab 2:', err);
                    }
                } else if (msg.type === 'request_state') {
                    try {
                        syncTab2State();
                    } catch (err) {
                        // eslint-disable-next-line no-console
                        console.warn('[EthicLens] Failed to sync state on request_state:', err);
                    }
                } else if (msg.type === 'tab2_presence') {
                    markTab2Presence(
                        msg.sessionId,
                        msg.pageId,
                        msg.hidden,
                        msg.restored,
                        msg.tabInstanceId
                    );
                } else if (msg.type === 'tab2_overlay_state') {
                    // monitor.js annotation: the overlay never initialized, so a
                    // later (terminal) tab2_closed carries cause=overlay_failed.
                    // Any transition back to ready emits the recovery alert.
                    if (
                        !isCurrentSessionScoped(msg.sessionId)
                        || !isCurrentTabInstance(msg.tabInstanceId)
                    ) {
                        return;
                    }
                    if (msg.failed === true) {
                        markTab2OverlayFailed(
                            msg.sessionId, msg.pageId, msg.tabInstanceId
                        );
                    } else {
                        markTab2OverlayReady(
                            msg.sessionId, msg.pageId, msg.tabInstanceId
                        );
                    }
                } else if (msg.type === 'overlay_ready') {
                    if (
                        !isCurrentSessionScoped(msg.sessionId)
                        || !isCurrentTabInstance(msg.tabInstanceId)
                    ) {
                        return;
                    }
                    markTab2OverlayReady(
                        msg.sessionId, msg.pageId, msg.tabInstanceId
                    );
                } else if (msg.type === 'tab2_geometry_handoff_state') {
                    var expectedGeometryPage = tab2AdapterState.liveness
                        && tab2AdapterState.liveness.pageId;
                    if (
                        !isCurrentSessionScoped(msg.sessionId)
                        || !isCurrentTabInstance(msg.tabInstanceId)
                        || (expectedGeometryPage
                            && msg.pageId
                            && String(msg.pageId) !== String(expectedGeometryPage))
                    ) {
                        return;
                    }
                    var tab1ObserverApi = getTab1ObserverApi();
                    if (tab1ObserverApi) {
                        tab1ObserverApi.notifyTab1Observer({
                            type: 'geometry_handoff_state',
                            pageId: msg.pageId,
                            snapshot: msg.snapshot
                        });
                    }
                } else if (msg.type === 'tab2_navigating_away') {
                    markTab2SoftNavigation(
                        msg.sessionId, msg.pageId, msg.snapshot, msg.tabInstanceId
                    );
                } else if (msg.type === 'quiz_finished') {
                    if (!isCurrentSessionScoped(msg.sessionId)
                        || !isCurrentTabInstance(msg.tabInstanceId)) {
                        // eslint-disable-next-line no-console
                        console.warn('[EthicLens] Ignoring quiz_finished for another or unscoped session');
                        return;
                    }
                    tab2SessionFinished = true;
                    // destroy() does not call onSessionEnd/onCancel, so clear
                    // every Tab-1 recovery path here. Otherwise an in-flight
                    // adjustment could reopen the quiz after submission.
                    quizPopupReopen = null;
                    quizPopupRetry = null;
                    if (continueQuizAttentionTimer !== null) {
                        window.clearTimeout(continueQuizAttentionTimer);
                        continueQuizAttentionTimer = null;
                    }
                    closePreflightReservation();
                    hideQuizPopupBlockedBanner();
                    cleanupTab2PresenceWatchdog();
                    // eslint-disable-next-line no-console
                    console.log('[EthicLens] Quiz finished — destroying SDK');

                    var endedMsg = config.str.session_end_finished;
                    renderInfoAlert(config, endedMsg);

                    // Retain the terminal state so a Tab 2 that was still
                    // loading when this end fired can recover it on its next
                    // state probe (BroadcastChannel does not buffer).
                    retainTerminalSessionEnd(config.quizId, {
                        reason: 'completed',
                        message: endedMsg,
                        sessionId: String(sessionScope.sessionId || ''),
                        timestamp: Date.now()
                    });

                    // Tell Tab 2 before destroying Tab 1. Otherwise its
                    // heartbeat watchdog treats the missing Tab 1 as a
                    // connection failure and shows a misleading "session
                    // interrupted" overlay after a successful submission.
                    if (window._ethicLensChannel) {
                        try {
                            window._ethicLensChannel.postMessage({
                                type: 'session_ended',
                                reason: 'completed',
                                message: endedMsg,
                                timestamp: Date.now()
                            });
                        } catch (broadcastErr) {
                            // eslint-disable-next-line no-console
                            console.warn(
                                '[EthicLens] Failed to broadcast session_ended:',
                                broadcastErr
                            );
                        }
                    }

                    if (window.EthicLens) {
                        window.EthicLens.destroy();
                    }
                    // Keep the channel open as a terminal responder so a Tab 2
                    // that loads/reloads after this point can still recover the
                    // end state. A new session closes it in startSDKInit().
                } else if (msg.type === 'chat_send') {
                    // Tab 2 → Tab 1: relay chat message to proctor via SDK data channel.
                    if (!window.EthicLens || typeof window.EthicLens.sendChat !== 'function') {
                        try {
                            channel.postMessage({
                                type: 'chat_send',
                                id: msg.id,
                                sent: false,
                                error: 'tab1_not_ready',
                                timestamp: Date.now()
                            });
                        } catch (_ignored) {
                            // noop
                        }
                        // eslint-disable-next-line no-console
                        console.warn('[EthicLens] Student chat blocked (tab1 not ready)');
                        return;
                    }

                    try {
                        window.EthicLens.sendChat(msg.content, String(msg.id || ''));
                        channel.postMessage({
                            type: 'chat_send',
                            id: msg.id,
                            sent: true,
                            timestamp: Date.now()
                        });
                        // eslint-disable-next-line no-console
                        console.log('[EthicLens] Relayed chat from Tab 2 to proctor');
                    } catch (err) {
                        try {
                            channel.postMessage({
                                type: 'chat_send',
                                id: msg.id,
                                sent: false,
                                error: String(err && err.message ? err.message : err),
                                timestamp: Date.now()
                            });
                        } catch (_ignored) {
                            // noop
                        }
                        // eslint-disable-next-line no-console
                        console.warn('[EthicLens] Student chat blocked (send failed):', err);
                    }
                } else if (msg.type === 'tab2_alive') {
                    var probe = pendingTab2Probe;
                    var probeMatches = !!(
                        probe &&
                        msg.probeId &&
                        msg.probeId === probe.probeId
                    );
                    var sessionMatches = !probe ||
                        !msg.sessionId ||
                        !probe.sessionId ||
                        String(msg.sessionId) === String(probe.sessionId);

                    if (probeMatches && !sessionMatches) {
                        // Stale Tab 2 answered: not the current session. Resolve
                        // 'stale' so the caller opens/navigates the popup to the
                        // current start-attempt URL.
                        window.clearTimeout(probe.timer);
                        probe.resolve('stale');
                        pendingTab2Probe = null;
                        return;
                    }

                    if (!markTab2Recovered(
                        msg.sessionId, msg.pageId, msg.restored, msg.tabInstanceId
                    )) {
                        // eslint-disable-next-line no-console
                        console.log('[EthicLens] Ignoring stale Tab 2 alive:', msg.pageId);
                        return;
                    }

                    try {
                        // A pre-existing Tab 2 (not reloaded) answered the probe.
                        // Force a fresh state sync now that Tab 1 is back.
                        syncTab2State();
                    } catch (err) {
                        // eslint-disable-next-line no-console
                        console.warn('[EthicLens] Failed to sync state on tab2_alive:', err);
                    }

                    if (probeMatches) {
                        window.clearTimeout(probe.timer);
                        probe.resolve('alive');
                        pendingTab2Probe = null;
                    }
                } else if (msg.type === 'tab2_unloading') {
                    scheduleTab2UnloadingConfirm(
                        msg.sessionId, msg.pageId, msg.tabInstanceId
                    );
                }
            };

            // Register callback for incoming chat from proctor (SDK → Tab 1 → Tab 2).
            if (window.EthicLens && typeof window.EthicLens.onChatReceived === 'function') {
                window.EthicLens.onChatReceived(function(messageId, from, content, timestamp, isBroadcast) {
                    var tab1OwnsChatSound = tryPlayTab1ChatSound();
                    try {
                        channel.postMessage({
                            type: 'chat_receive',
                            id: messageId,
                            from: from,
                            content: content,
                            timestamp: timestamp,
                            isBroadcast: isBroadcast,
                            tab1OwnsChatSound: tab1OwnsChatSound
                        });
                    } catch (err) {
                        // eslint-disable-next-line no-console
                        console.warn('[EthicLens] Failed to forward chat to Tab 2:', err);
                    }

                });
            }

            if (window.EthicLens && typeof window.EthicLens.onPersistStatus === 'function') {
                window.EthicLens.onPersistStatus(function(kind, eventId, status) {
                    if (kind !== 'chat') {
                        return;
                    }
                    try {
                        channel.postMessage({
                            type: 'persist_status',
                            kind: 'chat',
                            id: String(eventId || ''),
                            status: String(status || ''),
                            timestamp: Date.now()
                        });
                    } catch (_err) {
                        // Ignore BroadcastChannel relay failures.
                    }
                });
            }

            // Initial sync after Tab 1 setup completes.
            try {
                syncTab2State();
            } catch (err) {
                // eslint-disable-next-line no-console
                console.warn('[EthicLens] Failed initial Tab 2 sync:', err);
            }

            window._ethicLensChannel = channel;
            if (
                holdingObservationRequested
                && quizPopupWindow
                && !quizPopupWindow.closed
                && isQuizPopupHolding(quizPopupWindow)
            ) {
                tab1HoldingObserverArm(quizPopupWindow);
            }
            return channel;
        } catch (e) {
            clearTab2PresenceCleanup();
            // eslint-disable-next-line no-console
            console.warn('[EthicLens] BroadcastChannel not supported:', e);
            return null;
        }
    }

    // =========================================================================
    // Checkbox validation (Phase 1 — Moodle-owned UI).
    // =========================================================================

    /**
     * Show a validation error on the checkbox.
     *
     * @param {HTMLInputElement} checkbox - The acceptance checkbox
     * @param {Object} config - Configuration from PHP plugin
     */
    function showCheckboxValidation(checkbox, config) {
        checkbox.classList.add('is-invalid');

        // Keep label text in normal color (override Bootstrap's red).
        var label = checkbox.parentElement &&
            checkbox.parentElement.querySelector('label[for="' + checkbox.id + '"]');
        if (label) {
            label.style.color = 'inherit';
        }

        var wrapper = checkbox.closest('.form-check');
        if (!wrapper) {
            return;
        }
        var errorId = 'ethiclens-checkbox-error';
        var errorEl = document.getElementById(errorId);
        if (!errorEl) {
            errorEl = document.createElement('div');
            errorEl.id = errorId;
            errorEl.className = 'invalid-feedback';
            errorEl.style.display = 'block';
            errorEl.textContent = config.str.checkbox_required;
            wrapper.appendChild(errorEl);
        }
    }

    /**
     * Clear the validation error from the checkbox.
     *
     * @param {HTMLInputElement} checkbox - The acceptance checkbox
     */
    function clearCheckboxValidation(checkbox) {
        checkbox.classList.remove('is-invalid');
        var label = checkbox.parentElement &&
            checkbox.parentElement.querySelector('label[for="' + checkbox.id + '"]');
        if (label) {
            label.style.color = '';
        }
        var errorEl = document.getElementById('ethiclens-checkbox-error');
        if (errorEl) {
            errorEl.remove();
        }
    }

    // =========================================================================
    // Start button (Phase 1 → Phase 2 transition).
    // =========================================================================

    /**
     * Enable the "Start setup" button once its click handler is attached.
     *
     * @param {HTMLButtonElement} btn - The start setup button
     */
    function markStartButtonReady(btn) {
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
        btn.removeAttribute('aria-describedby');

        var status = document.getElementById('ethiclens-start-status');
        if (status) {
            status.textContent = '';
        }
    }

    /**
     * Bind the "Start setup" button rendered by rule.php.
     *
     * The button is server-rendered (id `ethiclens-start-setup-btn`) so it is
     * present on the first paint; this module only attaches the click handler.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @returns {HTMLButtonElement|null} The button element, or null if not found
     */
    function bindStartButton(config) {
        var btn = document.getElementById('ethiclens-start-setup-btn');
        if (!btn) {
            // eslint-disable-next-line no-console
            console.error('[EthicLens] Start setup button not found');
            return null;
        }

        if (btn.dataset.ethiclensStartBound === '1') {
            markStartButtonReady(btn);
            return btn;
        }

        var checkbox = document.getElementById(config.checkboxId);
        if (!checkbox) {
            // eslint-disable-next-line no-console
            console.error('[EthicLens] Acceptance checkbox not found');
            return null;
        }

        btn.addEventListener('click', function() {
            // Unlock notification audio while the click's user activation is
            // still valid. Safe even if validation below rejects the start.
            primeNotificationAudioFromGesture();

            if (!checkbox.checked) {
                showCheckboxValidation(checkbox, config);
                return;
            }
            clearCheckboxValidation(checkbox);
            btn.disabled = true;
            btn.textContent = config.str.starting;
            btn.className = 'btn btn-secondary mt-2 mb-2';
            startSDKInit(config);
        });
        btn.dataset.ethiclensStartBound = '1';
        markStartButtonReady(btn);

        return btn;
    }

    /**
     * Reset the "Start setup" button to its initial enabled state.
     *
     * @param {HTMLButtonElement} btn - The start setup button
     * @param {Object} config - Configuration from PHP plugin
     */
    function resetStartButton(btn, config) {
        if (sdkInitStarted) {
            return;
        }
        // Restore visibility too: `hideSetupElements` hides the server-rendered
        // button with an inline `display:none`, so resetting only the label
        // would leave it invisible (the student would have to reload Tab 1).
        btn.style.display = '';
        btn.className = 'btn btn-primary mt-2 mb-2';
        btn.textContent = config.str.start_setup;
        markStartButtonReady(btn);
    }

    /**
     * Reset the Moodle-side preflight state after a cancel or fatal SDK
     * preflight failure.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @param {string} reason - Diagnostic reason
     */
    function resetPreflightAfterAbort(config, reason) {
        // eslint-disable-next-line no-console
        console.log('[EthicLens] Resetting preflight:', reason);
        // Release the reserved preflight license immediately (best-effort).
        // The preflight lease is the safety net if this call fails.
        releasePreflight(config).catch(function() {});
        sdkInitStarted = false;
        quizPopupReopen = null;
        if (continueQuizAttentionTimer !== null) {
            window.clearTimeout(continueQuizAttentionTimer);
            continueQuizAttentionTimer = null;
        }
        closePreflightReservation();
        clearTab2PresenceCleanup();
        var sdkContainer = document.getElementById(config.containerId);
        if (sdkContainer) {
            sdkContainer.style.display = 'none';
        }
        var startBtn = document.getElementById('ethiclens-start-setup-btn');
        if (startBtn) {
            resetStartButton(startBtn, config);
        }
    }

    /**
     * Render a Moodle-side error alert inside the SDK container.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @param {string} message - Error message to display
     */
    function renderErrorAlert(config, message) {
        var errorContainer = document.getElementById(config.containerId);
        if (errorContainer) {
            errorContainer.style.display = '';
            errorContainer.innerHTML =
                '<div class="alert alert-danger mt-2" role="alert">' +
                '<strong>' + config.str.error_proctoring_title + '</strong><br>' +
                message +
                '</div>';
        }
    }

    /**
     * Render an informational alert inside the SDK container.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @param {string} message - Informational message to display
     */
    function renderInfoAlert(config, message) {
        var infoContainer = document.getElementById(config.containerId);
        if (infoContainer) {
            infoContainer.style.display = '';
            infoContainer.innerHTML =
                '<div class="alert alert-info mt-2" role="status">' +
                message +
                '</div>';
        }
    }

    /**
     * Render a neutral "still closing" notice with a Retry button.
     *
     * Used for `REVOCATION_PENDING` at start: a transient, expected condition
     * while the backend settles the previous session's revocation (the student
     * was just expelled at the block cap). The student can retry without
     * reloading (ADR-0019). Built with DOM nodes so the backend-provided
     * message is never injected as HTML.
     *
     * @param {Object} config - Configuration from PHP plugin
     * @param {string} message - Informational message to display
     */
    function renderRetryNotice(config, message) {
        var container = document.getElementById(config.containerId);
        if (!container) {
            return;
        }
        container.style.display = '';
        container.innerHTML = '';

        var alert = document.createElement('div');
        alert.className = 'alert alert-info mt-2';
        alert.setAttribute('role', 'status');

        var text = document.createElement('span');
        text.textContent = message;
        alert.appendChild(text);

        var retryBtn = document.createElement('button');
        retryBtn.type = 'button';
        retryBtn.className = 'btn btn-link p-0 ms-2 align-baseline';
        retryBtn.textContent = config.str.session_setup_retry;
        retryBtn.addEventListener('click', function() {
            container.innerHTML = '';
            container.style.display = 'none';
            startSDKInit(config);
        });
        alert.appendChild(retryBtn);

        container.appendChild(alert);
    }

    // =========================================================================
    // SDK initialization (Phase 2).
    // =========================================================================

    /**
     * Start the SDK initialization process (Phase 2).
     *
     * Loads the SDK, starts a session, and passes control to the SDK.
     * The SDK renders ALL UI inside its container from this point on.
     *
     * @param {Object} config - Configuration from PHP plugin
     */
    function startSDKInit(config) {
        if (sdkInitStarted) {
            return;
        }
        sdkInitStarted = true;
        // A new session must not inherit a previous terminal payload or its
        // responder channel; setupBroadcastChannel() rebuilds a fresh channel.
        resetTerminalSessionEnd();
        proctoringActive = false;
        tab2SessionFinished = false;
        tab2LivenessFailed = false;
        tab2LivenessFailureFinalized = false;
        tab2LivenessFailureError = null;
        tab2LivenessStartedPopup = null;
        tab2AdapterState.liveness = null;
        tab2AdapterState.overlayReady = false;
        tab2AdapterState.overlayFailed = false;
        tab2AdapterLastKey = '';
        holdingObservationRequested = false;
        tab1HoldingObserverArm = null;
        tab1HoldingObserverFinalize = null;

        // ── Browser support pre-check ──
        // This runs before loading the SDK script so we never attempt to
        // parse an ES2020 bundle on an incompatible browser (iOS 12 Safari).
        if (!isBrowserSupported()) {
            renderErrorAlert(
                config,
                config.str.browser_unsupported
            );
            sdkInitStarted = false;
            var startBtn = document.getElementById('ethiclens-start-setup-btn');
            if (startBtn) {
                resetStartButton(startBtn, config);
            }
            return;
        }

        // Show the SDK container.
        var container = document.getElementById(config.containerId);
        if (container) {
            container.style.display = '';
        }

        // eslint-disable-next-line no-console
        console.log('[EthicLens] Loading SDK from:', config.sdkUrl);

        // Load SDK and start session in parallel.
        Promise.all([
            loadSDK(config),
            startSession(config)
        ]).then(function(results) {
            var sessionData = results[1];
            return {
                sessionData: sessionData,
                i18n: {
                    locale: config.sdkI18n && config.sdkI18n.locale || '',
                    strings: config.sdkI18n && config.sdkI18n.strings || {}
                }
            };
        }).then(function(resolved) {
            var sessionData = resolved.sessionData;
            var resolvedI18n = resolved.i18n;

            // eslint-disable-next-line no-console
            console.log('[EthicLens] Session started:', {
                mode: sessionData.mode,
                roomName: sessionData.room_name,
                maxDuration: sessionData.max_duration
            });

            var sdkConfig = {
                token: sessionData.livekit_token,
                mobileToken: sessionData.mobile_token,
                mobileCode: sessionData.mobile_code,
                wsUrl: sessionData.ws_url,
                backendUrl: config.backendUrl,
                frontendUrl: config.frontendUrl,
                roomName: sessionData.room_name,
                ajaxChatHistoryUrl: config.ajaxChatHistoryUrl,
                ajaxRunStateUrl: config.ajaxRunStateUrl,
                containerId: config.containerId,
                mode: sessionData.mode || 'demo',
                maxDuration: sessionData.max_duration,
                i18n: resolvedI18n,
                runId: sessionData.run_id,
                debugAlertApiEnabled: false,
                onFocusQuizPopup: function() {
                    // Save & Return / Continue without phone runs in Tab 1.
                    // Focus the live popup, or reopen it through the same
                    // gesture-safe flow if the student closed it. Never do
                    // either once Tab 2 reported the attempt as submitted.
                    if (tab2SessionFinished) {
                        return;
                    }
                    if (focusQuizPopup(quizPopupWindow)) {
                        return;
                    }
                    // A completed adjustment gets one window.open() budget.
                    // Continue quiz owns it: recoverQuizPopupReference() also
                    // calls window.open(), so doing both makes the second open
                    // hit the popup blocker.
                    if (typeof quizPopupReopen === 'function') {
                        quizPopupReopen();
                        return;
                    }
                    var recovered = recoverQuizPopupReference(config);
                    if (recovered) {
                        focusQuizPopup(recovered);
                    }
                },
                onPreflightComplete: function() {
                    // The final preflight click is still active. Reserve the
                    // quiz popup now; onReady consumes it after the ready flag
                    // is persisted. Safari blocks window.open() after an await.
                    if (preflightReservedPopup) {
                        return;
                    }
                    var reserved = reserveQuizPopup(config);
                    if (!reserved.blocked) {
                        preflightReservedPopup = reserved;
                        clearPreflightReservationTimer();
                        preflightReservationTimer = window.setTimeout(function() {
                            closePreflightReservation();
                        }, PREFLIGHT_POPUP_CLEANUP_MS);
                    }
                },
                moodle: {
                    cmid: config.cmid,
                    quizId: config.quizId,
                    courseId: config.courseId,
                    userId: config.userId,
                    userName: config.userName,
                    wwwroot: config.wwwroot,
                    sesskey: config.sesskey,
                    timezone: config.timezone
                },

                /**
                 * Called when the SDK has completed setup and is ready.
                 * Handles Moodle-specific integration (SESSION flag, popup, BroadcastChannel).
                 * The SDK renders its own "active session" warning inside the container.
                 * We append the Moodle-specific "Continue quiz" button to the SDK's
                 * #ethiclens-active-session element (translatable via lang strings).
                 */
                onReady: function() {
                    // Demo/practice activate at ready time. Production activates
                    // when the quiz attempt actually starts (deferred unlock),
                    // signalled by Tab 2 once it reaches the attempt page, so a
                    // lease expiry on the start-attempt confirmation page still
                    // reports "preflight expired" instead of "finished".
                    if ((sdkConfig.mode || '') !== 'production') {
                        proctoringActive = true;
                    }
                    // eslint-disable-next-line no-console
                    console.log('[EthicLens] Proctoring ready — auto-starting quiz');

                    // 1. Hide the prevent_access message (Moodle-specific DOM).
                    hidePreventMessage(config.preventSelector);

                    // 2. Hide Moodle-owned setup elements (title, instructions,
                    //    checkbox, start button) but keep the panel and SDK container
                    //    visible. The SDK renders its "active session" warning inside
                    //    the container — hiding the panel would hide that too.
                    hideSetupElements(config);

                    // Live session scope shared with Tab 2. Seeded from the
                    // start_session response (mode + per-session limit) and
                    // upgraded with the authoritative window returned by the
                    // unlock call below. `sessionId` (block id) is the identity
                    // used to tell this session apart from a stale Tab 2.
                    var sessionScope = {
                        mode: sessionData.mode || 'demo',
                        maxDuration: typeof sessionData.max_duration === 'number'
                            ? sessionData.max_duration : 0,
                        demoExpiresAt: 0,
                        sessionId: String(sessionData.block_id || '')
                    };

                    // 3. Append "Continue quiz" button to the SDK's active session
                    //    container. This is LMS-specific (translatable via Moodle lang
                    //    strings) — the SDK only renders the universal warning.
                    //    Uses stable ID (pa-continue-btn) so the SDK's reconnect
                    //    banner can position itself relative to this element.
                    var continueBtn = null;
                    var readyDone = false;
                    var readyInFlight = false;
                    // Popup reserved synchronously by a click while the ready AJAX
                    // is still running. The in-flight runReady() picks it up.
                    // Consume a popup reserved synchronously by the final
                    // preflight click (Safari-safe).
                    var pendingReservedPopup = preflightReservedPopup;
                    preflightReservedPopup = null;
                    clearPreflightReservationTimer();
                    // Server-authoritative from the ready response: whether the
                    // user already has an unfinished attempt to resume. Defaults
                    // to true (probe/focus) until the response says otherwise.
                    var hasOpenAttempt = true;
                    var sessionEl = document.getElementById('ethiclens-active-session');
                    if (sessionEl) {
                        continueBtn = document.createElement('button');
                        continueBtn.id = 'pa-continue-btn';
                        continueBtn.type = 'button';
                        continueBtn.className = 'btn btn-primary btn-sm mt-2';
                        continueBtn.textContent = config.str.session_active_continue;
                        // Disabled until the server-side ready flag is persisted:
                        // clicking earlier would open startattempt.php before
                        // prevent_access() sees the flag and fail the student.
                        continueBtn.disabled = true;
                        continueBtn.addEventListener('click', function() {
                            continueQuiz();
                        });
                        sessionEl.appendChild(continueBtn);
                    }

                    // 4. Set up BroadcastChannel for Tab 2 communication.
                    var channel = setupBroadcastChannel(config, sessionData, sessionScope);
                    if (tab2LivenessFailed) {
                        failClosedTab2Liveness(config, tab2LivenessFailureError);
                        if (continueBtn) {
                            continueBtn.disabled = true;
                        }
                    }

                    /**
                     * Open the quiz popup from a real click.
                     *
                     * Order matters for Safari: reserve the named window first
                     * (still inside the gesture), then re-arm audio, then wait
                     * for the ready flag. Any `await`/AudioContext call before
                     * `window.open()` can consume the transient activation and
                     * trigger the popup blocker.
                     */
                    var continueQuiz = function() {
                        if (tab2SessionFinished || tab2LivenessFailed) {
                            return;
                        }
                        var reserved = reserveQuizPopup(config);
                        primeNotificationAudioFromGesture();

                        if (reserved.blocked) {
                            showQuizPopupBlockedBanner(config);
                            // Without a reserved window there is nothing to
                            // navigate. Still persist the ready flag so a later
                            // retry (after allowing popups) can open the quiz.
                            if (!readyDone) {
                                runReady(null);
                            }
                            return;
                        }

                        scheduleContinueQuizAttention();
                        // The popup handle is alive before startattempt.php
                        // finishes loading. Report the reopen now so the SDK
                        // anchors tab2_closed_recovered (and its evidence
                        // pre-roll) on the Continue gesture.
                        markTab2Reopened(sessionScope.sessionId, reserved.tabInstanceId);

                        if (readyDone) {
                            openQuizPopupForSession(
                                config,
                                channel,
                                sessionScope.sessionId,
                                hasOpenAttempt,
                                reserved
                            );
                            return;
                        }

                        // The ready step failed earlier or is still running:
                        // retry/wait for it, then open the reserved window.
                        runReady(reserved);
                    };
                    // The banner's retry button must run the full click flow,
                    // including ready, so it never loads startattempt.php before
                    // the server flag exists (lesson #20).
                    quizPopupRetry = continueQuiz;
                    // A completed adjustment can find Tab 2 closed; reuse the
                    // same gesture-safe open flow to reopen and focus it.
                    quizPopupReopen = continueQuiz;

                    // 5. Persist the SESSION flag, then auto-open the quiz popup.
                    //    Re-runnable: a failed ready leaves the button enabled so
                    //    the student can retry without reloading.
                    var runReady = function(reservedPopup) {
                        if (tab2LivenessFailed) {
                            closeReservedQuizPopup(pendingReservedPopup);
                            pendingReservedPopup = null;
                            return;
                        }
                        if (reservedPopup) {
                            pendingReservedPopup = reservedPopup;
                        }
                        if (readyInFlight) {
                            return;
                        }
                        readyInFlight = true;
                        if (continueBtn) {
                            continueBtn.disabled = true;
                        }
                        return notifyProctoringReady(
                            config,
                            sessionData.livekit_token,
                            sessionData.room_name
                        ).then(function(readyResponse) {
                            // The unlock response is the source of truth for the
                            // session window. Fold it into the shared scope and
                            // re-broadcast so an already-open Tab 2 resets the
                            // stale demo countdown left by the previous session.
                            var unlock = readyResponse && readyResponse.data ? readyResponse.data : null;
                            if (unlock) {
                                if (typeof unlock.has_open_attempt === 'boolean') {
                                    hasOpenAttempt = unlock.has_open_attempt;
                                }
                                if (unlock.mode) {
                                    sessionScope.mode = String(unlock.mode);
                                }
                                if (typeof unlock.max_duration === 'number' && unlock.max_duration > 0) {
                                    sessionScope.maxDuration = unlock.max_duration;
                                }
                                if (typeof unlock.demo_expires_at === 'number' && unlock.demo_expires_at > 0) {
                                    sessionScope.demoExpiresAt = unlock.demo_expires_at;
                                }
                                if (typeof tab2StateSync === 'function') {
                                    tab2StateSync();
                                }
                            }
                            if (
                                window.EthicLens &&
                                typeof window.EthicLens.hydrateChatJournal === 'function'
                            ) {
                                return window.EthicLens.hydrateChatJournal();
                            }
                            return null;
                        }).then(function() {
                            readyDone = true;
                            readyInFlight = false;
                            if (continueBtn) {
                                continueBtn.disabled = false;
                            }
                            scheduleContinueQuizAttention();
                            // eslint-disable-next-line no-console
                            console.log('[EthicLens] Session flag set, attempting auto-open');
                            var reserved = pendingReservedPopup;
                            pendingReservedPopup = null;
                            openQuizPopupForSession(
                                config,
                                channel,
                                sessionScope.sessionId,
                                hasOpenAttempt,
                                reserved
                            );
                        }).catch(function(error) {
                            readyInFlight = false;
                            // eslint-disable-next-line no-console
                            console.error('[EthicLens] Auto-start failed:', error);
                            // The reserved holding window must not stay open on
                            // top of Tab 1 if the ready flag was never written.
                            closeReservedQuizPopup(pendingReservedPopup);
                            pendingReservedPopup = null;
                            // Leave the button enabled: clicking it retries ready.
                            if (continueBtn) {
                                continueBtn.disabled = false;
                            }
                            pulseContinueQuizButton(continueBtn);
                        });
                    };
                    runReady();
                },

                /**
                 * Called when the SDK encounters an error.
                 * The SDK renders error UI in its container — we only log here.
                 *
                 * @param {Object} error The error object.
                 */
                onError: function(error) {
                    // Do not close a preflight reservation here: the SDK also
                    // reports recoverable connection errors through this
                    // callback, and onReady may still consume the popup.
                    // eslint-disable-next-line no-console
                    console.error('[EthicLens] SDK Error:', error.code, error.message);
                },

                /**
                 * Called when a required preflight track cannot be published.
                 *
                 * @param {string} type Failed track type
                 */
                onPreflightFailed: function(type) {
                    resetPreflightAfterAbort(config, 'publish failed: ' + type);
                },

                /**
                 * Called when the student cancels the setup.
                 * Reset the Moodle-side state so they can try again.
                 */
                onCancel: function() {
                    resetPreflightAfterAbort(config, 'cancelled by student');
                },

                /**
                 * Called when the proctoring session ends.
                 * Clean up BroadcastChannel.
                 *
                 * @param {string} reason The reason the session ended.
                 */
                onSessionEnd: function(reason) {
                    // eslint-disable-next-line no-console
                    console.log('[EthicLens] Session ended:', reason);
                    quizPopupReopen = null;
                    if (continueQuizAttentionTimer !== null) {
                        window.clearTimeout(continueQuizAttentionTimer);
                        continueQuizAttentionTimer = null;
                    }
                    closePreflightReservation();
                    clearTab2PresenceCleanup();

                    // End message forwarded to Tab 2 so it can replace its
                    // overlay with a terminal panel instead of the misleading
                    // "connection lost" blocking overlay. Duplicate identity is
                    // intentionally excluded: the session was taken over by
                    // another device, so the old Tab 2 must stay blocked.
                    var endMessage = '';
                    // Optional title/hint for the Tab-2 terminal card. Left
                    // undefined for normal ends so the SDK keeps its default
                    // "submit or review" hint; overridden for a preflight that
                    // never started the attempt (no attempt to submit/review).
                    var endTitle;
                    var endHint;

                    if (reason === 'duplicate_identity') {
                        sdkInitStarted = false;
                        showSetupElements(config);

                        var startBtn = document.getElementById('ethiclens-start-setup-btn');
                        if (startBtn) {
                            resetStartButton(startBtn, config);
                        }

                        var duplicateMsg = config.str.session_end_duplicate_device;
                        renderErrorAlert(config, duplicateMsg);
                    } else if (reason === 'limit_reached') {
                        // Block cap: monitoring stopped and the attempt is still
                        // open. The SDK keeps Tab 2 blocked (blocking panel) and
                        // the student can start a new supervised session without
                        // reloading (ADR-0019).
                        sdkInitStarted = false;
                        showSetupElements(config);

                        var limitStartBtn = document.getElementById('ethiclens-start-setup-btn');
                        if (limitStartBtn) {
                            resetStartButton(limitStartBtn, config);
                        }

                        endMessage = config.str.session_end_limit_reached;
                        renderInfoAlert(config, endMessage);
                    } else if (reason === 'expelled') {
                        // Proctor expel from the dashboard Focus mode (ADR-0023
                        // §6). Name the real cause instead of the misleading
                        // demo/practice "time limit" fallback. In production the
                        // attempt stays blocked (the monitor keeps Tab 2 locked)
                        // and is submitted; demo/test/practice stay submittable.
                        endMessage = config.str.session_end_expelled;
                        if ((sdkConfig.mode || '') === 'production') {
                            // The attempt is submitted, so say so explicitly.
                            endMessage = config.str.session_end_expelled_production;
                            endTitle = config.str.session_end_expelled_title;
                            endHint = config.str.session_end_expelled_hint;
                            // Production expel: consume the open attempt (Tab 1
                            // is the reliable LiveKit client; a Tab-2 relay can
                            // be dropped mid-navigation).
                            finishAttempt(config);
                        }
                        renderInfoAlert(config, endMessage);
                    } else if (reason === 'run_closed') {
                        // The supervision run was closed (proctor/auto/Moodle)
                        // and LiveKit dropped the room (ADR-0026). Keep Tab 2
                        // blocked; the attempt is preserved and the student must
                        // restart supervision from Tab 1. Do NOT submit. Restore
                        // the setup wizard + Start button here (without a reload),
                        // like the block-cap path.
                        sdkInitStarted = false;
                        showSetupElements(config);

                        var runClosedStartBtn = document.getElementById('ethiclens-start-setup-btn');
                        if (runClosedStartBtn) {
                            resetStartButton(runClosedStartBtn, config);
                        }

                        endMessage = config.str.run_closed_blocked;
                        endTitle = config.str.run_closed_blocked_title;
                        endHint = config.str.run_closed_blocked_hint;
                        renderInfoAlert(config, endMessage);
                    } else if (!proctoringActive) {
                        // The session ended before it ever became active: the
                        // preflight reservation lease expired (or the room was
                        // closed) and the backend released the license. This is
                        // NOT a demo/practice time-limit end, so the demo message
                        // would be misleading. Restore the start button so the
                        // student can retry without reloading — the backend
                        // already refunded the reservation and only removed the
                        // participant identity (remove-only).
                        sdkInitStarted = false;
                        showSetupElements(config);

                        var preflightStartBtn = document.getElementById('ethiclens-start-setup-btn');
                        if (preflightStartBtn) {
                            resetStartButton(preflightStartBtn, config);
                        }

                        endMessage = config.str.session_end_preflight_expired;
                        endTitle = config.str.session_end_preflight_title;
                        endHint = config.str.session_end_preflight_hint;
                        renderInfoAlert(config, endMessage);
                    } else if (sessionData.consumption_type === 'practice') {
                        // Practice sessions are also time-boxed and the backend
                        // reports them as mode 'demo', but the quiz is explicitly
                        // configured as practice (non-billable), so use a
                        // practice-specific message instead of the demo one.
                        // Fallback mirrors the practice duration default (ETHICLENS_PRACTICE_DURATION_MINUTES).
                        var practiceMinutes = Math.max(1, Math.round((sessionData.max_duration || 180) / 60));
                        var practiceTemplate = config.str.session_end_practice;
                        endMessage = String(practiceTemplate).replace('{$a}', String(practiceMinutes));
                        renderInfoAlert(config, endMessage);
                    } else if (sdkConfig.mode === 'demo') {
                        // Demo sessions end because the time limit was reached;
                        // "review your attempt in the other tab" would be
                        // misleading (Tab 2 is blocked), so explain the limit.
                        // The template is interpolated here with the session's
                        // authoritative max_duration (demo vs practice differ).
                        // Fallback mirrors the demo duration default (ETHICLENS_DEMO_DURATION_MINUTES).
                        var demoMinutes = Math.max(1, Math.round((sessionData.max_duration || 120) / 60));
                        var demoTemplate = config.str.session_end_demo;
                        endMessage = String(demoTemplate).replace('{$a}', String(demoMinutes));
                        renderInfoAlert(config, endMessage);
                    } else {
                        endMessage = config.str.session_end_finished;
                        renderInfoAlert(config, endMessage);
                    }

                    // Forward the terminal state to Tab 2 (quiz popup) and
                    // retain it so a Tab 2 still loading at this moment can
                    // recover it on a later state probe (BroadcastChannel does
                    // not buffer). The channel is kept open as a responder;
                    // a new session closes it in startSDKInit().
                    if (endMessage) {
                        retainTerminalSessionEnd(config.quizId, {
                            reason: reason,
                            message: endMessage,
                            title: endTitle,
                            hint: endHint,
                            sessionId: String(sessionData.block_id || ''),
                            timestamp: Date.now()
                        });
                        if (window._ethicLensChannel) {
                            try {
                                window._ethicLensChannel.postMessage({
                                    type: 'session_ended',
                                    reason: reason,
                                    message: endMessage,
                                    title: endTitle,
                                    hint: endHint,
                                    timestamp: Date.now()
                                });
                            } catch (err) {
                                // eslint-disable-next-line no-console
                                console.warn('[EthicLens] Failed to broadcast session_ended:', err);
                            }
                        }
                    } else if (window._ethicLensChannel) {
                        // No terminal payload to retain (e.g. duplicate_identity):
                        // close the channel so a stale Tab 2 cannot be mistaken
                        // for a live session by a later state sync.
                        window._ethicLensChannel.close();
                        window._ethicLensChannel = null;
                    }

                    if (tab1ReloadNoticeHandler) {
                        window.removeEventListener('pagehide', tab1ReloadNoticeHandler);
                        tab1ReloadNoticeHandler = null;
                    }
                }
            };

            tab1ObserverSessionId = String(sessionData.block_id || '');
            tab1ObserverQuizId = Number(config.quizId || 0);
            tab1ObserverRequireFullScreen = config.requireFullScreen === true;
            tab2LivenessSessionId = String(sessionData.block_id || '');

            return window.EthicLens.init(sdkConfig).then(function(runtime) {
                if (
                    holdingObservationRequested
                    && quizPopupWindow
                    && !quizPopupWindow.closed
                    && isQuizPopupHolding(quizPopupWindow)
                    && typeof tab1HoldingObserverArm === 'function'
                ) {
                    tab1HoldingObserverArm(quizPopupWindow);
                }
                return runtime;
            });
        }).catch(function(error) {
            // eslint-disable-next-line no-console
            console.error('[EthicLens] Initialization failed:', error);
            if (error && error.code === 'REVOCATION_PENDING') {
                // Transient: the backend is settling the previous session's
                // revocation. Show a neutral notice and let the student retry
                // without reloading (ADR-0019).
                sdkInitStarted = false;
                renderRetryNotice(
                    config,
                    error.message ||
                        config.str.session_error_setup_pending
                );
                return;
            }
            // The SDK is not loaded yet, so we need a minimal fallback error display.
            // This only fires if the SDK script itself fails to load or the session
            // API call fails before the SDK can handle errors.
            renderErrorAlert(config, error.message || config.str.error_start_failed);
        });
    }

    // =========================================================================
    // Entry point.
    // =========================================================================

    return {
        /**
         * Initialize proctoring for the current quiz attempt.
         *
         * Called by Moodle's RequireJS via js_call_amd() from rule.php
         * with NO arguments. Config is read from data-config attribute.
         */
        init: function() {
            var panel = document.getElementById('ethiclens-setup-panel');
            if (!panel) {
                // eslint-disable-next-line no-console
                console.error('[EthicLens] Setup panel not found');
                return;
            }

            var configJson = panel.getAttribute('data-config');
            if (!configJson) {
                // eslint-disable-next-line no-console
                console.error('[EthicLens] Missing data-config attribute');
                return;
            }

            var config;
            try {
                config = JSON.parse(configJson);
            } catch (e) {
                // eslint-disable-next-line no-console
                console.error('[EthicLens] Invalid config JSON:', e);
                return;
            }

            // Remove the data attribute to avoid exposing tokens in the DOM.
            panel.removeAttribute('data-config');

            if (!config.sdkUrl) {
                // eslint-disable-next-line no-console
                console.error('[EthicLens] Missing SDK configuration');
                return;
            }

            // Bind the start button (Phase 1). The button itself is
            // server-rendered by rule.php; this only attaches the handler.
            var startBtn = bindStartButton(config);
            if (!startBtn) {
                // eslint-disable-next-line no-console
                console.error('[EthicLens] Could not bind start button');
                return;
            }

            // Clear validation error when checkbox is checked.
            var checkbox = document.getElementById(config.checkboxId);
            if (checkbox) {
                checkbox.addEventListener('change', function() {
                    if (checkbox.checked) {
                        clearCheckboxValidation(checkbox);
                    }
                });
            }
        }
    };
});
