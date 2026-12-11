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

test('geometry handoff state is scoped before it reaches Tab 1', () => {
    const start = source.indexOf("msg.type === 'tab2_geometry_handoff_state'");
    const end = source.indexOf("msg.type === 'tab2_navigating_away'", start);
    const branch = source.slice(start, end);
    assert.ok(start >= 0 && end > start, 'geometry handoff branch not found');
    assert.match(branch, /isCurrentSessionScoped\(msg\.sessionId\)/);
    assert.match(branch, /isCurrentTabInstance\(msg\.tabInstanceId\)/);
    assert.match(branch, /expectedGeometryPage/);
    assert.match(branch, /String\(msg\.pageId\) !== String\(expectedGeometryPage\)/);
    assert.match(branch, /notifyTab1Observer\(\{/);
});
