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
 * @module quizaccess_ethiclens/monitor-overlay-retry
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global module */
//
// Overlay retry counter and timer policy for monitor.js.
(function(root, factory) {
    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.EthicLensMonitorOverlayRetry = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    /** @type {number} Max SDK load attempts per retry cycle. */
    var MAX_ATTEMPTS = 3;

    /** @type {number} Delay before a new retry cycle after the cap (ms). */
    var AUTO_RETRY_MS = 1000;

    /** @type {number} SDK availability poll interval (ms). */
    var POLL_INTERVAL_MS = 500;

    /** @type {number} SDK availability poll attempts per load attempt. */
    var POLL_MAX_ATTEMPTS = 30;

    /**
     * Advance the failure counter and decide the next retry action.
     *
     * @param {number} attempts Current failed attempts in this cycle.
     * @returns {{attempts: number, shouldReinject: boolean, retryDelayMs: number}}
     */
    var failureStep = function(attempts) {
        var next = Math.min(MAX_ATTEMPTS, Math.max(0, Number(attempts) || 0) + 1);
        var shouldReinject = next < MAX_ATTEMPTS;
        return {
            attempts: next,
            shouldReinject: shouldReinject,
            retryDelayMs: shouldReinject ? POLL_INTERVAL_MS : AUTO_RETRY_MS
        };
    };

    /**
     * Reset the failure counter for a new retry cycle.
     *
     * @returns {number}
     */
    var resetAttempts = function() {
        return 0;
    };

    /**
     * Total time one SDK availability poll attempt may take (ms).
     *
     * @returns {number}
     */
    var pollTimeoutMs = function() {
        return POLL_MAX_ATTEMPTS * POLL_INTERVAL_MS;
    };

    return {
        MAX_ATTEMPTS: MAX_ATTEMPTS,
        AUTO_RETRY_MS: AUTO_RETRY_MS,
        POLL_INTERVAL_MS: POLL_INTERVAL_MS,
        POLL_MAX_ATTEMPTS: POLL_MAX_ATTEMPTS,
        failureStep: failureStep,
        resetAttempts: resetAttempts,
        pollTimeoutMs: pollTimeoutMs
    };
}));
