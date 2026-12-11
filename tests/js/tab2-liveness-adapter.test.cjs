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
const adapter = require('../../amd/src/tab2-liveness-adapter.js');
const policy = require('../../amd/src/tab2-session-end-policy.js');

function makeHarness() {
    const messages = [];
    const panel = {style: {display: 'none'}, textContent: '', setAttribute() {}};
    const continueButton = {disabled: false};
    return {
        messages,
        panel,
        continueButton,
        options: {
            api: {
                capabilities: {tab2Liveness: true},
                startTab2LivenessObserver() {
                    throw new Error('start failed');
                },
                notifyTab2Liveness() {},
                stopTab2LivenessObserver() {}
            },
            observerOptions: {},
            panel,
            continueButton,
            channel: {postMessage(message) { messages.push(message); }},
            title: 'Proctoring unavailable',
            message: 'Monitoring could not start.',
            reloadLabel: 'Reload page'
        }
    };
}

test('fails closed visibly when the liveness observer cannot start', () => {
    const harness = makeHarness();
    const started = adapter.startTab2LivenessSafely(harness.options);

    assert.equal(started, false);
    assert.equal(harness.panel.style.display, '');
    assert.match(harness.panel.textContent, /Monitoring could not start/);
    assert.equal(harness.continueButton.disabled, true);
    assert.deepEqual(
        harness.messages.map((message) => message.type),
        ['session_ended']
    );
    assert.equal(harness.messages[0].reason, 'liveness_unavailable');
    assert.equal(harness.messages.some((message) => message.type === 'tab2_closed'), false);
});


test('rejects an SDK without the liveness observer capabilities', () => {
    const harness = makeHarness();
    harness.options.api = {capabilities: {tab2Liveness: true}};
    const started = adapter.startTab2LivenessSafely(harness.options);

    assert.equal(started, false);
    assert.equal(harness.panel.style.display, '');
    assert.equal(harness.continueButton.disabled, true);
    assert.equal(harness.messages[0].reason, 'liveness_unavailable');
    assert.equal(harness.messages.some((message) => message.type === 'tab2_closed'), false);
});


test('fails closed visibly when a post-start callback reports an error', () => {
    const harness = makeHarness();
    const result = adapter.failClosedTab2Liveness({
        ...harness.options,
        error: new Error('callback failed')
    });

    assert.equal(result.visible, true);
    assert.equal(result.continueDisabled, true);
    assert.equal(result.shellLocked, true);
    assert.equal(harness.panel.style.display, '');
    assert.equal(harness.continueButton.disabled, true);
    assert.equal(harness.messages[0].reason, 'liveness_unavailable');
    assert.equal(harness.messages.some((message) => message.type === 'tab2_closed'), false);
});


test('the adapter reason is the reason consumed by the monitor policy', () => {
    const harness = makeHarness();
    adapter.failClosedTab2Liveness({
        ...harness.options,
        error: new Error('callback failed')
    });
    const reason = harness.messages[0].reason;
    const actions = {
        isOverlayReady: () => false,
        applyLockedState: () => undefined,
        cancelShellReveal: () => undefined,
        revealShell: () => undefined,
        setOverlayEnded: () => undefined,
        setSessionEndedMarker: () => { throw new Error('must not unlock'); },
        unlock: () => { throw new Error('must not unlock'); }
    };
    assert.equal(policy.apply(reason, 'production', actions).blocked, true);
});
