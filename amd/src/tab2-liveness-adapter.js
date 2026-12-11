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
 * EthicLens Moodle AMD module.
 *
 * @module quizaccess_ethiclens/tab2-liveness-adapter
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global module */
//
// Minimal plugin-side adapter for the SDK-owned Tab-2 liveness observer.
// It keeps capability checks and the fail-closed UI testable without loading
// the whole proctoring module into a VM.
(function(root, factory) {
    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.EthicLensTab2LivenessAdapter = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    var hasCapabilities = function(api) {
        return Boolean(
            api
            && api.capabilities
            && api.capabilities.tab2Liveness === true
            && typeof api.startTab2LivenessObserver === 'function'
            && typeof api.notifyTab2Liveness === 'function'
            && typeof api.stopTab2LivenessObserver === 'function'
        );
    };

    var failClosedTab2Liveness = function(options) {
        var opts = options || {};
        var doc = opts.document || null;
        var panel = opts.panel || (
            doc && typeof doc.getElementById === 'function'
                ? doc.getElementById(opts.panelId || 'ethiclens-active-session')
                : null
        );
        var continueButton = opts.continueButton || (
            doc && typeof doc.getElementById === 'function'
                ? doc.getElementById('pa-continue-btn')
                : null
        );
        var title = opts.title || '';
        var message = opts.message || '';
        var reloadLabel = opts.reloadLabel || '';

        if (panel) {
            panel.style.display = '';
            panel.textContent = title + '\n' + message + '\n' + reloadLabel;
            if (typeof panel.setAttribute === 'function') {
                panel.setAttribute('role', 'alert');
            }
        }
        if (continueButton) {
            continueButton.disabled = true;
        }
        if (opts.channel && typeof opts.channel.postMessage === 'function') {
            opts.channel.postMessage({
                type: 'session_ended',
                reason: 'liveness_unavailable',
                title: title,
                message: message,
                reloadLabel: reloadLabel,
                timestamp: Date.now()
            });
        }

        return {
            visible: Boolean(panel),
            continueDisabled: Boolean(continueButton && continueButton.disabled),
            shellLocked: Boolean(opts.channel),
            error: opts.error || null
        };
    };

    var startTab2LivenessSafely = function(options) {
        var opts = options || {};
        if (!hasCapabilities(opts.api)) {
            failClosedTab2Liveness(opts);
            return false;
        }
        try {
            opts.api.startTab2LivenessObserver(opts.observerOptions);
            return true;
        } catch (error) {
            failClosedTab2Liveness({
                document: opts.document,
                panel: opts.panel,
                continueButton: opts.continueButton,
                channel: opts.channel,
                title: opts.title,
                message: opts.message,
                reloadLabel: opts.reloadLabel,
                error: error
            });
            return false;
        }
    };

    return {
        hasCapabilities: hasCapabilities,
        failClosedTab2Liveness: failClosedTab2Liveness,
        startTab2LivenessSafely: startTab2LivenessSafely
    };
}));
