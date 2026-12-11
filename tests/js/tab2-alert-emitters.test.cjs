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

test('monitor.js emits only the allowlisted monitor-owned Tab-2 alert types', () => {
    const source = fs.readFileSync(
        path.join(__dirname, '..', '..', 'amd', 'src', 'monitor.js'),
        'utf8'
    );
    const emitted = new Set(
        Array.from(
            source.matchAll(/sendMessage\('student_alert',\s*\{[\s\S]*?alarmType:\s*'([^']+)'/g),
            (match) => match[1]
        )
    );

    assert.deepEqual(
        Array.from(emitted).sort(),
        ['fullscreen_skipped', 'tab2_overlay_failed', 'tab2_overlay_recovered']
    );

    const emitCalls = source.match(/sendMessage\('student_alert'/g) || [];
    assert.equal(
        emitCalls.length,
        3,
        'monitor.js must emit only the three allowlisted Tab-2 alert types'
    );
    assert.equal(
        /sendMessage\('student_alert',\s*\{[\s\S]*?alarmType:\s*[A-Za-z_$]/.test(source),
        false,
        'monitor.js must not emit a dynamic student_alert type'
    );
});
