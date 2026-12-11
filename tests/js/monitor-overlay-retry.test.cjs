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
const retry = require('../../amd/src/monitor-overlay-retry.js');

test('the retry policy exposes a three-attempt cycle and its timers', () => {
    assert.equal(retry.MAX_ATTEMPTS, 3);
    assert.equal(retry.POLL_MAX_ATTEMPTS, 30);
    assert.equal(retry.POLL_INTERVAL_MS, 500);
    assert.equal(retry.AUTO_RETRY_MS, 1000);
    assert.equal(retry.pollTimeoutMs(), 15000);
});

test('three failures reinject twice, then wait one second for a new cycle', () => {
    let attempts = retry.resetAttempts();
    const steps = [];
    for (let index = 0; index < 3; index++) {
        const step = retry.failureStep(attempts);
        attempts = step.attempts;
        steps.push(step);
    }
    assert.deepEqual(steps, [
        {attempts: 1, shouldReinject: true, retryDelayMs: 500},
        {attempts: 2, shouldReinject: true, retryDelayMs: 500},
        {attempts: 3, shouldReinject: false, retryDelayMs: 1000}
    ]);
    assert.equal(attempts, retry.MAX_ATTEMPTS);
});

test('a new cycle resets the counter and reuses the first step', () => {
    const firstCycle = retry.failureStep(2);
    assert.equal(firstCycle.attempts, 3);
    assert.equal(firstCycle.shouldReinject, false);

    const reset = retry.resetAttempts();
    assert.equal(reset, 0);
    assert.deepEqual(retry.failureStep(reset), {
        attempts: 1,
        shouldReinject: true,
        retryDelayMs: 500
    });
});

test('the counter never exceeds the cap or schedules a fourth reinjection', () => {
    const capped = retry.failureStep(retry.MAX_ATTEMPTS);
    assert.deepEqual(capped, {
        attempts: retry.MAX_ATTEMPTS,
        shouldReinject: false,
        retryDelayMs: retry.AUTO_RETRY_MS
    });
});

test('one failed episode alerts once but reinjects twice', () => {
    let attempts = retry.resetAttempts();
    let alerts = 0;
    let reinjections = 0;
    const delays = [];
    for (let index = 0; index < retry.MAX_ATTEMPTS; index++) {
        const step = retry.failureStep(attempts);
        attempts = step.attempts;
        if (step.attempts === 1) {
            alerts++;
        }
        if (step.shouldReinject) {
            reinjections++;
        }
        delays.push(step.retryDelayMs);
    }
    assert.equal(alerts, 1);
    assert.equal(reinjections, 2);
    assert.deepEqual(delays, [500, 500, 1000]);
    assert.equal(attempts, retry.MAX_ATTEMPTS);
});
