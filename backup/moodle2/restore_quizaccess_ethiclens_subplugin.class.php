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
 * Restore instructions for the EthicLens quiz access subplugin.
 *
 * @package     quizaccess_ethiclens
 * @category    backup
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/quiz/backup/moodle2/restore_mod_quiz_access_subplugin.class.php');

/**
 * Restore instructions for the EthicLens quiz access subplugin.
 *
 * Recreates the per-quiz proctoring settings against the restored quiz.
 */
class restore_quizaccess_ethiclens_subplugin extends restore_mod_quiz_access_subplugin {
    /**
     * Define the quiz subplugin structure.
     *
     * @return array
     */
    protected function define_quiz_subplugin_structure() {
        $paths = [];

        $path = $this->get_pathfor('/quizaccess_ethiclens');
        $paths[] = new restore_path_element('quizaccess_ethiclens', $path);

        $path = $this->get_pathfor('/ethiclens_executions/quizaccess_ethiclens_exec');
        $paths[] = new restore_path_element('quizaccess_ethiclens_exec', $path);

        return $paths;
    }

    /**
     * Restore the EthicLens settings for a quiz.
     *
     * @param array $data Data from the backup file.
     */
    public function process_quizaccess_ethiclens($data) {
        global $DB;

        $data = (object) $data;
        $data->quizid = $this->get_new_parentid('quiz');
        unset($data->id);

        $DB->insert_record('quizaccess_ethiclens', $data);
    }

    /**
     * Restore one EthicLens execution-history row.
     *
     * History is only restored when the backup includes user data and the
     * restore target is the same Moodle site. The active/closed state is
     * preserved: an active row stays active against the new quiz, unless the
     * target quiz already has an active execution, in which case it is
     * restored as closed to keep the one-active-per-quiz invariant.
     *
     * Deduplication is intentionally per (quizid, run_key). Only privileged
     * administrators can restore user data, and restoring the same run_key
     * into a different quiz is a legitimate recovery workflow (for example,
     * restoring a nightly backup into a new course before copying parts back).
     * The local unique key is a per-quiz dedup, not an authorization boundary;
     * the backend scopes runs by run_key. Two quizzes may therefore hold the
     * same run_key, and the accepted worst case is that a session could see
     * participants from both quizzes.
     *
     * @param array $data Data from the backup file.
     */
    public function process_quizaccess_ethiclens_exec($data) {
        global $DB;

        if (!$this->get_setting_value('userinfo') || !$this->task->is_samesite()) {
            return;
        }

        $newquizid = (int) $this->get_new_parentid('quiz');
        if ($newquizid <= 0) {
            return;
        }

        $data = (object) $data;
        $runkey = (string) ($data->run_key ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $runkey)) {
            return;
        }

        $sessionid = isset($data->session_id) && $data->session_id !== ''
            ? (string) $data->session_id
            : null;
        if ($sessionid !== null && strlen($sessionid) > 36) {
            return;
        }

        if (
            $DB->record_exists('quizaccess_ethiclens_exec', [
            'quizid' => $newquizid,
            'run_key' => $runkey,
            ])
        ) {
            return;
        }

        $status = (string) ($data->status ?? '');
        if (
            $status !== \quizaccess_ethiclens\execution_manager::STATUS_ACTIVE
            && $status !== \quizaccess_ethiclens\execution_manager::STATUS_CLOSED
        ) {
            $status = \quizaccess_ethiclens\execution_manager::STATUS_CLOSED;
        }

        $activequizid = null;
        if ($status === \quizaccess_ethiclens\execution_manager::STATUS_ACTIVE) {
            if ($DB->record_exists('quizaccess_ethiclens_exec', ['active_quizid' => $newquizid])) {
                // Keep the target quiz's live execution and store the restored
                // row as closed history instead of aborting on the unique key.
                $status = \quizaccess_ethiclens\execution_manager::STATUS_CLOSED;
                if (empty($data->closed_at)) {
                    $data->closed_at = !empty($data->timemodified) ? (int) $data->timemodified : time();
                }
                debugging(
                    'EthicLens restore: active execution slot already used; restoring as closed.',
                    DEBUG_DEVELOPER
                );
            } else {
                $activequizid = $newquizid;
            }
        }

        $record = (object) [
            'quizid' => $newquizid,
            'run_key' => $runkey,
            'status' => $status,
            'active_quizid' => $activequizid,
            'timecreated' => (int) ($data->timecreated ?? 0),
            'timemodified' => (int) ($data->timemodified ?? 0),
            'session_id' => $sessionid,
            'closed_at' => !empty($data->closed_at) ? (int) $data->closed_at : null,
        ];

        $DB->insert_record('quizaccess_ethiclens_exec', $record);
    }
}
