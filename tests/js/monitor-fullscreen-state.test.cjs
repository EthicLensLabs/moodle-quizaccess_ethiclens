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

// Native navigation E2E coverage is Chrome/CDP only; Firefox and Safari are
// covered by this state-level test plus the manual checklist.

function element(id) {
    const listeners = {};
    const style = {};
    Object.defineProperty(style, 'cssText', {
        configurable: true,
        get: () => '',
        set: () => {
            Object.keys(style).forEach((key) => {
                if (key !== 'cssText') {
                    delete style[key];
                }
            });
        }
    });
    return {
        id,
        hidden: false,
        disabled: false,
        offsetParent: {},
        style,
        attrs: {},
        outerHTML: '<div id="' + id + '"></div>',
        listeners,
        addEventListener(type, handler) {
            listeners[type] = handler;
        },
        removeEventListener(type) {
            delete listeners[type];
        },
        setAttribute(name, value) {
            this.attrs[name] = value;
        },
        focused: false,
        focus() {
            this.focused = true;
        },
        contains() {
            return true;
        }
    };
}

function makeSdk(initial) {
    const subscribers = [];
    let state = {...initial};
    const api = {
        capabilities: {fullscreenState: true},
        getFullscreenState: () => state,
        subscribeFullscreenState: (callback) => {
            subscribers.push(callback);
            return () => {
                const index = subscribers.indexOf(callback);
                if (index >= 0) {
                    subscribers.splice(index, 1);
                }
            };
        },
        initStudentOverlay: () => new Promise(() => {})
    };
    return {
        api,
        subscribers,
        setState(next) {
            state = {...next};
            subscribers.slice().forEach((callback) => callback(state));
        }
    };
}

