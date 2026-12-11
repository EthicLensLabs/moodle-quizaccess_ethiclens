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

function slice(source, startMarker, endMarker) {
    const start = source.indexOf(startMarker);
    assert.notEqual(start, -1, `missing start marker: ${startMarker}`);
    const end = source.indexOf(endMarker, start);
    assert.notEqual(end, -1, `missing end marker: ${endMarker}`);
    return source.slice(start, end);
}

test('proctoring.js requires the popup recovery module', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    assert.match(
        source,
        /'quizaccess_ethiclens\/tab2-popup-recovery'/,
        'the recovery predicate must be an AMD dependency'
    );
    assert.match(
        source,
        /function\(uuid, Tab2PopupHref, Tab2PopupRecovery,/,
        'the recovery module must be bound to Tab2PopupRecovery'
    );
});

test('reserveQuizPopup does not focus a recoverable popup', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const reserve = slice(
        source,
        'function reserveQuizPopup(config)',
        'function recoverQuizPopupReference(config)'
    );
    const recoverableAt = reserve.indexOf('isQuizPopupRecoverable(popup)');
    const focusAt = reserve.indexOf('focusQuizPopup(popup)');
    assert.notEqual(recoverableAt, -1, 'reserve must classify the popup');
    assert.notEqual(focusAt, -1, 'reserve must still focus normal popups');
    assert.ok(recoverableAt < focusAt, 'recoverable must be computed before focus');
    assert.match(
        reserve,
        /if \(!recoverable\) \{\s*focusQuizPopup\(popup\);/,
        'focus must be skipped for a recoverable popup'
    );
    assert.match(reserve, /recoverable: recoverable/, 'reserve must return the flag');
});

test('openQuizPopupForSession recovers a reserved popup immediately', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const flow = slice(
        source,
        'function openQuizPopupForSession(',
        '// BroadcastChannel setup.'
    );
    assert.match(
        flow,
        /if \(reserved && reserved\.popup && !reserved\.popup\.closed\s*&& isQuizPopupRecoverable\(reserved\.popup\)\)/,
        'a recoverable reserved popup must be detected'
    );
    assert.match(flow, /openFreshOrFocusLaunched\(reserved, true\)/);
});

test('reserveQuizPopup re-homes a cross-origin recoverable popup', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const reserve = slice(
        source,
        'function reserveQuizPopup(config)',
        'function recoverQuizPopupReference(config)'
    );
    assert.match(
        reserve,
        /!canAccessPopupSessionStorage\(popup\)/,
        'cross-origin storage must be detected'
    );
    assert.match(
        reserve,
        /rehomeCrossOriginQuizPopup\(popup, config\)/,
        'the cross-origin popup must be re-homed'
    );
    assert.match(
        reserve,
        /crossOriginReset: true/,
        'the reservation must be finalized after ready'
    );
    assert.match(reserve, /tabInstanceId: ''/, 'identity is written after re-home');
    // The re-home path must return before the normal instance/liveness block.
    const rehomeAt = reserve.indexOf('rehomeCrossOriginQuizPopup(popup, config)');
    const writeAt = reserve.indexOf('writeTab2InstanceId(popup, config, instanceId)');
    assert.notEqual(rehomeAt, -1, 're-home call not found');
    assert.notEqual(writeAt, -1, 'instance write not found');
    assert.ok(rehomeAt < writeAt, 're-home must return before the instance write');
});

test('re-homing a cross-origin popup navigates without close or window.open', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const rehome = slice(
        source,
        'function rehomeCrossOriginQuizPopup(',
        'function writeQuizPopupHoldingPage('
    );
    const stopAt = rehome.indexOf('stopTab2LivenessObserver');
    const navigateAt = rehome.indexOf('popup.location.replace(config.popupHoldingUrl)');
    assert.notEqual(stopAt, -1, 'the old observer must be stopped');
    assert.notEqual(navigateAt, -1, 'the existing window must be navigated');
    assert.ok(
        stopAt < navigateAt,
        'stopping the observer must precede the intentional navigation'
    );
    assert.match(rehome, /tab2LivenessStartedPopup = null;/);
    assert.doesNotMatch(rehome, /popup\.close\(/, 'must not close the popup');
    assert.doesNotMatch(rehome, /QUIZ_POPUP_NAME/, 'must not open a new window');
});

test('a cross-origin reservation is finalized after ready in order', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const flow = slice(
        source,
        'function openQuizPopupForSession(',
        '// BroadcastChannel setup.'
    );
    const finalize = slice(
        flow,
        'var finalizeCrossOriginReset = function(',
        '// A cross-origin popup was re-homed during the preflight click.'
    );
    const accessAt = finalize.indexOf('canAccessPopupSessionStorage(current.popup)');
    const writeAt = finalize.indexOf('writeTab2InstanceId(current.popup, config, instanceId)');
    const attachAt = finalize.indexOf('openFreshOrFocusLaunched(');
    assert.notEqual(accessAt, -1, 'must wait for same-origin access');
    assert.notEqual(writeAt, -1, 'must write the popup identity');
    assert.notEqual(attachAt, -1, 'must attach liveness and navigate');
    assert.ok(accessAt < writeAt, 'access check must precede the identity write');
    assert.ok(writeAt < attachAt, 'identity write must precede liveness/navigation');
    assert.match(
        finalize,
        /window\.setTimeout\(function\(\) \{\s*finalizeCrossOriginReset\(current, tries \+ 1\);/,
        'must retry briefly while the navigation commits'
    );
    assert.match(flow, /if \(reserved && reserved\.crossOriginReset\)/);
    assert.match(flow, /if \(current\.crossOriginReset\)/);
});

test('the probe result is re-evaluated for recoverability', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const flow = slice(
        source,
        'probeTab2Alive(channel, sessionId).then(function(status) {',
        '}).catch(function(probeErr) {'
    );
    assert.match(
        flow,
        /if \(isQuizPopupRecoverable\(current\.popup\)\)/,
        'recoverability must be re-checked after the probe'
    );
    assert.match(flow, /openFreshOrFocusLaunched\(current, true\)/);
    // Lesson #29 guardrail: between the inconclusive probe log and the
    // loaded-popup focus branch there must be no navigation. A loaded live
    // attempt page is focused, never reloaded.
    const inconclusiveAt = flow.indexOf('Tab 2 probe inconclusive');
    assert.notEqual(inconclusiveAt, -1, 'inconclusive branch not found');
    const focusBranchAt = flow.indexOf('if (!current.created)', inconclusiveAt);
    assert.ok(focusBranchAt > inconclusiveAt, 'loaded-popup focus branch not found');
    const beforeFocus = flow.slice(inconclusiveAt, focusBranchAt);
    assert.doesNotMatch(beforeFocus, /navigateQuizPopup\s*\(/);
    assert.doesNotMatch(beforeFocus, /openFreshOrFocusLaunched\s*\(/);
    assert.match(
        flow.slice(focusBranchAt),
        /if \(!current\.created\) \{[\s\S]*?focusQuizPopup\(current\.popup\)/
    );
});

test('openFreshOrFocusLaunched can be forced past the same-session focus', () => {
    const source = fs.readFileSync(sourcePath, 'utf8');
    const flow = slice(
        source,
        'var openFreshOrFocusLaunched = function(',
        'if (reserved && reserved.popup'
    );
    assert.match(flow, /function\(current, force\)/, 'the helper must accept force');
    assert.match(
        flow,
        /if \(!force && sameSession && !current\.created\)/,
        'force must bypass the same-session focus short-circuit'
    );
});
