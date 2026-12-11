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

test('the plugin has no local Tab-2 liveness clock or timers', () => {
    const sources = [
        path.join(pluginRoot, 'amd', 'src', 'proctoring.js'),
        path.join(pluginRoot, 'amd', 'src', 'tab2-liveness-bridge.js')
    ].map((file) => fs.readFileSync(file, 'utf8'));

    const banned = [
        'tab2LastPresenceAt',
        'tab2WatchdogTimer',
        'startTab2PresenceWatchdog',
        'tab2WakeProbeHandler',
        'tab2PresenceResumeAt',
        'tab2UnloadingConfirmTimer',
        'tab2NavigationTimer',
        'tab2PopupProbeTimer',
        'tab2UnloadingPending',
        'tab2ClosedAlertLatched',
        'TAB2_PRESENCE_TIMEOUT_MS',
        'TAB2_UNLOADING_CONFIRM_MS',
        'TAB2_SOFT_NAV_GRACE_MS',
        'TAB2_NAVIGATION_CONFIRM_MS',
        'TAB2_WATCHDOG_INTERVAL_MS',
        'TAB2_POPUP_PROBE_INTERVAL_MS'
    ];

    for (const source of sources) {
        for (const token of banned) {
            assert.equal(
                source.includes(token),
                false,
                `do not reintroduce ${token}; the SDK liveness observer owns the clock and timers`
            );
        }
    }

    const bridge = sources[1];
    assert.equal(bridge.includes('setInterval'), false);
    assert.equal(bridge.includes('setTimeout'), false);
});
