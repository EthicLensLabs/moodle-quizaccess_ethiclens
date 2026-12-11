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

const sourcePath = path.join(__dirname, '..', '..', 'amd', 'src', 'proctoring.js');

test('an alive Tab 2 is focused without navigating or reloading the popup', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const start = source.indexOf("if (status === 'alive')");
    const end = source.indexOf("if (status === 'stale')", start);
    assert.notEqual(start, -1, 'alive branch not found');
    assert.notEqual(end, -1, 'stale branch not found');
    const branch = source.slice(start, end);

    assert.match(branch, /focusQuizPopup\(current\.popup\)/, 'alive branch must focus');
    assert.doesNotMatch(branch, /navigateQuizPopup/, 'alive branch must not navigate');
    assert.doesNotMatch(branch, /openFreshOrFocusLaunched/, 'alive branch must not reopen');
    assert.match(branch, /finish\(\);/, 'alive branch must finish the probe flow');
});

test('tab2_alive only syncs after the ready scope accepts the probe', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const start = source.indexOf("msg.type === 'tab2_alive'");
    const end = source.indexOf("msg.type === 'tab2_unloading'", start);
    assert.notEqual(start, -1, 'tab2_alive handler not found');
    assert.notEqual(end, -1, 'tab2_unloading branch not found');
    const branch = source.slice(start, end);

    const recoveredAt = branch.indexOf('markTab2Recovered');
    const syncAt = branch.indexOf('syncTab2State');
    assert.notEqual(recoveredAt, -1, 'tab2_alive must use the ready scope');
    assert.notEqual(syncAt, -1, 'tab2_alive must sync an alive popup');
    assert.ok(recoveredAt < syncAt, 'scope check must precede the alive sync');
});