function loadMonitor(options = {}) {
    const source = fs.readFileSync(
        path.join(__dirname, '..', '..', 'amd', 'src', 'monitor.js'),
        'utf8'
    );
    let factory = null;
    const messages = [];
    const channels = [];
    const intervals = [];
    const storage = new Map([
        ['ethiclens-tab2-instance-3', 'tab-a'],
        ['ethiclens-fullscreen-native-3-block-1', options.nativeKey ? '1' : '0']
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
    if (options.overlayNode) {
        elements['pa-student-overlay'] = element('pa-student-overlay');
    }
    if (options.missingGate) {
        delete elements['ethiclens-fullscreen-gate'];
    }
    const documentListeners = {};
    const windowListeners = {};
    const bodyClasses = new Set();
    let cookieValue = '';
    const body = {
        classList: {
            contains: (name) => bodyClasses.has(name),
            add: (name) => bodyClasses.add(name),
            remove: (name) => bodyClasses.delete(name)
        },
        contains: () => true,
        insertAdjacentHTML() {}
    };
    const document = {
        fullscreenElement: null,
        hidden: false,
        visibilityState: 'visible',
        activeElement: elements['ethiclens-fullscreen-gate-title'],
        body,
        get cookie() {
            return cookieValue;
        },
        set cookie(value) {
            cookieValue = value;
        },
        addEventListener(type, handler) {
            (documentListeners[type] = documentListeners[type] || []).push(handler);
        },
        removeEventListener(type, handler) {
            const handlers = documentListeners[type] || [];
            const index = handlers.indexOf(handler);
            if (index >= 0) {
                handlers.splice(index, 1);
            }
        },
        getElementById: (id) => elements[id] || null,
        querySelector: () => null
    };
    const sdk = makeSdk(options.state || {
        available: true,
        fullscreen: false,
        stable: false,
        native: false
    });
    const window = {
        location: {href: 'https://moodle.test/mod/quiz/attempt.php?attempt=1', protocol: 'https:'},
        innerWidth: 1280,
        innerHeight: 720,
        outerWidth: 1280,
        outerHeight: 720,
        screenX: 0,
        screenY: 0,
        devicePixelRatio: 1,
        screen: {width: 1280, height: 720},
        navigator: {userAgent: 'Chrome/120.0'},
        sessionStorage: {
            getItem: (key) => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
            removeItem: (key) => storage.delete(key)
        },
        matchMedia: () => ({matches: false}),
        getComputedStyle: (el) => ({
            display: el && el.style.display === 'none' ? 'none' : 'block',
            visibility: 'visible',
            opacity: '1'
        }),
        addEventListener(type, handler) {
            (windowListeners[type] = windowListeners[type] || []).push(handler);
        },
        removeEventListener(type, handler) {
            const handlers = windowListeners[type] || [];
            const index = handlers.indexOf(handler);
            if (index >= 0) {
                handlers.splice(index, 1);
            }
        },
        setInterval: (callback) => {
            intervals.push(callback);
            return intervals.length;
        },
        clearInterval: () => {},
        setTimeout: (callback) => {
            callback();
            return 1;
        },
        clearTimeout: () => {},
        requestAnimationFrame: (callback) => {
            callback();
            return 1;
        },
        MutationObserver: function() {
            this.observe = () => {};
            this.disconnect = () => {};
        },
        BroadcastChannel: function(name) {
            this.name = name;
            this.onmessage = null;
            this.postMessage = () => {};
            this.close = () => {};
            channels.push(this);
        },
        EthicLens: sdk.api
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
        URL,
        requestAnimationFrame: window.requestAnimationFrame,
        cancelAnimationFrame() {},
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
        {apply: () => ({ended: false, blocked: false})},
        {
            send: (channel, type, data, sessionId, tabInstanceId, pageId) => {
                messages.push({type, data, sessionId, tabInstanceId, pageId});
                return true;
            }
        },
        {
            create: () => ({
                setBlockId() {},
                hasFailure: () => false,
                wasAlertSent: () => false,
                recovery: () => null,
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
        bodyClasses,
        document,
        elements,
        sdk,
        messages,
        storage,
        click(href) {
            const parsed = new URL(href, window.location.href);
            const link = {
                href: parsed.href,
                hash: parsed.hash
            };
            const target = {
                closest(selector) {
                    if (selector === 'a[href]') {
                        return link;
                    }
                    if (selector.indexOf('.qn_buttons') !== -1) {
                        return {};
                    }
                    return null;
                },
                getAttribute() {
                    return null;
                },
                classList: {
                    contains() {
                        return false;
                    }
                }
            };
            (documentListeners.click || []).slice().forEach((handler) => handler({
                target,
                preventDefault() {},
                stopPropagation() {},
                stopImmediatePropagation() {}
            }));
        },
        navigateAway() {
            this.click('https://moodle.test/mod/quiz/attempt.php?attempt=1&page=2');
        },
        popstate() {
            (windowListeners.popstate || []).slice().forEach((handler) => handler({}));
        },
        pageHide(persisted) {
            (windowListeners.pagehide || []).slice().forEach(
                (handler) => handler({persisted})
            );
        },
        pageShow(persisted) {
            (windowListeners.pageshow || []).slice().forEach(
                (handler) => handler({persisted})
            );
        },
        emit(type, data = {}) {
            const channel = channels[channels.length - 1];
            assert.ok(channel && channel.onmessage, 'monitor channel missing');
            channel.onmessage({data: {type, ...data}});
        },
        runIntervals() {
            intervals.slice().forEach((callback) => callback());
        },
        hasGate() {
            return bodyClasses.has('ethiclens-fullscreen-required');
        },
        getCookie() {
            return cookieValue;
        },
        replaceSdk(initial) {
            const next = makeSdk(initial);
            window.EthicLens = next.api;
            return next;
        }
    };
}

test('ready with an unstable fullscreen state keeps the gate hidden', () => {
    const harness = loadMonitor({
        state: {available: true, fullscreen: true, stable: false, native: true}
    });
    harness.emit('overlay_ready');
    assert.equal(harness.hasGate(), false);
});

test('init arms the gate for CSS visibility', () => {
    const harness = loadMonitor();
    assert.equal(
        harness.bodyClasses.has('ethiclens-fullscreen-gate-armed'),
        true
    );
});

test('persists a native bootstrap cookie after a stable native entry', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    harness.sdk.setState({
        available: true,
        fullscreen: true,
        stable: true,
        native: true
    });
    assert.equal(
        harness.getCookie(),
        'ethiclens_fullscreen_bootstrap=native-3-block-1; path=/; SameSite=Lax; Secure'
    );
});

test('clears the bootstrap cookie when fullscreen is lost', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    harness.sdk.setState({
        available: true,
        fullscreen: true,
        stable: true,
        native: true
    });
    harness.sdk.setState({
        available: true,
        fullscreen: false,
        stable: true,
        native: false
    });
    assert.match(
        harness.getCookie(),
        /ethiclens_fullscreen_bootstrap=; path=\/; SameSite=Lax; Secure; Max-Age=0/
    );
});

test('persists a skip bootstrap cookie when the student skips', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    assert.equal(harness.hasGate(), true);
    harness.elements['ethiclens-fullscreen-gate-skip']
        .listeners.click();
    assert.match(
        harness.getCookie(),
        /ethiclens_fullscreen_bootstrap=skip-3-block-1/
    );
});

test('retries gate init when the markup arrives after monitor.init', () => {
    const harness = loadMonitor({missingGate: true});
    assert.equal(
        harness.bodyClasses.has('ethiclens-fullscreen-gate-armed'),
        false
    );
    harness.elements['ethiclens-fullscreen-gate'] = element(
        'ethiclens-fullscreen-gate'
    );
    harness.runIntervals();
    assert.equal(
        harness.bodyClasses.has('ethiclens-fullscreen-gate-armed'),
        true
    );
});

test('ready with stable:false shows the gate before the first stable state', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    assert.equal(harness.hasGate(), true);
    assert.equal(harness.sdk.subscribers.length, 1);
});

test('available:false with a ready overlay shows the gate', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    harness.sdk.setState({
        available: false,
        fullscreen: false,
        stable: false,
        native: false
    });
    assert.equal(harness.hasGate(), true);
});

