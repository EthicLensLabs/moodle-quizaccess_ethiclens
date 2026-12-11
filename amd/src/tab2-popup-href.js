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
 * @module quizaccess_ethiclens/tab2-popup-href
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global module */
//
// Minimal plugin-side copy of the SDK Tab-2 popup URL predicate.
//
// Source of truth: frontend/sdk/observers/tab2-liveness.ts::isQuizPopupHref.
// The plugin cannot import the SDK here: this check runs while reserving and
// inspecting the popup before the SDK runtime is available. Parity is pinned
// by the suite cross-repo test
// frontend/sdk/observers/client-contract.crossrepo.test.ts.
(function(root, factory) {
    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.EthicLensTab2PopupHref = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    var isQuizPopupHref = function(href) {
        return typeof href === 'string' && href !== '' && href !== 'about:blank';
    };

    return {
        isQuizPopupHref: isQuizPopupHref
    };
}));
