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
 * Builds the ephemeral PII map (real names) for a quiz's LiveKit identities.
 *
 * Shared by the live supervisor flow (`monitor_redirect.php`) and the closed-run
 * review flow (`executions.php`) so both resolve names identically from the
 * per-quiz `pii_format` setting.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

namespace quizaccess_ethiclens;

/**
 * PII map builder.
 */
class student_names {
    /**
     * Build the `student-{id}` / `student-{id}-mobile` => display name map.
     *
     * Returns an empty array when the quiz is configured as anonymous.
     *
     * @param \context $context The quiz module context.
     * @param int $quizid The quiz id.
     * @param \stdClass|\cm_info $cm The quiz course module, used to respect groups.
     * @return array<string, string>
     */
    public static function for_quiz(\context $context, int $quizid, $cm): array {
        global $DB;

        $pasettings = $DB->get_record('quizaccess_ethiclens', ['quizid' => $quizid]);
        $piiformat = $pasettings ? $pasettings->pii_format : pii_format::DEFAULT;

        if ($piiformat === 'anonymous') {
            return [];
        }

        // Respect separate groups: a supervisor who cannot access all groups
        // only receives the roster of their active group. Moodle auto-selects
        // the first group the supervisor belongs to; when they belong to no
        // group, send nothing rather than leaking the whole course roster.
        $groupid = 0;
        $groupmode = groups_get_activity_groupmode($cm);
        if ($groupmode == SEPARATEGROUPS && !has_capability('moodle/site:accessallgroups', $context)) {
            $groupid = (int) groups_get_activity_group($cm, true);
            if ($groupid === 0) {
                return [];
            }
        }

        // Get all active enrolled users who can attempt the quiz.
        // Moodle's fullname() requires all name fields to avoid debugging notices.
        $fields = 'u.id, u.username, u.idnumber, u.firstname, u.lastname, ' .
                  'u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename';

        $users = get_enrolled_users($context, 'mod/quiz:attempt', $groupid, $fields, '', 0, 0, true);

        $names = [];
        foreach ($users as $u) {
            $name = '';
            switch ($piiformat) {
                case 'lastnamefirstname':
                    $name = $u->lastname . ', ' . $u->firstname;
                    break;
                case 'username':
                    $name = $u->username;
                    break;
                case 'id':
                    $name = (string) $u->id;
                    break;
                case 'idnumber':
                    $name = !empty($u->idnumber) ? $u->idnumber : (string) $u->id;
                    break;
                case 'fullname':
                default:
                    $name = fullname($u);
                    break;
            }
            $names["student-{$u->id}"] = $name;
            // Also map mobile identities just in case.
            $names["student-{$u->id}-mobile"] = get_string('student_mobile_suffix', 'quizaccess_ethiclens', $name);
        }

        return $names;
    }
}
