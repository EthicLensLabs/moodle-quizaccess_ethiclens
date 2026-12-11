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
 * EthicLens — UUID generation for plugin alert event ids.
 *
 * Prefers crypto.randomUUID() and falls back to crypto.getRandomValues() for
 * browsers that support Web Crypto but not randomUUID() (for example Safari
 * 14.1 and Chrome/Edge 90). All supported browsers expose getRandomValues().
 *
 * @module     quizaccess_ethiclens/uuid
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    var HEX = '0123456789abcdef';

    /**
     * Build an RFC 4122 v4 UUID from 16 random bytes.
     *
     * @param {Uint8Array} bytes - Random bytes.
     * @returns {string} UUID string.
     */
    function uuidFromBytes(bytes) {
        bytes[6] = (bytes[6] % 16) + 64;
        bytes[8] = (bytes[8] % 64) + 128;

        var uuid = '';
        for (var i = 0; i < 16; i++) {
            if (i === 4 || i === 6 || i === 8 || i === 10) {
                uuid += '-';
            }
            uuid += HEX[Math.floor(bytes[i] / 16)] + HEX[bytes[i] % 16];
        }
        return uuid;
    }

    /**
     * Return a UUID v4 string using Web Crypto.
     *
     * @returns {string} UUID string.
     * @throws {Error} When Web Crypto is unavailable.
     */
    function safeRandomUUID() {
        var cryptoObj = typeof window !== 'undefined' ? window.crypto : null;

        if (cryptoObj && typeof cryptoObj.randomUUID === 'function') {
            return cryptoObj.randomUUID();
        }

        if (cryptoObj && typeof cryptoObj.getRandomValues === 'function') {
            var bytes = new Uint8Array(16);
            cryptoObj.getRandomValues(bytes);
            return uuidFromBytes(bytes);
        }

        throw new Error('Web Crypto getRandomValues is required to generate alert ids');
    }

    return {
        safeRandomUUID: safeRandomUUID
    };
});
