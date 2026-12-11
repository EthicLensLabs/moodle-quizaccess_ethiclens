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
 * Estimates how many students could attempt a quiz in one proctoring session.
 *
 * Backs the teacher guardrail rendered by `rule.php` when the potential
 * candidate count exceeds the platform's per-session student cap (ADR-0025).
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

namespace quizaccess_ethiclens;

use mod_quiz\quiz_settings;

/**
 * Potential candidate count for the per-session capacity guardrail.
 */
class participant_capacity {
    /** @var string MUC component. */
    const CACHE_COMPONENT = 'quizaccess_ethiclens';

    /** @var string MUC area (see db/caches.php). */
    const CACHE_AREA = 'capacity';

    /** @var int Cache TTL in seconds; keeps repeated teacher page views cheap. */
    const CACHE_TTL = 300;

    /**
     * Count the users who could potentially attempt the quiz in one session.
     *
     * The population is: active enrolments holding `mod/quiz:attempt`,
     * intersected with Moodle's conditional-availability user-list filter
     * (group/grouping/profile), so a quiz restricted to a group counts only
     * that group. Date/grade/completion conditions are intentionally ignored
     * ("potential" over the whole window) which can only over-count, i.e. the
     * warning stays conservative (ADR-0025).
     *
     * The quiz group mode (Separate/Visible) is deliberately NOT applied: it
     * does not gate attempts in core, so it must not shrink the estimate.
     *
     * @param quiz_settings $quizobj Quiz settings.
     * @return int Number of potential students.
     */
    public static function potential_student_count(quiz_settings $quizobj): int {
        $cache = self::get_cache();
        $key = self::cache_key($quizobj);

        if ($cache !== null) {
            $cached = $cache->get($key);
            if ($cached !== false && $cached !== null) {
                return (int) $cached;
            }
        }

        $count = self::compute($quizobj);

        if ($cache !== null) {
            $cache->set($key, $count);
        }

        return $count;
    }

    /**
     * Compute the potential student count (uncached).
     *
     * @param quiz_settings $quizobj Quiz settings.
     * @return int Number of potential students.
     */
    private static function compute(quiz_settings $quizobj): int {
        $context = $quizobj->get_context();

        // Fast path: one COUNT over active enrolments with the attempt capability.
        $count = count_enrolled_users($context, 'mod/quiz:attempt', 0, true);

        $cm = $quizobj->get_cm();
        // Moodle 4.2 returns the raw course-module record (stdClass) here,
        // while later versions return a cm_info. The availability API requires
        // cm_info, so normalise across versions.
        if (!($cm instanceof \cm_info)) {
            $cm = get_fast_modinfo((int) $cm->course)->get_cm((int) $cm->id);
        }
        if (empty($cm->availability)) {
            return $count;
        }

        // Only pay for the availability filter when a user-list condition
        // (group/grouping/profile) actually applies. This returns '' when the
        // restrictions are only date/grade/completion, which do not reduce the
        // potential population.
        $info = new \core_availability\info_module($cm);
        $usersql = $info->get_user_list_sql(true);
        if ($usersql[0] === '') {
            return $count;
        }

        // Intersect the eligible enrolments with the availability filter. This
        // runs no per-user queries (the tree filters the passed list in bulk).
        $users = get_enrolled_users($context, 'mod/quiz:attempt', 0, 'u.id', null, 0, 0, true);
        $eligible = [];
        foreach ($users as $user) {
            $eligible[$user->id] = $user;
        }

        return count($info->filter_user_list($eligible));
    }

    /**
     * Build the MUC cache key for a quiz.
     *
     * Keyed by quiz id and the availability JSON so a restriction change
     * invalidates the entry even before the TTL expires.
     *
     * @param quiz_settings $quizobj Quiz settings.
     * @return string Cache key.
     */
    private static function cache_key(quiz_settings $quizobj): string {
        $cm = $quizobj->get_cm();
        return 'q' . $quizobj->get_quizid() . '_' . md5((string) ($cm->availability ?? ''));
    }

    /**
     * Get the MUC cache, or null when the definition is unavailable.
     *
     * @return \cache|null
     */
    private static function get_cache(): ?\cache {
        try {
            return \cache::make(self::CACHE_COMPONENT, self::CACHE_AREA);
        } catch (\Exception $e) {
            return null;
        }
    }
}
