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
 * @module quizaccess_ethiclens/tab2-popup-recovery
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global module */
//
// Pure predicate that decides whether a loaded Tab-2 popup is parked on a page
// EthicLens may safely re-navigate.
//
// Moodle core opens the attempt in the named `quizpopup` window with
// window.open(url, 'quizpopup', ...) on every Attempt/Continue click, so an
// existing window is navigated back to startattempt.php instead of being left
// on the login page after the Moodle session expired. EthicLens only avoids
// re-navigating a popup that is positively a live quiz surface, because
// reloading it would tear down a live attempt (lesson #29).
(function(root, factory) {
    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.EthicLensTab2PopupRecovery = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    // Pages where monitor.js runs and a live attempt state can exist. A popup
    // parked here must be focused, never reloaded.
    var LIVE_QUIZ_PATH = /\/mod\/quiz\/(attempt|summary|review)\.php$/;

    var pathnameOf = function(href) {
        var value = String(href);
        try {
            return new URL(value, 'https://ethiclens.invalid/').pathname;
        } catch (urlError) {
            return value.split('#')[0].split('?')[0];
        }
    };

    var isLiveQuizAttemptHref = function(href) {
        if (typeof href !== 'string' || href === '') {
            return false;
        }
        return LIVE_QUIZ_PATH.test(pathnameOf(href));
    };

    var isRecoverablePopupHref = function(href) {
        if (typeof href !== 'string' || href === '' || href === 'about:blank') {
            return false;
        }
        return !isLiveQuizAttemptHref(href);
    };

    // Reading the location of a cross-origin popup (e.g. an SSO/IdP login page)
    // throws. That cannot be a same-origin live quiz surface, so it is
    // recoverable.
    var isPopupRecoverable = function(popup) {
        if (!popup || popup.closed) {
            return false;
        }
        var href;
        try {
            href = popup.location.href;
        } catch (accessError) {
            return true;
        }
        return isRecoverablePopupHref(href);
    };

    return {
        isLiveQuizAttemptHref: isLiveQuizAttemptHref,
        isRecoverablePopupHref: isRecoverablePopupHref,
        isPopupRecoverable: isPopupRecoverable
    };
}));
