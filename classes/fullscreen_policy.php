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
 * Site-wide default for the per-quiz fullscreen requirement.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

namespace quizaccess_ethiclens;

/**
 * Resolves the site-wide default of the Tab 2 fullscreen gate.
 */
class fullscreen_policy {
    /** @var int Fallback value when the site setting is not configured. */
    const DEFAULT = 1;

    /**
     * Resolve the site-wide fullscreen default for new quizzes.
     *
     * Falls back to {@see self::DEFAULT} when the setting has never been
     * saved, so new quizzes keep the historical enabled-by-default behaviour.
     *
     * @return int 1 when fullscreen is required by default, 0 otherwise.
     */
    public static function site_default(): int {
        $value = get_config('quizaccess_ethiclens', 'default_require_fullscreen');
        if ($value === false || $value === null) {
            return self::DEFAULT;
        }

        return !empty($value) ? 1 : 0;
    }
}
