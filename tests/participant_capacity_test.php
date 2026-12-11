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
 * Unit tests for the participant_capacity estimator (ADR-0025).
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversDefaultClass \quizaccess_ethiclens\participant_capacity
 */
final class participant_capacity_test extends \advanced_testcase {
    /**
     * Counts active enrolments holding mod/quiz:attempt (teachers excluded).
     *
     * @covers ::potential_student_count
     */
    public function test_counts_attempt_capable_students(): void {
        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $student1 = $generator->create_user();
        $student2 = $generator->create_user();
        $teacher = $generator->create_user();
        $generator->enrol_user($student1->id, $course->id, 'student');
        $generator->enrol_user($student2->id, $course->id, 'student');
        $generator->enrol_user($teacher->id, $course->id, 'editingteacher');

        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'Capacity Quiz',
        ]);

        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $student1->id);

        // Editing teachers do not hold mod/quiz:attempt by default.
        $this->assertEquals(2, participant_capacity::potential_student_count($quizobj));
    }

    /**
     * A group availability restriction shrinks the potential population.
     *
     * @covers ::potential_student_count
     */
    public function test_group_availability_restriction_shrinks_count(): void {
        global $DB;

        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $student1 = $generator->create_user();
        $student2 = $generator->create_user();
        $generator->enrol_user($student1->id, $course->id, 'student');
        $generator->enrol_user($student2->id, $course->id, 'student');

        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'Restricted Quiz',
        ]);

        // Restrict the quiz to a group that only student1 belongs to.
        $group = $generator->create_group(['courseid' => $course->id]);
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $student1->id]);

        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $course->id, false, MUST_EXIST);
        $DB->set_field('course_modules', 'availability', json_encode((object) [
            'op' => '&',
            'c' => [(object) ['type' => 'group', 'id' => (int) $group->id]],
            'showc' => [false],
        ]), ['id' => $cm->id]);
        rebuild_course_cache($course->id, true);

        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $student1->id);

        $this->assertEquals(1, participant_capacity::potential_student_count($quizobj));
    }

    /**
     * Repeated calls are served from the cache.
     *
     * @covers ::potential_student_count
     */
    public function test_result_is_cached(): void {
        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');

        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'Cached Quiz',
        ]);

        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $student->id);

        $this->assertEquals(1, participant_capacity::potential_student_count($quizobj));

        // Enrolling another student must not change the cached snapshot.
        $extra = $generator->create_user();
        $generator->enrol_user($extra->id, $course->id, 'student');
        $this->assertEquals(1, participant_capacity::potential_student_count($quizobj));
    }
}
