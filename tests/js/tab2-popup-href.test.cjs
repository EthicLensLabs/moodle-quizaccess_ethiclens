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
 * EthicLens JavaScript test.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const popupHref = require('../../amd/src/tab2-popup-href.js');

// Parity table shared with frontend/sdk/observers/tab2-liveness.test.ts.
const cases = [
    ['https://moodle.test/mod/quiz/attempt.php', true],
    ['https://moodle.test/mod/quiz/attempt.php?attempt=1', true],
    ['about:blank', false],
    ['', false],
    [null, false],
    [undefined, false],
    [42, false]
];

test('plugin popup predicate matches the SDK parity table', () => {
    for (const [value, expected] of cases) {
        assert.equal(
            popupHref.isQuizPopupHref(value),
            expected,
            `unexpected result for ${String(value)}`
        );
    }
});
