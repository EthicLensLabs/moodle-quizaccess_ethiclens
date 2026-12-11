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

test('monitor alert envelopes carry the strict Tab-2 scope', () => {
    for (const alarmType of [
        'fullscreen_skipped',
        'tab2_overlay_failed',
        'tab2_overlay_recovered'
    ]) {
        const messages = [];
        const channel = {postMessage: (message) => messages.push(message)};
        assert.equal(
            policy.send(
                channel,
                'student_alert',
                {eventId: 'event-1', alarmType, alarmParams: {}},
                'block-1',
                'tab-a',
                'page-a',
                123
            ),
            true
        );
        assert.equal(messages.length, 1);
        assert.deepEqual(
            {
                sessionId: messages[0].sessionId,
                pageId: messages[0].pageId,
                tabInstanceId: messages[0].tabInstanceId
            },
            {sessionId: 'block-1', pageId: 'page-a', tabInstanceId: 'tab-a'}
        );
        assert.equal(messages[0].alarmParams.tabInstanceId, undefined);
    }
});
