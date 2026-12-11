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

const pluginRoot = path.join(__dirname, '..', '..');
const source = fs.readFileSync(
    path.join(pluginRoot, 'amd', 'src', 'proctoring.js'),
    'utf8'
);

test('the plugin no longer ships the Tab-1 reducer', () => {
    assert.equal(
        fs.existsSync(path.join(pluginRoot, 'amd', 'src', 'tab1-focus-observer.js')),
        false,
        'the Tab-1 reducer must live in the SDK'
    );
    assert.equal(
        fs.existsSync(path.join(pluginRoot, 'amd', 'build', 'tab1-focus-observer.min.js')),
        false,
        'the Tab-1 reducer build artifact must not be reintroduced'
    );
});

test('amd/src does not reintroduce SDK-owned focus alert names', () => {
    const amdSrc = path.join(pluginRoot, 'amd', 'src');
    for (const name of fs.readdirSync(amdSrc).filter((entry) => entry.endsWith('.js'))) {
        const amdSource = fs.readFileSync(path.join(amdSrc, name), 'utf8');
        assert.equal(
            /\b(tab_switch|window_unfocused)(_recovered)?\b/.test(amdSource),
            false,
            `${name} reintroduced an SDK-owned focus alert`
        );
    }
});

test('the plugin does not forward the retired preflight reentry flag', () => {
    assert.equal(source.includes('preflightReentry'), false);
    assert.equal(source.includes('preflight_reentry'), false);
});

test('early focus observer warns when it cannot arm', () => {
    assert.equal(source.includes('Tab-1 early focus observer not armed'), true);
    assert.equal(source.includes('armEarlyFocusObserver'), true);
    assert.equal(source.includes('!holdingObservationRequested'), true);
});

test('the plugin delegates Tab-1 detection to the SDK', () => {
    assert.equal(source.includes('Tab1FocusObserver.'), false);
    assert.equal(
        source.includes("'quizaccess_ethiclens/tab1-focus-observer'"),
        false
    );
    assert.equal(source.includes('tab1ObserverState'), false);
    assert.equal(source.includes('tab1ObserverTimer'), false);
    assert.equal(source.includes('tab1GeometryHandoffTimer'), false);
    assert.equal(source.includes('sampleTab1FocusObserver'), false);
    assert.equal(source.includes('emitTab1FocusAlert'), false);
    assert.equal(source.includes('outerWidth'), false);
    assert.equal(source.includes('screenX'), false);
    assert.equal(source.includes('startTab1Observer'), true);
    assert.equal(source.includes('notifyTab1Observer'), true);
});

test('opening focus grace is limited to newly reserved popups', () => {
    const matches = source.match(/options\.graceMs = 0;/g) || [];
    assert.equal(
        matches.length,
        2,
        'both holding and attempt observer options need the no-grace fallback'
    );
});

test('the plugin checks the Tab-1 observer capability before starting', () => {
    assert.equal(source.includes('capabilities.tab1Observer'), true);
});

test('navigation lifecycles delegate to the SDK bridge', () => {
    assert.equal(source.includes('startTab2NavigationPending'), false);
    assert.equal(source.includes('notifyNavigationStarted'), false);
    assert.equal(source.includes('notifyNavigationCancelled'), false);
    assert.equal(source.includes('tab1ObserverTimer'), false);
    assert.equal(source.includes('tab2LivenessBridge.markSoftNavigation'), true);
    assert.equal(source.includes('tab2LivenessBridge.markUnloading'), true);
});
test('navigation snapshot forwarding lives in the SDK bridge', () => {
    const bridge = fs.readFileSync(
        path.join(pluginRoot, 'amd', 'src', 'tab2-liveness-bridge.js'),
        'utf8'
    );
    assert.equal(bridge.includes('snapshot: snapshot || null'), true);
    assert.equal(source.includes('tab2LivenessBridge.markSoftNavigation'), true);
    assert.equal(bridge.includes('reset: function()'), true);
});
