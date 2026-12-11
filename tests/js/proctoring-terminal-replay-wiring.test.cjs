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

function readSource() {
    return fs.readFileSync(sourcePath, 'utf8');
}

test('proctoring depends on the terminal-replay helper', () => {
    assert.match(
        readSource(),
        /'quizaccess_ethiclens\/tab2-terminal-replay'/,
        'proctoring must import the terminal-replay helper'
    );
});

test('the channel answers Tab-2 probes with the retained terminal state', () => {
    const source = readSource();
    assert.match(
        source,
        /if \(terminalSessionEnd\) \{\s*replayTerminalToChannel\(channel, msg\);\s*return;/,
        'channel.onmessage must replay and stop handling once a terminal state is retained'
    );
    assert.match(
        source,
        /channel\.onmessage = function\(event\)/,
        'the terminal gate must live inside the Tab-1 channel handler'
    );
});

test('terminal ends retain the payload instead of dropping the channel', () => {
    const source = readSource();
    const retains = source.match(/retainTerminalSessionEnd\(config\.quizId,/g) || [];
    assert.ok(
        retains.length >= 2,
        'both the generic session end and the completed path must retain the terminal payload'
    );
    assert.match(
        source,
        /sdkInitStarted = true;[\s\S]*?resetTerminalSessionEnd\(\);/,
        'a new session must clear any retained terminal state before rebuilding the channel'
    );
});
