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
 * @module quizaccess_ethiclens/monitor-message-policy
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global module */
//
// Block-id guard for Tab-2 monitor messages.
//
// Messages that describe a supervised session must never reach Tab 1 before
// the monitor knows the live block id. The monitor adopts it from
// `proctoring_ready`; until then, these messages are discarded rather than
// queued so stale presence or lifecycle events cannot be attributed to a new
// session.
(function(root, factory) {
    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.EthicLensMonitorMessagePolicy = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    var BLOCK_SCOPED_TYPES = [
        'tab2_ready',
        'tab2_presence',
        'tab2_unloading',
        'tab2_navigating_away',
        'tab2_overlay_state',
        'quiz_finished',
        'student_alert',
        'tab2_alive'
    ];
    var RESYNC_TYPES = ['tab2_ready', 'tab2_overlay_state'];
    var TAB_INSTANCE_REQUIRED_TYPES = [
        'tab2_loaded',
        'tab2_ready',
        'tab2_presence',
        'tab2_unloading',
        'tab2_navigating_away',
        'tab2_overlay_state',
        'quiz_finished',
        'student_alert',
        'tab2_alive',
        'tab2_ui_state'
    ];

    var normalizeBlockId = function(blockId) {
        return String(blockId || '').trim();
    };

    var canSend = function(type, blockId, tabInstanceId) {
        if (BLOCK_SCOPED_TYPES.indexOf(type) !== -1 && normalizeBlockId(blockId) === '') {
            return false;
        }
        return TAB_INSTANCE_REQUIRED_TYPES.indexOf(type) === -1
            || normalizeBlockId(tabInstanceId) !== '';
    };

    var send = function(channel, type, data, blockId, tabInstanceId, pageId, timestamp) {
        if (!channel || !canSend(type, blockId, tabInstanceId)) {
            return false;
        }
        var msg = {
            type: type,
            timestamp: typeof timestamp === 'number' ? timestamp : Date.now(),
            sessionId: blockId ? String(blockId) : '',
            pageId: pageId ? String(pageId) : '',
            tabInstanceId: tabInstanceId ? String(tabInstanceId) : ''
        };
        if (data) {
            Object.keys(data).forEach(function(key) {
                msg[key] = data[key];
            });
        }
        channel.postMessage(msg);
        return true;
    };

    return {
        BLOCK_SCOPED_TYPES: BLOCK_SCOPED_TYPES,
        RESYNC_TYPES: RESYNC_TYPES,
        TAB_INSTANCE_REQUIRED_TYPES: TAB_INSTANCE_REQUIRED_TYPES,
        canSend: canSend,
        send: send
    };
}));