test('a late subscription reads an already stable fullscreen state', () => {
    const harness = loadMonitor({
        state: {available: true, fullscreen: true, stable: true, native: false}
    });
    harness.emit('overlay_ready');
    assert.equal(harness.hasGate(), false);
    assert.equal(harness.sdk.subscribers.length, 1);
});

test('re-injecting the SDK resubscribes after the next ready signal', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    assert.equal(harness.hasGate(), true);
    const oldSubscribers = harness.sdk.subscribers;
    const next = harness.replaceSdk({
        available: true,
        fullscreen: false,
        stable: false,
        native: false
    });
    harness.emit('overlay_ready');
    assert.equal(oldSubscribers.length, 0);
    assert.equal(next.subscribers.length, 1);
});

test('repeated ready does not repaint the gate or steal focus', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    harness.sdk.setState({
        available: true,
        fullscreen: true,
        stable: true,
        native: false
    });
    assert.equal(harness.hasGate(), false);
    const title = harness.elements['ethiclens-fullscreen-gate-title'];
    title.focused = false;
    harness.emit('overlay_ready');
    assert.equal(harness.hasGate(), false);
    assert.equal(title.focused, false);
});

test('presence-ready shows the gate and subscribes without initPromise', () => {
    const harness = loadMonitor({overlayNode: true});
    harness.runIntervals();
    assert.equal(harness.hasGate(), true);
    assert.equal(harness.sdk.subscribers.length, 1);
});

test('a new session on an already-ready overlay resubscribes', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    harness.emit('session_ended', {reason: 'finished'});
    harness.emit('proctoring_ready', {
        sessionId: 'block-1',
        roomName: 'room-1',
        timestamp: Date.now()
    });
    assert.equal(harness.hasGate(), true);
    assert.equal(harness.sdk.subscribers.length, 1);
});

test('skip hides the gate and a stable fullscreen re-arms once', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    harness.elements['ethiclens-fullscreen-gate-skip'].listeners.click();
    assert.equal(harness.hasGate(), false);
    harness.sdk.setState({
        available: true,
        fullscreen: true,
        stable: true,
        native: true
    });
    assert.equal(harness.storage.get('ethiclens-fullscreen-skipped-3-block-1'), '0');
    harness.sdk.setState({
        available: true,
        fullscreen: true,
        stable: true,
        native: true
    });
    assert.equal(harness.storage.get('ethiclens-fullscreen-skipped-3-block-1'), '0');
});

test('a native bootstrap marker avoids the gate until windowed state arrives', () => {
    const harness = loadMonitor({nativeKey: true});
    harness.emit('overlay_ready');
    assert.equal(harness.hasGate(), false);
    harness.sdk.setState({
        available: true,
        fullscreen: false,
        stable: true,
        native: false
    });
    assert.equal(harness.hasGate(), true);
    assert.equal(harness.storage.get('ethiclens-fullscreen-native-3-block-1'), '0');
});

test('an ended session ignores later unavailable state', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    harness.emit('session_ended', {reason: 'finished'});
    harness.sdk.setState({
        available: false,
        fullscreen: false,
        stable: false,
        native: false
    });
    assert.equal(harness.hasGate(), false);
});

test('the gate integrity interval restores a hidden gate', () => {
    const harness = loadMonitor();
    harness.emit('overlay_ready');
    const gate = harness.elements['ethiclens-fullscreen-gate'];
    gate.style.display = 'none';
    harness.runIntervals();
    assert.notEqual(gate.style.display, 'none');
});

