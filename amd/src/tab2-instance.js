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
 * @module quizaccess_ethiclens/tab2-instance
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global module */
//
// Pure popup-instance decision for the Moodle adapter.
//
// A live popup with an id must always keep it. A new popup, or a live popup
// without an id, gets a new one. The caller owns the write.
(function(root, factory) {
    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.EthicLensTab2Instance = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    // Parity pinned by the suite cross-repo test
    // frontend/sdk/observers/client-contract.crossrepo.test.ts.
    var storageKey = function(quizId) {
        return 'ethiclens-tab2-instance-' + String(quizId);
    };

    var resolve = function(existingId, isNewPopup, newId) {
        var id = String(existingId || '');
        if (id && isNewPopup !== true) {
            return {id: id, write: false};
        }
        return {id: String(newId()), write: true};
    };

    return {resolve: resolve, storageKey: storageKey};
}));
