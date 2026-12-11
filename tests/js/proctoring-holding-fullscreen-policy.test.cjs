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
const fs = require('node:fs');
const path = require('node:path');

const source = fs.readFileSync(
    path.join(__dirname, '..', '..', 'amd', 'src', 'proctoring.js'),
    'utf8'
);

test('the holding observer receives the fullscreen policy', () => {
    const start = source.indexOf('function startTab1HoldingObserver(popup)');
    const end = source.indexOf('    /** @type {number|null} 1 s probe', start);
    assert.ok(start >= 0 && end > start, 'holding observer not found');
    const block = source.slice(start, end);
    assert.match(block, /quizId: tab1ObserverQuizId/);
    assert.match(block, /requireFullScreen: tab1ObserverRequireFullScreen/);
});

test('the plugin captures the fullscreen policy before arming Tab 1', () => {
    assert.match(source, /tab1ObserverQuizId = Number\(config\.quizId \|\| 0\);/);
    assert.match(
        source,
        /tab1ObserverRequireFullScreen = config\.requireFullScreen === true;/
    );
});
