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

namespace quizaccess_ethiclens;

/**
 * PHPUnit tests for the quiz access subplugin backup and restore.
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversNothing
 */
final class backup_restore_test extends \advanced_testcase {
    /**
     * Back up one quiz activity and extract the backup into the temp area.
     *
     * @param int $cmid Quiz course module id.
     * @param bool $userinfo Whether to include user data.
     * @return string Backup id.
     */
    private function backup_quiz(int $cmid, bool $userinfo = true): string {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $backupid = 'ethiclens-backup-' . uniqid();
        $bc = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        foreach ($bc->get_plan()->get_tasks() as $task) {
            if ($task instanceof \backup_activity_task) {
                $task->get_setting('userinfo')->set_value($userinfo);
            }
        }
        $bc->execute_plan();

        $results = $bc->get_results();
        $file = $results['backup_destination'];
        $packer = get_file_packer('application/vnd.moodle.backup');
        $file->extract_to_pathname($packer, $CFG->dataroot . '/temp/backup/' . $backupid);
        $bc->destroy();

        return $backupid;
    }

    /**
     * Back up a whole course and extract the backup into the temp area.
     *
     * @param \stdClass $course Course record.
     * @param bool $userinfo Whether to include user data.
     * @return string Backup id.
     */
    private function backup_course(\stdClass $course, bool $userinfo = true): string {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $backupid = 'ethiclens-course-backup-' . uniqid();
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        foreach ($bc->get_plan()->get_tasks() as $task) {
            if ($task instanceof \backup_activity_task) {
                $task->get_setting('userinfo')->set_value($userinfo);
            }
        }
        $bc->execute_plan();

        $results = $bc->get_results();
        $file = $results['backup_destination'];
        $packer = get_file_packer('application/vnd.moodle.backup');
        $file->extract_to_pathname($packer, $CFG->dataroot . '/temp/backup/' . $backupid);
        $bc->destroy();

        return $backupid;
    }

    /**
     * Restore a backup into the given course, adding its contents.
     *
     * @param \stdClass $course Course record.
     * @param string $backupid Backup id.
     * @param bool $userinfo Whether to restore user data.
     */
    private function restore_quiz(\stdClass $course, string $backupid, bool $userinfo = true): void {
        global $USER;

        $rc = new \restore_controller(
            $backupid,
            $course->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_CURRENT_ADDING
        );
        foreach ($rc->get_plan()->get_tasks() as $task) {
            if ($task instanceof \restore_activity_task) {
                $task->get_setting('userinfo')->set_value($userinfo);
            }
        }
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
    }

    /**
     * Insert one execution-history row.
     *
     * @param int $quizid Quiz id.
     * @param string $runkey Opaque run key.
     * @param string $status active, closed or an invalid value.
     * @param string|null $sessionid Backend run UUID.
     * @param int|null $closedat Closed timestamp.
     */
    private function create_execution(
        int $quizid,
        string $runkey,
        string $status,
        ?string $sessionid = null,
        ?int $closedat = null
    ): void {
        global $DB;

        $now = time();
        $DB->insert_record('quizaccess_ethiclens_exec', (object) [
            'quizid' => $quizid,
            'run_key' => $runkey,
            'status' => $status,
            'active_quizid' => $status === 'active' ? $quizid : null,
            'timecreated' => $now,
            'timemodified' => $now,
            'session_id' => $sessionid,
            'closed_at' => $closedat,
        ]);
    }

