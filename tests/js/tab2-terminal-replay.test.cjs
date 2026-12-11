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
const replay = require('../../amd/src/tab2-terminal-replay.js');

test('replays on every early/periodic Tab-2 state probe', () => {
    ['request_state', 'tab2_loaded', 'tab2_ready', 'tab2_presence'].forEach((type) => {
        assert.equal(replay.shouldReplay(type), true, type + ' must trigger a replay');
    });
    ['chat_send', 'heartbeat', 'connection_state', 'session_ended', '', undefined].forEach((type) => {
        assert.equal(replay.shouldReplay(type), false, String(type) + ' must not trigger a replay');
    });
});

test('scopes the replay to the same session when both ids are known', () => {
    const terminal = { sessionId: 'block-1' };
    assert.equal(replay.matchesSession(terminal, 'block-1'), true);
    assert.equal(replay.matchesSession(terminal, 'block-2'), false);
    // Untagged probes (or untagged terminal state) are accepted for
    // compatibility with older Tab 2 builds.
    assert.equal(replay.matchesSession(terminal, undefined), true);
    assert.equal(replay.matchesSession({}, 'block-1'), true);
    assert.equal(replay.matchesSession(null, 'block-1'), true);
});

test('builds a session_ended payload preserving title/hint copy', () => {
    const terminal = {
        reason: 'expelled',
        message: 'You have been removed.',
        title: 'Removed from session',
        hint: 'Contact your teacher if you think this is a mistake.',
        timestamp: 1234,
    };
    assert.deepEqual(replay.buildReplay(terminal), {
        type: 'session_ended',
        reason: 'expelled',
        message: 'You have been removed.',
        title: 'Removed from session',
        hint: 'Contact your teacher if you think this is a mistake.',
        timestamp: 1234,
    });
});

test('buildReplay returns null without a retained terminal payload', () => {
    assert.equal(replay.buildReplay(null), null);
});
