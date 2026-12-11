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

function branch(type, nextType) {
    const start = source.indexOf(`msg.type === '${type}'`);
    const end = source.indexOf(`msg.type === '${nextType}'`, start);
    assert.ok(start >= 0 && end > start, `${type} branch not found`);
    return source.slice(start, end);
}

test('tab2_loaded is instance-scoped and forwarded with the local session', () => {
    const block = branch('tab2_loaded', 'tab2_ready');
    assert.match(block, /isCurrentTabInstance\(msg\.tabInstanceId\)/);
    assert.match(block, /msg\.sessionId\s*&&\s*!isCurrentSessionScoped\(msg\.sessionId\)/);
    assert.match(
        block,
        /markTab2Recovered\(\s*sessionScope\.sessionId,\s*msg\.pageId,\s*false,\s*msg\.tabInstanceId\s*\)/,
    );
});

test('overlay state and overlay_ready require the live session and instance', () => {
    for (const [type, next] of [
        ['tab2_overlay_state', 'overlay_ready'],
        ['overlay_ready', 'tab2_geometry_handoff_state'],
    ]) {
        const block = branch(type, next);
        assert.match(block, /isCurrentSessionScoped\(msg\.sessionId\)/);
        assert.match(block, /isCurrentTabInstance\(msg\.tabInstanceId\)/);
    }
});

test('overlay notifications forward the sender identity, not local identity', () => {
    for (const functionName of ['markTab2OverlayFailed', 'markTab2OverlayReady']) {
        const start = source.indexOf(`var ${functionName} = function(`);
        const end = source.indexOf('            };', start);
        assert.ok(start >= 0 && end > start, `${functionName} not found`);
        const block = source.slice(start, end);
        assert.match(block, /function\(sessionId, pageId, tabInstanceId\)/);
        assert.match(block, /notifyOverlayState\(\s*sessionId,\s*pageId,/);
        assert.match(block, /tabInstanceId\s*\)/);
        assert.doesNotMatch(block, /sessionScope\.sessionId/);
        assert.doesNotMatch(block, /tab2LivenessExpectedInstanceId/);
    }
});

test('Tab-2 ready forwards the sender identity to overlay ready', () => {
    const block = branch('tab2_ready', 'request_state');
    assert.match(block, /markTab2OverlayReady\(\s*msg\.sessionId, msg\.pageId, msg\.tabInstanceId\s*\)/);
});
