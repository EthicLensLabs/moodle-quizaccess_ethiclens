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
 * Backup instructions for the EthicLens quiz access subplugin.
 *
 * @package     quizaccess_ethiclens
 * @category    backup
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/quiz/backup/moodle2/backup_mod_quiz_access_subplugin.class.php');

/**
 * Backup instructions for the EthicLens quiz access subplugin.
 *
 * Stores the per-quiz proctoring settings so a duplicated, imported or
 * restored quiz keeps the supervision configuration chosen by the teacher.
 */
class backup_quizaccess_ethiclens_subplugin extends backup_mod_quiz_access_subplugin {
    /**
     * Define the quiz subplugin structure.
     *
     * @return backup_subplugin_element
     */
    protected function define_quiz_subplugin_structure() {
        parent::define_quiz_subplugin_structure();

        $quizid = backup::VAR_ACTIVITYID;

        $subplugin = $this->get_subplugin_element();
        $subpluginwrapper = new backup_nested_element($this->get_recommended_name());
        $settings = new backup_nested_element('quizaccess_ethiclens', null, [
            'enabled',
            'pii_format',
            'practice_mode',
            'require_fullscreen',
        ]);

        $subplugin->add_child($subpluginwrapper);
        $subpluginwrapper->add_child($settings);
        $settings->set_source_table('quizaccess_ethiclens', ['quizid' => $quizid]);

        // Execution history links to backend alerts and evidence, so it is
        // only carried when the administrator includes user data. The
        // restore subplugin preserves the active/closed state.
        if ($this->get_setting_value('userinfo')) {
            $executions = new backup_nested_element('ethiclens_executions');
            $execution = new backup_nested_element('quizaccess_ethiclens_exec', null, [
                'run_key',
                'status',
                'session_id',
                'timecreated',
                'timemodified',
                'closed_at',
            ]);

            $subpluginwrapper->add_child($executions);
            $executions->add_child($execution);
            $execution->set_source_table('quizaccess_ethiclens_exec', ['quizid' => $quizid]);
        }

        return $subplugin;
    }
}
