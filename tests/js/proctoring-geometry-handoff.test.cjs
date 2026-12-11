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

test('overlay readiness delegates the geometry handoff to the SDK observer', () => {
    const match = source.match(
        /var markTab2OverlayReady = function\(sessionId, pageId, tabInstanceId\) \{[\s\S]*?\n            \};/
    );

    assert.ok(match, 'markTab2OverlayReady not found');
    assert.equal(
        match[0].includes('notifyTab1Observer'),
        true,
        'overlay_ready must be forwarded to the SDK observer'
    );
    assert.equal(
        match[0].includes("type: 'overlay_ready'"),
        true,
        'the SDK notification must be overlay_ready'
    );
    assert.equal(
        source.includes('beginTab1GeometryHandoff'),
        false,
        'the plugin must not keep its own geometry handoff implementation'
    );
    assert.equal(
        source.includes('finalizeTab1GeometryHandoff'),
        false,
        'the plugin must not keep its own handoff finalizer'
    );
});

test('Tab 1 does not listen for the SDK baseline-ready handshake anymore', () => {
    assert.equal(
        source.includes("msg.type === 'tab2_geometry_baseline_ready'"),
        false,
        'the SDK observer owns the baseline-ready handshake'
    );
});
