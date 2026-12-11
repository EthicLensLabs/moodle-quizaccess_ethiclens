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
const policy = require('../../amd/src/tab2-session-end-policy.js');

function makeActions(overlayReady) {
    const calls = [];
    return {
        calls,
        actions: {
            isOverlayReady: () => {
                calls.push('isOverlayReady');
                return overlayReady;
            },
            applyLockedState: () => calls.push('applyLockedState'),
            cancelShellReveal: () => calls.push('cancelShellReveal'),
            revealShell: () => calls.push('revealShell'),
            setOverlayEnded: () => calls.push('setOverlayEnded'),
            setSessionEndedMarker: () => calls.push('setSessionEndedMarker'),
            unlock: () => calls.push('unlock'),
        },
    };
}

test('liveness_unavailable keeps the shell locked and does not unlock', () => {
    const harness = makeActions(false);
    const result = policy.apply('liveness_unavailable', 'production', harness.actions);

    assert.equal(result.blocked, true);
    assert.deepEqual(harness.calls, [
        'applyLockedState',
        'isOverlayReady',
        'cancelShellReveal',
        'revealShell',
        'setOverlayEnded',
    ]);
    assert.equal(harness.calls.includes('setSessionEndedMarker'), false);
    assert.equal(harness.calls.includes('unlock'), false);
});

test('a normal session end still marks ended and unlocks', () => {
    const harness = makeActions(false);
    const result = policy.apply('finished', 'demo', harness.actions);

    assert.equal(result.blocked, false);
    assert.deepEqual(harness.calls, ['setSessionEndedMarker', 'unlock']);
});

test('a blocking end with a ready overlay locks without revealing the shell', () => {
    const harness = makeActions(true);
    const result = policy.apply('limit_reached', 'production', harness.actions);

    assert.equal(result.blocked, true);
    assert.deepEqual(harness.calls, ['applyLockedState', 'isOverlayReady']);
});
