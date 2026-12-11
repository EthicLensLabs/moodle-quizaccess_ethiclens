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
 * @module quizaccess_ethiclens/tab2-terminal-replay
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global module */
//
// Pure helpers for the Tab-1 terminal-state replay.
//
// When a supervision session ends, Tab 1 broadcasts a single `session_ended`
// message on the quiz BroadcastChannel. Tab 2 (quiz popup) may still be loading
// at that moment and have no listener yet, so BroadcastChannel drops the
// message and Tab 2 stays on the initial blocking overlay forever.
//
// Tab 1 therefore keeps the terminal payload in memory and replays it when an
// already-open or freshly-loaded Tab 2 asks for its state. This module holds
// the pure decision/payload logic so it can be unit tested without the full
// proctoring adapter.
(function(root, factory) {
    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.EthicLensTab2TerminalReplay = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    // Message types a Tab 2 sends early in its lifecycle (or periodically) that
    // should trigger a replay of the retained terminal state.
    var PROBE_TYPES = {
        request_state: true,
        tab2_loaded: true,
        tab2_ready: true,
        tab2_presence: true
    };

    /**
     * Whether a message type should trigger a terminal-state replay.
     *
     * @param {string} messageType
     * @returns {boolean}
     */
    var shouldReplay = function(messageType) {
        return Boolean(messageType && PROBE_TYPES[messageType] === true);
    };

    /**
     * Whether the retained terminal state belongs to the same session as a
     * probe. An untagged probe (no session id) is accepted for compatibility;
     * two differing session ids never match.
     *
     * @param {Object|null} terminal
     * @param {string} [sessionId]
     * @returns {boolean}
     */
    var matchesSession = function(terminal, sessionId) {
        if (!terminal || !terminal.sessionId || !sessionId) {
            return true;
        }
        return String(terminal.sessionId) === String(sessionId);
    };

    /**
     * Build the `session_ended` payload replayed to Tab 2.
     *
     * @param {Object|null} terminal
     * @returns {Object|null}
     */
    var buildReplay = function(terminal) {
        if (!terminal) {
            return null;
        }
        return {
            type: 'session_ended',
            reason: terminal.reason || '',
            message: terminal.message || '',
            title: terminal.title,
            hint: terminal.hint,
            timestamp: terminal.timestamp || Date.now()
        };
    };

    return {
        PROBE_TYPES: PROBE_TYPES,
        shouldReplay: shouldReplay,
        matchesSession: matchesSession,
        buildReplay: buildReplay
    };
}));
