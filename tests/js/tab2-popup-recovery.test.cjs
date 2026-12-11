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
const recovery = require('../../amd/src/tab2-popup-recovery.js');

const liveCases = [
    ['https://moodle.test/mod/quiz/attempt.php', true],
    ['https://moodle.test/mod/quiz/attempt.php?attempt=1&cmid=2', true],
    ['https://moodle.test/moodle/mod/quiz/attempt.php?attempt=1', true],
    ['/mod/quiz/attempt.php', true],
    ['https://moodle.test/mod/quiz/summary.php?attempt=1', true],
    ['https://moodle.test/mod/quiz/review.php?attempt=1', true],
    ['https://moodle.test/mod/quiz/startattempt.php?cmid=2', false],
    ['https://moodle.test/login/index.php?wantsurl=%2Fmod%2Fquiz%2Fattempt.php', false],
    ['https://moodle.test/moodle/login/index.php', false],
    ['https://sso.example.com/auth/login', false],
    ['about:blank', false],
    ['', false],
    [null, false],
    [undefined, false],
    [42, false]
];

test('live quiz surface predicate only accepts monitored quiz pages', () => {
    for (const [value, expected] of liveCases) {
        assert.equal(
            recovery.isLiveQuizAttemptHref(value),
            expected,
            `unexpected isLiveQuizAttemptHref for ${String(value)}`
        );
    }
});

test('recoverable predicate accepts any loaded non-quiz page', () => {
    for (const [value] of liveCases) {
        const expected = typeof value === 'string'
            && value !== ''
            && value !== 'about:blank'
            && !recovery.isLiveQuizAttemptHref(value);
        assert.equal(
            recovery.isRecoverablePopupHref(value),
            expected,
            `unexpected isRecoverablePopupHref for ${String(value)}`
        );
    }
});

test('a Moodle login popup is recoverable and not a live quiz surface', () => {
    const login = 'https://moodle.test/login/index.php?wantsurl=%2Fmod%2Fquiz%2Fattempt.php';
    assert.equal(recovery.isLiveQuizAttemptHref(login), false);
    assert.equal(recovery.isRecoverablePopupHref(login), true);
});

test('a live attempt popup is never recoverable', () => {
    const attempt = 'https://moodle.test/mod/quiz/attempt.php?attempt=1&cmid=2';
    assert.equal(recovery.isLiveQuizAttemptHref(attempt), true);
    assert.equal(recovery.isRecoverablePopupHref(attempt), false);
});

test('isPopupRecoverable handles closed, blank and cross-origin popups', () => {
    assert.equal(recovery.isPopupRecoverable(null), false);
    assert.equal(recovery.isPopupRecoverable({closed: true}), false);
    assert.equal(
        recovery.isPopupRecoverable({
            closed: false,
            location: {
                get href() {
                    throw new Error('cross-origin');
                }
            }
        }),
        true,
        'an unreadable location cannot be a same-origin live quiz surface'
    );
    assert.equal(
        recovery.isPopupRecoverable({closed: false, location: {href: 'about:blank'}}),
        false
    );
    assert.equal(
        recovery.isPopupRecoverable({
            closed: false,
            location: {href: 'https://moodle.test/login/index.php'}
        }),
        true
    );
    assert.equal(
        recovery.isPopupRecoverable({
            closed: false,
            location: {href: 'https://moodle.test/mod/quiz/attempt.php?attempt=1'}
        }),
        false
    );
});

test('a popup that moves from login to a live attempt stops being recoverable', () => {
    const popup = {
        closed: false,
        location: {href: 'https://moodle.test/login/index.php'}
    };
    assert.equal(recovery.isPopupRecoverable(popup), true);
    popup.location.href = 'https://moodle.test/mod/quiz/attempt.php?attempt=1';
    assert.equal(recovery.isPopupRecoverable(popup), false);
});
