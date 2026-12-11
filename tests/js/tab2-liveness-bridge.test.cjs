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
const bridgeModule = require('../../amd/src/tab2-liveness-bridge.js');

function makeBridge() {
    const events = [];
    const bridge = bridgeModule.create({
        now: () => 1000,
        isCurrentSession: (sessionId) => sessionId === 'block-1',
        notify: (event) => {
            events.push(event);
            return true;
        },
    });
    return {events, bridge};
}

test('markTab2Presence and markTab2Recovered only validate and forward', () => {
    const {events, bridge} = makeBridge();

    assert.equal(bridge.markPresence('other', 'page-a', false, false), false);
    assert.equal(bridge.markPresence('block-1', 'page-a', false, false), true);
    assert.equal(bridge.markRecovered('block-1', 'page-a', true), true);

    assert.deepEqual(events.map((event) => event.type), ['presence', 'ready']);
    assert.equal(events[0].pageId, 'page-a');
    assert.equal(events[1].restored, true);
    assert.equal(events.some((event) => event.type === 'tab2_closed'), false);
});

test('adapter state is applied once per effective change', () => {
    const {bridge} = makeBridge();
    const calls = [];

    const liveness = {status: 'alive', pageId: 'page-a'};
    assert.equal(bridge.applyAdapterState(liveness, false, false, (state, ready) => {
        calls.push({state, ready});
    }), true);
    assert.equal(bridge.applyAdapterState(liveness, false, false, () => {
        calls.push({unexpected: true});
    }), false);
    assert.equal(bridge.applyAdapterState(liveness, true, false, (state, ready) => {
        calls.push({state, ready});
    }), true);
    assert.equal(bridge.applyAdapterState({...liveness, status: 'closed'}, true, false, (state, ready) => {
        calls.push({state, ready});
    }), true);

    assert.equal(calls.length, 3);
    assert.equal(calls[0].ready, false);
    assert.equal(calls[1].ready, true);
    assert.equal(calls[2].state.status, 'closed');
});

function makeBridgeWithNotify(result) {
    const events = [];
    const bridge = bridgeModule.create({
        now: () => 1000,
        isCurrentSession: (sessionId) => sessionId === 'block-1',
        notify: (event) => {
            events.push(event);
            return result;
        },
    });
    return {events, bridge};
}

test('markPresence propagates the SDK acceptance boolean', () => {
    const accepted = makeBridgeWithNotify(true);
    assert.equal(
        accepted.bridge.markPresence('block-1', 'page-a', false, false, 'tab-a'),
        true
    );
    const rejected = makeBridgeWithNotify(undefined);
    assert.equal(
        rejected.bridge.markPresence('block-1', 'page-a', false, false, 'tab-a'),
        false
    );
    assert.equal(rejected.events.length, 1);
});

test('markRecovered propagates the SDK acceptance boolean', () => {
    const accepted = makeBridgeWithNotify(true);
    assert.equal(accepted.bridge.markRecovered('block-1', 'page-a', false, 'tab-a'), true);
    const rejected = makeBridgeWithNotify(undefined);
    assert.equal(rejected.bridge.markRecovered('block-1', 'page-a', false, 'tab-a'), false);
    assert.equal(rejected.events.length, 1);
});

test('markReopened forwards only the popup scope and the SDK acceptance boolean', () => {
    const accepted = makeBridgeWithNotify(true);
    assert.equal(accepted.bridge.markReopened('block-1', 'tab-a'), true);
    assert.deepEqual(accepted.events[0], {
        type: 'reopened',
        sessionId: 'block-1',
        tabInstanceId: 'tab-a',
        at: 1000
    });

    const rejected = makeBridgeWithNotify(undefined);
    assert.equal(rejected.bridge.markReopened('block-1', 'tab-a'), false);
    assert.equal(rejected.events.length, 1);
    assert.equal(rejected.bridge.markReopened('other', 'tab-a'), false);
    assert.equal(rejected.events.length, 1);
});

test('markSoftNavigation propagates the SDK acceptance boolean', () => {
    const snapshot = {geometry: {width: 800, height: 600, x: 0, y: 0}};
    const accepted = makeBridgeWithNotify(true);
    assert.equal(
        accepted.bridge.markSoftNavigation('block-1', 'page-a', snapshot, 'tab-a'),
        true
    );
    const rejected = makeBridgeWithNotify(undefined);
    assert.equal(
        rejected.bridge.markSoftNavigation('block-1', 'page-a', snapshot, 'tab-a'),
        false
    );
    assert.equal(rejected.events.length, 1);
});

test('markUnloading propagates the SDK acceptance boolean', () => {
    const accepted = makeBridgeWithNotify(true);
    assert.equal(accepted.bridge.markUnloading('block-1', 'page-a', 'tab-a'), true);
    const rejected = makeBridgeWithNotify(undefined);
    assert.equal(rejected.bridge.markUnloading('block-1', 'page-a', 'tab-a'), false);
    assert.equal(rejected.events.length, 1);
});

test('notifyOverlayState propagates the SDK acceptance boolean', () => {
    const accepted = makeBridgeWithNotify(true);
    assert.equal(
        accepted.bridge.notifyOverlayState('block-1', 'page-a', false, 'tab-a'),
        true
    );
    const rejected = makeBridgeWithNotify(undefined);
    assert.equal(
        rejected.bridge.notifyOverlayState('block-1', 'page-a', false, 'tab-a'),
        false
    );
    assert.equal(rejected.events.length, 1);
});
