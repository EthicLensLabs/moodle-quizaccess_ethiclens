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
const episodeModule = require('../../amd/src/monitor-overlay-episode.js');

function makeStorage() {
    const values = new Map();
    return {
        values,
        getItem: (key) => values.has(key) ? values.get(key) : null,
        setItem: (key, value) => values.set(key, String(value)),
        removeItem: (key) => values.delete(key)
    };
}

function makeEpisode(storage, start = 1000) {
    let clock = start;
    return {
        episode: episodeModule.create({
            storage,
            quizId: 3,
            now: () => clock
        }),
        advance: (ms) => {
            clock += ms;
        }
    };
}

test('persists one failed episode and one recovered duration', () => {
    const storage = makeStorage();
    const {episode, advance} = makeEpisode(storage);
    episode.setBlockId('block-1');
    assert.equal(episode.beginFailure(), 1000);
    assert.equal(episode.beginFailure(), 1000);
    episode.markAlertSent();
    advance(45000);
    assert.equal(episode.recovery(), 45000);
    assert.equal(storage.values.size, 0);
});

test('restores a failed episode after reload without re-alerting', () => {
    const storage = makeStorage();
    const first = makeEpisode(storage);
    first.episode.setBlockId('block-1');
    first.episode.beginFailure();
    first.episode.markAlertSent();

    const second = makeEpisode(storage, 5000);
    second.episode.setBlockId('block-1');
    assert.equal(second.episode.hasFailure(), true);
    assert.equal(second.episode.wasAlertSent(), true);
    assert.equal(second.episode.beginFailure(), 1000);
});

test('clears old block keys when a new block id is adopted', () => {
    const storage = makeStorage();
    const first = makeEpisode(storage);
    first.episode.setBlockId('block-1');
    first.episode.beginFailure();
    first.episode.markAlertSent();
    const oldKeys = Array.from(storage.values.keys());
    first.episode.setBlockId('block-2');
    assert.equal(oldKeys.every((key) => !storage.values.has(key)), true);
});

test('does not write keys without a block id', () => {
    const storage = makeStorage();
    const {episode} = makeEpisode(storage);
    episode.setBlockId('');
    episode.beginFailure();
    episode.markAlertSent();
    assert.equal(storage.values.size, 0);
});

test('keeps the episode in memory without sessionStorage', () => {
    const {episode, advance} = makeEpisode(null);
    episode.setBlockId('block-1');
    episode.beginFailure();
    episode.markAlertSent();
    advance(1000);
    assert.equal(episode.recovery(), 1000);
});
