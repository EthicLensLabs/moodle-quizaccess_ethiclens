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
const policy = require('../../amd/src/monitor-message-policy.js');

function makeChannel() {
    const messages = [];
    return {
        messages,
        channel: {
            postMessage(message) {
                messages.push(message);
            }
        }
    };
}

const MESSAGE_TYPES = [
    'tab2_loaded',
    'tab2_ready',
    'tab2_presence',
    'tab2_unloading',
    'tab2_navigating_away',
    'tab2_overlay_state',
    'quiz_finished',
    'student_alert',
    'tab2_alive',
    'tab2_ui_state'
];

test('all monitor messages are dropped without a tab instance', () => {
    for (const type of MESSAGE_TYPES) {
        const {messages, channel} = makeChannel();
        assert.equal(
            policy.send(channel, type, {}, 'block-1', '', 'page-a', 123),
            false,
            `${type} must be dropped without a tab instance`
        );
        assert.equal(messages.length, 0, `${type} must not reach the channel`);
    }
});

test('block-scoped messages are dropped with an empty block id', () => {
    for (const type of policy.BLOCK_SCOPED_TYPES) {
        const {messages, channel} = makeChannel();
        assert.equal(
            policy.send(channel, type, {}, '', 'tab-a', 'page-a', 123),
            false,
            `${type} must be dropped without a block id`
        );
        assert.equal(messages.length, 0);
    }
});

test('all monitor messages are sent with both ids present', () => {
    for (const type of MESSAGE_TYPES) {
        const {messages, channel} = makeChannel();
        assert.equal(
            policy.send(channel, type, {sessionId: 'block-1'}, 'block-1', 'tab-a', 'page-a', 123),
            true,
            `${type} must be sent with both ids`
        );
        assert.equal(messages.length, 1);
        assert.equal(messages[0].tabInstanceId, 'tab-a');
        assert.equal(messages[0].pageId, 'page-a');
        assert.equal(messages[0].sessionId, 'block-1');
        assert.equal(messages[0].timestamp, 123);
    }
});

test('quiz_finished without block or tab instance cannot end the session', () => {
    for (const args of [
        ['', 'tab-a'],
        ['block-1', ''],
        ['', '']
    ]) {
        const {messages, channel} = makeChannel();
        assert.equal(
            policy.send(channel, 'quiz_finished', {}, args[0], args[1], 'page-a', 123),
            false
        );
        assert.equal(messages.some((message) => message.type === 'quiz_finished'), false);
    }
});

test('tab2_loaded is instance-scoped but not block-scoped', () => {
    const {messages, channel} = makeChannel();
    assert.equal(
        policy.send(channel, 'tab2_loaded', {}, '', 'tab-a', 'page-a', 123),
        true
    );
    assert.equal(messages.length, 1);
    assert.equal(messages[0].sessionId, '');
    assert.equal(messages[0].tabInstanceId, 'tab-a');
});

test('tab2_ui_state is instance-scoped but not block-scoped', () => {
    const {messages, channel} = makeChannel();
    assert.equal(
        policy.send(channel, 'tab2_ui_state', {}, '', 'tab-a', 'page-a', 123),
        true
    );
    assert.equal(messages.length, 1);
});

test('resync resends tab2_ready and tab2_overlay_state after adoption', () => {
    assert.deepEqual(policy.RESYNC_TYPES, ['tab2_ready', 'tab2_overlay_state']);
    for (const type of policy.RESYNC_TYPES) {
        assert.equal(policy.canSend(type, 'block-1', 'tab-a'), true);
    }
});
