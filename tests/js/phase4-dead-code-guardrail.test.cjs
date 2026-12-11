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

const pluginRoot = path.resolve(__dirname, '..', '..');
const amdSrc = path.join(pluginRoot, 'amd', 'src');

function stripComments(source) {
    return source
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/(^|[^:])\/\/.*$/gm, '$1');
}

function readSources() {
    return fs.readdirSync(amdSrc)
        .filter((name) => name.endsWith('.js'))
        .map((name) => ({
            name,
            source: stripComments(fs.readFileSync(path.join(amdSrc, name), 'utf8'))
        }));
}

const detectorNames = /\b(isFullscreenLike|getFullscreenElement|displayModeFullscreen|geometryFullscreen|isSafariBrowser|isKnownFullscreenBrowser)\b/;

test('the plugin does not ship the old liveness reducer', () => {
    assert.equal(fs.existsSync(path.join(amdSrc, 'tab2-liveness.js')), false);
    assert.equal(
        fs.existsSync(path.join(pluginRoot, 'amd', 'build', 'tab2-liveness.min.js')),
        false
    );
    const proctoring = fs.readFileSync(path.join(amdSrc, 'proctoring.js'), 'utf8');
    assert.equal(proctoring.includes("'quizaccess_ethiclens/tab2-liveness'"), false);
});

test('amd/src contains no fullscreen detector implementation', () => {
    for (const {name, source} of readSources()) {
        assert.equal(
            detectorNames.test(source),
            false,
            `${name} reintroduced a fullscreen detector`
        );
    }
});

test('amd/src has no fullscreen DOM access', () => {
    for (const {name, source} of readSources()) {
        assert.equal(
            (source.match(/document\.fullscreenElement/g) || []).length,
            0,
            `${name} reintroduced fullscreenElement access`
        );
        assert.equal(
            (source.match(/webkitFullscreenElement|mozFullScreenElement|msFullscreenElement/g) || []).length,
            0,
            `${name} reintroduced vendor fullscreen access`
        );
        assert.equal(
            /matchMedia\(['"]\(display-mode: fullscreen\)/.test(source),
            false,
            `${name} reintroduced display-mode detection`
        );
    }
});

test('navigation snapshot projects the SDK fullscreen state', () => {
    const monitor = stripComments(
        fs.readFileSync(path.join(amdSrc, 'monitor.js'), 'utf8')
    );
    assert.equal(
        monitor.includes('getFullscreenState'),
        true,
        'monitor must project the SDK fullscreen state into the snapshot'
    );
});
