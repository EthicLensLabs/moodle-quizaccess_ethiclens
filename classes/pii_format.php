<?php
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
 * Canonical student name (PII) format options.
 *
 * Single source of truth for the per-quiz `pii_format` selector and the
 * site-wide `default_pii_format` setting, so both stay in sync.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

namespace quizaccess_ethiclens;

/**
 * PII format catalogue and site default resolver.
 */
class pii_format {
    /** @var string Fallback format when none is configured. */
    const DEFAULT = 'fullname';

    /** @var string[] Valid format keys, in display order. */
    const TYPES = ['fullname', 'lastnamefirstname', 'username', 'idnumber', 'id', 'anonymous'];

    /**
     * Return the select options (value => human-readable label).
     *
     * @return array<string, string>
     */
    public static function options(): array {
        $options = [];
        foreach (self::TYPES as $type) {
            $options[$type] = get_string('pii_format_' . $type, 'quizaccess_ethiclens');
        }
        return $options;
    }

    /**
     * Resolve the site-wide default PII format.
     *
     * Falls back to {@see self::DEFAULT} when the setting is unset or holds an
     * unknown value, so callers always get a valid format.
     *
     * @return string
     */
    public static function site_default(): string {
        $value = get_config('quizaccess_ethiclens', 'default_pii_format');
        return in_array($value, self::TYPES, true) ? $value : self::DEFAULT;
    }
}