    /**
     * Duplicating a quiz keeps the EthicLens settings.
     */
    public function test_backup_restore_preserves_settings(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'Backup Quiz',
        ]);
        $DB->insert_record('quizaccess_ethiclens', (object) [
            'quizid' => $quiz->id,
            'enabled' => 1,
            'pii_format' => 'username',
            'practice_mode' => 1,
            'require_fullscreen' => 1,
        ]);

        $backupid = $this->backup_quiz($quiz->cmid);
        $this->restore_quiz($course, $backupid);

        $restoredquiz = $DB->get_record_sql(
            'SELECT * FROM {quiz} WHERE course = ? ORDER BY id DESC',
            [$course->id],
            IGNORE_MULTIPLE
        );

        $original = $DB->get_record('quizaccess_ethiclens', ['quizid' => $quiz->id], '*', MUST_EXIST);
        $restored = $DB->get_record('quizaccess_ethiclens', ['quizid' => $restoredquiz->id], '*', MUST_EXIST);

        $this->assertEquals($original->enabled, $restored->enabled);
        $this->assertEquals($original->pii_format, $restored->pii_format);
        $this->assertEquals($original->practice_mode, $restored->practice_mode);
        $this->assertEquals($original->require_fullscreen, $restored->require_fullscreen);
    }

    /**
     * Execution history travels with user data and keeps its state.
     */
    public function test_backup_restore_preserves_execution_history(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'History Quiz',
        ]);
        $DB->insert_record('quizaccess_ethiclens', (object) [
            'quizid' => $quiz->id,
            'enabled' => 1,
            'pii_format' => 'fullname',
            'practice_mode' => 0,
            'require_fullscreen' => 0,
        ]);

        $closedsession = '11111111-1111-1111-1111-111111111111';
        $activesession = '22222222-2222-2222-2222-222222222222';
        $this->create_execution($quiz->id, 'closedRunKey123', 'closed', $closedsession, time() - 60);
        $this->create_execution($quiz->id, 'activeRunKey123', 'active', $activesession);
        $this->create_execution($quiz->id, 'weirdStatusKey1', 'weird');

        $backupid = $this->backup_quiz($quiz->cmid, true);
        $this->restore_quiz($course, $backupid, true);

        $restoredquiz = $DB->get_record_sql(
            'SELECT * FROM {quiz} WHERE course = ? ORDER BY id DESC',
            [$course->id],
            IGNORE_MULTIPLE
        );
        $rows = $DB->get_records(
            'quizaccess_ethiclens_exec',
            ['quizid' => $restoredquiz->id],
            'run_key ASC',
            'run_key, status, active_quizid, session_id, closed_at, timecreated, timemodified'
        );

        $this->assertCount(3, $rows);
        $this->assertArrayHasKey('activeRunKey123', $rows);
        $this->assertArrayHasKey('closedRunKey123', $rows);
        $this->assertArrayHasKey('weirdStatusKey1', $rows);

        $active = $rows['activeRunKey123'];
        $this->assertEquals('active', $active->status);
        $this->assertEquals($restoredquiz->id, $active->active_quizid);
        $this->assertEquals($activesession, $active->session_id);

        $closed = $rows['closedRunKey123'];
        $this->assertEquals('closed', $closed->status);
        $this->assertNull($closed->active_quizid);
        $this->assertEquals($closedsession, $closed->session_id);
        $this->assertNotEmpty($closed->closed_at);

        $weird = $rows['weirdStatusKey1'];
        $this->assertEquals('closed', $weird->status);
        $this->assertNull($weird->active_quizid);

        $this->assertEquals('activeRunKey123', execution_manager::get_active($restoredquiz->id)->run_key);
        $this->assertEquals(
            'activeRunKey123',
            execution_manager::get_or_create_active($restoredquiz->id)->run_key
        );
    }

    /**
     * Without user data, execution history is not backed up or restored.
     */
    public function test_backup_restore_without_userinfo_skips_execution_history(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'No Userinfo History Quiz',
        ]);
        $DB->insert_record('quizaccess_ethiclens', (object) [
            'quizid' => $quiz->id,
            'enabled' => 1,
            'pii_format' => 'fullname',
            'practice_mode' => 0,
            'require_fullscreen' => 0,
        ]);
        $this->create_execution($quiz->id, 'closedRunKey123', 'closed', null, time() - 60);

        $backupid = $this->backup_quiz($quiz->cmid, false);
        $this->restore_quiz($course, $backupid, false);

        $restoredquiz = $DB->get_record_sql(
            'SELECT * FROM {quiz} WHERE course = ? ORDER BY id DESC',
            [$course->id],
            IGNORE_MULTIPLE
        );

        $this->assertFalse(
            $DB->record_exists('quizaccess_ethiclens_exec', ['quizid' => $restoredquiz->id])
        );
    }

    /**
     * A restore without user data skips history even if the backup has it.
     */
    public function test_restore_without_userinfo_skips_execution_history(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'Restore Gate History Quiz',
        ]);
        $DB->insert_record('quizaccess_ethiclens', (object) [
            'quizid' => $quiz->id,
            'enabled' => 1,
            'pii_format' => 'fullname',
            'practice_mode' => 0,
            'require_fullscreen' => 0,
        ]);
        $this->create_execution($quiz->id, 'closedRunKey123', 'closed', null, time() - 60);

        $backupid = $this->backup_quiz($quiz->cmid, true);
        $this->restore_quiz($course, $backupid, false);

        $restoredquiz = $DB->get_record_sql(
            'SELECT * FROM {quiz} WHERE course = ? ORDER BY id DESC',
            [$course->id],
            IGNORE_MULTIPLE
        );

        $this->assertFalse(
            $DB->record_exists('quizaccess_ethiclens_exec', ['quizid' => $restoredquiz->id])
        );
    }

    /**
     * A course backup and restore keeps the EthicLens settings.
     */
    public function test_course_backup_restore_preserves_settings(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'Course Backup Quiz',
        ]);
        $DB->insert_record('quizaccess_ethiclens', (object) [
            'quizid' => $quiz->id,
            'enabled' => 1,
            'pii_format' => 'idnumber',
            'practice_mode' => 1,
            'require_fullscreen' => 0,
        ]);

        $backupid = $this->backup_course($course);
        $target = $generator->create_course();
        $this->restore_quiz($target, $backupid);

        $restoredquiz = $DB->get_record_sql(
            'SELECT * FROM {quiz} WHERE course = ? ORDER BY id DESC',
            [$target->id],
            IGNORE_MULTIPLE
        );

        $original = $DB->get_record('quizaccess_ethiclens', ['quizid' => $quiz->id], '*', MUST_EXIST);
        $restored = $DB->get_record('quizaccess_ethiclens', ['quizid' => $restoredquiz->id], '*', MUST_EXIST);

        $this->assertEquals($original->enabled, $restored->enabled);
        $this->assertEquals($original->pii_format, $restored->pii_format);
        $this->assertEquals($original->practice_mode, $restored->practice_mode);
        $this->assertEquals($original->require_fullscreen, $restored->require_fullscreen);
    }

    /**
     * A quiz without EthicLens settings does not gain a restored row.
     */
    public function test_backup_restore_without_settings_keeps_no_row(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'No Settings Quiz',
        ]);

        $backupid = $this->backup_quiz($quiz->cmid);
        $this->restore_quiz($course, $backupid);

        $restoredquiz = $DB->get_record_sql(
            'SELECT * FROM {quiz} WHERE course = ? ORDER BY id DESC',
            [$course->id],
            IGNORE_MULTIPLE
        );

        $this->assertFalse($DB->record_exists('quizaccess_ethiclens', ['quizid' => $restoredquiz->id]));
    }
}
