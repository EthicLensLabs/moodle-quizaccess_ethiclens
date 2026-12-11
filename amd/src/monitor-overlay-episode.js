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
 * @module quizaccess_ethiclens/monitor-overlay-episode
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global module */
//
// Overlay failure episode persistence for monitor.js.
(function(root, factory) {
    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.EthicLensMonitorOverlayEpisode = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    var PREFIX = 'ethiclens-overlay-failed';
    var SENT_SUFFIX = 'alert-sent';

    var create = function(deps) {
        var storage = deps && deps.storage;
        var quizId = deps && deps.quizId;
        var now = deps && deps.now;
        var blockId = '';
        var failedAt = 0;
        var alertSent = false;

        var base = function() {
            if (!blockId) {
                return '';
            }
            return PREFIX + '-at-' + String(quizId) + '-' + String(blockId);
        };
        var sentKey = function() {
            if (!blockId) {
                return '';
            }
            return PREFIX + '-' + SENT_SUFFIX + '-' + String(quizId) + '-' + String(blockId);
        };
        var read = function(key) {
            if (!key || !storage) {
                return '';
            }
            try {
                return String(storage.getItem(key) || '');
            } catch (error) {
                return '';
            }
        };
        var write = function(key, value) {
            if (!key || !storage) {
                return false;
            }
            try {
                storage.setItem(key, String(value));
                return true;
            } catch (error) {
                return false;
            }
        };
        var remove = function(key) {
            if (!key || !storage) {
                return;
            }
            try {
                storage.removeItem(key);
            } catch (error) {
                // Memory state remains authoritative.
            }
        };

        var restore = function() {
            failedAt = Number(read(base())) || 0;
            alertSent = read(sentKey()) === '1';
            return failedAt > 0;
        };

        var setBlockId = function(nextBlockId) {
            var next = String(nextBlockId || '');
            if (next === blockId) {
                return;
            }
            remove(base());
            remove(sentKey());
            blockId = next;
            failedAt = 0;
            alertSent = false;
            if (blockId) {
                restore();
            }
        };

        var beginFailure = function() {
            if (!failedAt) {
                failedAt = now();
                write(base(), failedAt);
            }
            return failedAt;
        };

        var markAlertSent = function() {
            alertSent = true;
            write(sentKey(), '1');
        };

        var recovery = function() {
            if (!failedAt) {
                return null;
            }
            var duration = Math.max(0, now() - failedAt);
            failedAt = 0;
            alertSent = false;
            remove(base());
            remove(sentKey());
            return duration;
        };

        return {
            restore: restore,
            setBlockId: setBlockId,
            beginFailure: beginFailure,
            markAlertSent: markAlertSent,
            recovery: recovery,
            hasFailure: function() {
                return failedAt > 0;
            },
            wasAlertSent: function() {
                return alertSent;
            }
        };
    };

    return {create: create};
}));
