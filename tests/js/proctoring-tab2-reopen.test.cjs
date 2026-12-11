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

test('Continue quiz reports the popup reopen before the ready/navigation flow', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const reserveAt = source.indexOf('var reserved = reserveQuizPopup(config);');
    const reopenAt = source.indexOf(
        'markTab2Reopened(sessionScope.sessionId, reserved.tabInstanceId);',
        reserveAt
    );
    const readyAt = source.indexOf('openQuizPopupForSession(', reopenAt);
    assert.notEqual(reserveAt, -1, 'Continue quiz reservation not found');
    assert.notEqual(reopenAt, -1, 'Continue quiz must report tab2_reopened');
    assert.notEqual(readyAt, -1, 'Continue quiz ready/navigation branch not found');
    assert.ok(reopenAt < readyAt, 'reopen must be reported before navigation');
});

test('markTab2Reopened is module-scoped and forwards through the bridge', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const start = source.indexOf('function markTab2Reopened(sessionId, tabInstanceId) {');
    const end = source.indexOf('\n    }', start);
    assert.notEqual(start, -1, 'markTab2Reopened definition not found');
    assert.notEqual(end, -1, 'markTab2Reopened definition end not found');
    const body = source.slice(start, end);
    assert.match(body, /tab2LivenessBridge\.markReopened\(sessionId, tabInstanceId\)/);
});

test('Adjustment focus leaves the popup-open budget to Continue quiz', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const start = source.indexOf('onFocusQuizPopup: function() {');
    const end = source.indexOf('onPreflightComplete: function()', start);
    assert.notEqual(start, -1, 'onFocusQuizPopup block not found');
    assert.notEqual(end, -1, 'onPreflightComplete boundary not found');
    const body = source.slice(start, end);
    const reopenAt = body.indexOf('quizPopupReopen();');
    const recoverAt = body.indexOf('recoverQuizPopupReference(config)');
    assert.notEqual(reopenAt, -1, 'onFocusQuizPopup must call quizPopupReopen');
    assert.notEqual(recoverAt, -1, 'onFocusQuizPopup must keep the recovery fallback');
    assert.ok(
        reopenAt < recoverAt,
        'quizPopupReopen must run before recoverQuizPopupReference so the ' +
        'recovery probe does not consume the single window.open() allowance'
    );
});