test('same-document quiz hash does not mark a document navigation', () => {
    const harness = loadMonitor();
    harness.click('https://moodle.test/mod/quiz/attempt.php?attempt=1#question-1');

    assert.equal(
        harness.messages.some((item) => item.type === 'tab2_navigating_away'),
        false,
    );
});

test('same-document popstate does not mark a document navigation', () => {
    const harness = loadMonitor();
    harness.popstate();

    assert.equal(
        harness.messages.some((item) => item.type === 'tab2_navigating_away'),
        false,
    );
});

test('a real question-page link still marks navigation', () => {
    const harness = loadMonitor();
    harness.click('https://moodle.test/mod/quiz/attempt.php?attempt=1&page=2');

    assert.equal(
        harness.messages.some((item) => item.type === 'tab2_navigating_away'),
        true,
    );
});

test('navigation snapshot projects the SDK fullscreen state without DOM reads', () => {
    const harness = loadMonitor({
        state: {available: true, fullscreen: true, stable: true, native: true}
    });
    let domReads = 0;
    Object.defineProperty(harness.document, 'fullscreenElement', {
        configurable: true,
        get() {
            domReads++;
            return {};
        }
    });
    harness.navigateAway();
    const message = harness.messages.find((item) => item.type === 'tab2_navigating_away');
    assert.ok(message, 'navigation message missing');
    assert.equal(message.data.snapshot.fullscreen, true);
    assert.equal(message.data.snapshot.fullscreenMode, 'native');
    assert.equal(domReads, 0);
});

test('navigation snapshot distinguishes API fullscreen and windowed state', () => {
    const api = loadMonitor({
        state: {available: true, fullscreen: true, stable: true, native: false}
    });
    api.navigateAway();
    const apiMessage = api.messages.find((item) => item.type === 'tab2_navigating_away');
    assert.equal(apiMessage.data.snapshot.fullscreen, true);
    assert.equal(apiMessage.data.snapshot.fullscreenMode, 'api');

    const windowed = loadMonitor({
        state: {available: true, fullscreen: false, stable: true, native: false}
    });
    windowed.navigateAway();
    const windowedMessage = windowed.messages.find((item) => item.type === 'tab2_navigating_away');
    assert.equal(windowedMessage.data.snapshot.fullscreen, false);
    assert.equal(windowedMessage.data.snapshot.fullscreenMode, 'unknown');
});

test('navigation snapshot omits fullscreen when the SDK state is unavailable', () => {
    const harness = loadMonitor({
        state: {available: false, fullscreen: false, stable: false, native: false}
    });
    harness.navigateAway();
    const message = harness.messages.find((item) => item.type === 'tab2_navigating_away');
    assert.ok(message, 'navigation message missing');
    assert.equal(Object.prototype.hasOwnProperty.call(message.data.snapshot, 'fullscreen'), false);
    assert.equal(Object.prototype.hasOwnProperty.call(message.data.snapshot, 'fullscreenMode'), false);
    assert.equal(message.data.snapshot.geometry.width, 1280);
});

test('a bfcache restore is not treated as a closed tab', () => {
    const harness = loadMonitor();
    const start = harness.messages.length;

    harness.pageHide(true);
    const afterHide = harness.messages.slice(start);
    assert.ok(
        afterHide.some((message) => message.type === 'tab2_navigating_away'),
        'expected tab2_navigating_away on bfcache pagehide'
    );
    assert.ok(
        !afterHide.some((message) => message.type === 'tab2_unloading'),
        'bfcache pagehide must not look like a real unload'
    );

    harness.pageShow(true);
    const afterShow = harness.messages.slice(start + afterHide.length);
    const ready = afterShow.find((message) => message.type === 'tab2_ready');
    assert.ok(ready, 'expected tab2_ready after bfcache restore');
    assert.equal(ready.data.restored, true);
    assert.ok(
        afterShow.some(
            (message) => message.type === 'tab2_presence'
                && message.data.restored === true
        ),
        'expected restored presence after bfcache restore'
    );
});

test('a real pagehide still announces tab2_unloading', () => {
    const harness = loadMonitor();
    const start = harness.messages.length;

    harness.pageHide(false);

    assert.ok(
        harness.messages.slice(start).some(
            (message) => message.type === 'tab2_unloading'
        ),
        'expected tab2_unloading on a real unload'
    );
});
