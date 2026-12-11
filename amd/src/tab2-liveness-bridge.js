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
 * EthicLens Moodle AMD module.
 *
 * @module quizaccess_ethiclens/tab2-liveness-bridge
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global module */
//
// Pure forwarding helpers for the Tab-1 side of the SDK liveness observer.
// The plugin keeps the current lax scope predicate; this module never keeps
// a presence clock or wake listeners.
(function(root, factory) {
    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.EthicLensTab2LivenessBridge = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    var stateKey = function(liveness, overlayReady, overlayFailed) {
        var state = liveness || {};
        return [
            state.status || 'unknown',
            state.pageId || '',
            state.hidden === true ? '1' : '0',
            state.closedForMs || 0,
            state.unresponsiveForMs || 0,
            state.navigationPending === true ? '1' : '0',
            state.closedCause || '',
            state.unresponsiveCause || '',
            overlayReady === true ? '1' : '0',
            overlayFailed === true ? '1' : '0'
        ].join('|');
    };

    var create = function(deps) {
        var notify = function(event) {
            if (deps && typeof deps.notify === 'function') {
                return deps.notify(event) === true;
            }
            return false;
        };
        var inScope = function(sessionId) {
            return Boolean(deps && typeof deps.isCurrentSession === 'function'
                && deps.isCurrentSession(sessionId));
        };
        var lastKey = '';
        return {
            markPresence: function(sessionId, pageId, hidden, restored, tabInstanceId) {
                if (!inScope(sessionId)) {
                    return false;
                }
                return notify({
                    type: 'presence',
                    sessionId: sessionId ? String(sessionId) : '',
                    pageId: pageId ? String(pageId) : '',
                    tabInstanceId: tabInstanceId ? String(tabInstanceId) : '',
                    hidden: hidden === true,
                    restored: restored === true,
                    at: deps.now()
                });
            },
            markRecovered: function(sessionId, pageId, restored, tabInstanceId) {
                if (!inScope(sessionId)) {
                    return false;
                }
                return notify({
                    type: 'ready',
                    sessionId: sessionId ? String(sessionId) : '',
                    pageId: pageId ? String(pageId) : '',
                    tabInstanceId: tabInstanceId ? String(tabInstanceId) : '',
                    restored: restored === true,
                    at: deps.now()
                });
            },
            markReopened: function(sessionId, tabInstanceId) {
                if (!inScope(sessionId)) {
                    return false;
                }
                return notify({
                    type: 'reopened',
                    sessionId: sessionId ? String(sessionId) : '',
                    tabInstanceId: tabInstanceId ? String(tabInstanceId) : '',
                    at: deps.now()
                });
            },
            markSoftNavigation: function(sessionId, pageId, snapshot, tabInstanceId) {
                if (!inScope(sessionId)) {
                    return false;
                }
                return notify({
                    type: 'navigating_away',
                    sessionId: sessionId ? String(sessionId) : '',
                    pageId: pageId ? String(pageId) : '',
                    tabInstanceId: tabInstanceId ? String(tabInstanceId) : '',
                    snapshot: snapshot || null,
                    at: deps.now()
                });
            },
            markUnloading: function(sessionId, pageId, tabInstanceId) {
                if (!inScope(sessionId)) {
                    return false;
                }
                return notify({
                    type: 'unloading',
                    sessionId: sessionId ? String(sessionId) : '',
                    pageId: pageId ? String(pageId) : '',
                    tabInstanceId: tabInstanceId ? String(tabInstanceId) : '',
                    at: deps.now()
                });
            },
            notifyOverlayState: function(sessionId, pageId, failed, tabInstanceId) {
                if (!inScope(sessionId)) {
                    return false;
                }
                return notify({
                    type: 'overlay_state',
                    sessionId: sessionId ? String(sessionId) : '',
                    pageId: pageId ? String(pageId) : '',
                    tabInstanceId: tabInstanceId ? String(tabInstanceId) : '',
                    failed: failed === true,
                    at: deps.now()
                });
            },
            applyAdapterState: function(liveness, overlayReady, overlayFailed, apply) {
                var key = stateKey(liveness, overlayReady, overlayFailed);
                if (key === lastKey) {
                    return false;
                }
                lastKey = key;
                if (typeof apply === 'function') {
                    apply(liveness, overlayReady, overlayFailed);
                }
                return true;
            },
            reset: function() {
                lastKey = '';
            }
        };
    };

    return {
        create: create,
        stateKey: stateKey
    };
}));
