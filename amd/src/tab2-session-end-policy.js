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
 * @module quizaccess_ethiclens/tab2-session-end-policy
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global module */
//
// Pure policy for Tab-2 session-ended handling. Monitor supply the DOM and
// channel side effects; this module decides whether the session stays locked.
(function(root, factory) {
    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.EthicLensTab2SessionEndPolicy = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    var isBlocking = function(reason, mode) {
        var blockingExpel = reason === 'expelled' && mode === 'production';
        return reason === 'liveness_unavailable'
            || reason === 'limit_reached'
            || reason === 'duplicate_identity'
            || reason === 'run_closed'
            || blockingExpel;
    };

    var apply = function(reason, mode, actions) {
        if (!isBlocking(reason, mode)) {
            actions.setSessionEndedMarker();
            actions.unlock();
            return {blocked: false};
        }

        actions.applyLockedState();
        if (!actions.isOverlayReady()) {
            actions.cancelShellReveal();
            actions.revealShell();
            actions.setOverlayEnded();
        }
        return {blocked: true};
    };

    return {
        isBlocking: isBlocking,
        apply: apply
    };
}));
