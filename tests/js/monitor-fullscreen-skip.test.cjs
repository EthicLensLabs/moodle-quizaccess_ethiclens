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
const vm = require('node:vm');
const overlayRetry = require('../../amd/src/monitor-overlay-retry.js');

function element(id) {
    const listeners = {};
    return {
        id,
        hidden: false,
        disabled: false,
        offsetParent: {},
        style: {},
        outerHTML: '<div id="' + id + '"></div>',
        listeners,
        addEventListener(type, handler) {
            listeners[type] = handler;
        },
        removeEventListener(type) {
            delete listeners[type];
        },
        setAttribute() {},
        focus() {},
        contains() {
            return true;
        }
    };
}

function loadMonitor(initialSendResult = true) {
    const source = fs.readFileSync(
        path.join(__dirname, '..', '..', 'amd', 'src', 'monitor.js'),
        'utf8'
    );
    let factory = null;
    let sendResult = initialSendResult;
    const messages = [];
    const storage = new Map([
        ['ethiclens-tab2-instance-3', 'tab-a'],
        ['ethiclens-tab2-native-3-block-1', '0']
    ]);
    const elements = {
        'ethiclens-fullscreen-gate': element('ethiclens-fullscreen-gate'),
        'ethiclens-fullscreen-gate-title': element('ethiclens-fullscreen-gate-title'),
        'ethiclens-fullscreen-gate-problem': element('ethiclens-fullscreen-gate-problem'),
        'ethiclens-fullscreen-gate-skip': element('ethiclens-fullscreen-gate-skip'),
        'ethiclens-fullscreen-gate-skip-wrap': element('ethiclens-fullscreen-gate-skip-wrap'),
        'ethiclens-fullscreen-gate-hint-windows': element('hint-windows'),
        'ethiclens-fullscreen-gate-hint-macos': element('hint-macos')
    };
    const bodyClasses = new Set(['ethiclens-fullscreen-required']);
    const document = {
        fullscreenElement: null,
        hidden: false,
        visibilityState: 'visible',
        activeElement: elements['ethiclens-fullscreen-gate-title'],
        body: {
            classList: {
                contains: (name) => bodyClasses.has(name),
                add: (name) => bodyClasses.add(name),
                remove: (name) => bodyClasses.delete(name)
            },
            contains: () => true,
            insertAdjacentHTML() {}
        },
        addEventListener() {},
        removeEventListener() {},
        getElementById: (id) => elements[id] || null,
        querySelector: () => null
    };
    const window = {
        location: {href: 'https://moodle.test/mod/quiz/review.php?id=1'},
        innerWidth: 1280,
        innerHeight: 720,
        screen: {width: 1280, height: 720},
        navigator: {userAgent: 'Chrome/120.0'},
        sessionStorage: {
            getItem: (key) => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
            removeItem: (key) => storage.delete(key)
        },
        matchMedia: () => ({matches: false}),
        getComputedStyle: () => ({display: 'block', visibility: 'visible', opacity: '1'}),
        addEventListener() {},
        removeEventListener() {},
        setInterval: () => 1,
        clearInterval() {},
        setTimeout: () => 1,
        clearTimeout() {},
        BroadcastChannel: function() {
            this.postMessage = () => {};
            this.close = () => {};
        }
    };
    const sandbox = {
        window,
        document,
        navigator: window.navigator,
        console,
        Date,
        Math,
        JSON,
        setTimeout: window.setTimeout,
        clearTimeout: window.clearTimeout,
        setInterval: window.setInterval,
        clearInterval: window.clearInterval,
        requestAnimationFrame: window.requestAnimationFrame,
        cancelAnimationFrame: window.cancelAnimationFrame,
        MutationObserver: window.MutationObserver,
        BroadcastChannel: window.BroadcastChannel,
        define: (deps, fn) => {
            factory = fn;
        }
    };
    sandbox.globalThis = sandbox;
    vm.createContext(sandbox);
    vm.runInContext(
        'globalThis.MutationObserver = function() {'
        + 'this.observe = function() {};'
        + 'this.disconnect = function() {};'
        + '};',
        sandbox
    );
    vm.runInContext(source, sandbox);
    assert.equal(typeof factory, 'function');
    const monitor = factory(
        {safeRandomUUID: () => 'event-1'},
        {apply: () => ({ended: false})},
        {
            send: (channel, type, data, sessionId, tabInstanceId, pageId) => {
                if (sendResult) {
                    messages.push({type, data, sessionId, tabInstanceId, pageId});
                }
                return sendResult;
            }
        },
        {
            create: () => ({
                setBlockId() {},
                hasFailure: () => false,
                wasAlertSent: () => false,
                restore() {}
            })
        },
        overlayRetry
    );
    monitor.init({
        quizId: 3,
        blockId: 'block-1',
        userId: 7,
        enableHardLock: true,
        requireFullScreen: true
    });
    return {
        messages,
        skip: elements['ethiclens-fullscreen-gate-skip'],
        storage,
        bodyClasses,
        setSendResult: (value) => {
            sendResult = value;
        }
    };
}

test('monitor emits fullscreen_skipped through the real skip handler', () => {
    const {messages, skip} = loadMonitor();
    assert.equal(typeof skip.listeners.click, 'function');
    skip.listeners.click();
    const alert = messages.find((message) =>
        message.type === 'student_alert' &&
        message.data.alarmType === 'fullscreen_skipped'
    );
    assert.ok(alert, 'fullscreen_skipped was not sent');
    assert.equal(alert.data.severity, 'medium');
    assert.equal(alert.data.alarmParams.reason, 'manual');
    assert.equal(alert.sessionId, 'block-1');
    assert.equal(alert.tabInstanceId, 'tab-a');
});


test('failed skip send keeps the gate and allows a retry', () => {
    const {messages, skip, storage, bodyClasses, setSendResult} = loadMonitor(false);
    bodyClasses.add('ethiclens-fullscreen-required');
    skip.listeners.click();
    assert.equal(messages.length, 0, 'a failed send must not emit');
    assert.equal(bodyClasses.has('ethiclens-fullscreen-required'), true,
        'the gate must stay visible after a failed send');
    assert.equal(storage.get('ethiclens-fullscreen-skipped-3-block-1'), undefined,
        'the skip must not be persisted after a failed send');
    assert.equal(storage.get('ethiclens-fullscreen-skip-seen-3-block-1'), undefined,
        'the skip-seen marker must not be persisted after a failed send');

    setSendResult(true);
    skip.listeners.click();
    const alert = messages.find((message) =>
        message.type === 'student_alert' &&
        message.data.alarmType === 'fullscreen_skipped'
    );
    assert.ok(alert, 'the retry must emit fullscreen_skipped');
    assert.equal(bodyClasses.has('ethiclens-fullscreen-required'), false,
        'the gate must hide only after a successful send');
    assert.equal(storage.get('ethiclens-fullscreen-skipped-3-block-1'), '1');
});
