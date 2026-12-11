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

const sourcePath = path.join(__dirname, '..', '..', 'amd', 'src', 'proctoring.js');

test('Tab-2 bridge notify returns the SDK acceptance boolean', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const start = source.indexOf('tab2LivenessBridge = Tab2LivenessBridge.create({');
    assert.notEqual(start, -1, 'bridge creation block not found');
    const end = source.indexOf('\n            });', start);
    assert.notEqual(end, -1, 'bridge creation block end not found');
    const block = source.slice(start, end);

    assert.match(
        block,
        /return api\.notifyTab2Liveness\(event\) === true;/,
        'bridge callback must return the SDK result as a strict boolean'
    );
    assert.match(
        block,
        /return false;/,
        'bridge callback must fail closed when the SDK API is unavailable'
    );
    assert.doesNotMatch(
        block,
        /^\s*api\.notifyTab2Liveness\(event\);\s*$/m,
        'bridge callback must not discard the SDK result'
    );
});
