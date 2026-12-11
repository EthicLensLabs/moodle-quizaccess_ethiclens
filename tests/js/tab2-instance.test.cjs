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
const instance = require('../../amd/src/tab2-instance.js');

const newId = () => 'generated-id';

test('uses the SDK contract key format', () => {
    assert.equal(instance.storageKey(42), 'ethiclens-tab2-instance-42');
});

test('reuses the id of a live same-origin popup', () => {
    assert.deepEqual(instance.resolve('live-id', false, newId), {
        id: 'live-id',
        write: false
    });
});

test('generates an id for a new popup', () => {
    assert.deepEqual(instance.resolve('', true, newId), {
        id: 'generated-id',
        write: true
    });
});

test('generates an id for a live popup without an id', () => {
    assert.deepEqual(instance.resolve('', false, newId), {
        id: 'generated-id',
        write: true
    });
});

test('never rewrites an id on a live popup', () => {
    const result = instance.resolve('live-id', false, () => {
        throw new Error('must not generate a replacement id');
    });
    assert.deepEqual(result, {id: 'live-id', write: false});
});
