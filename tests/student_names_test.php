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
 * Unit tests for the ephemeral student roster builder.
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversDefaultClass \quizaccess_ethiclens\student_names
 */
final class student_names_test extends \advanced_testcase {
    /**
     * Build a quiz with a persisted EthicLens settings row.
     *
     * @param \stdClass $course Course record.
     * @param string $piiformat PII format.
     * @return array{quiz: \stdClass, cm: \cm_info, context: \context_module}
     */
    private function build_quiz(\stdClass $course, string $piiformat = 'fullname'): array {
        global $DB;

        $generator = $this->getDataGenerator();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'Roster Quiz',
        ]);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $course->id, false, MUST_EXIST);

        $DB->insert_record('quizaccess_ethiclens', (object) [
            'quizid' => $quiz->id,
            'enabled' => 1,
            'pii_format' => $piiformat,
            'practice_mode' => 0,
            'require_fullscreen' => 0,
        ]);

        return [
            'quiz' => $quiz,
            'cm' => $cm,
            'context' => \context_module::instance($cm->id),
        ];
    }

    /**
     * Anonymous quizzes never build a roster.
     *
     * @covers ::for_quiz
     */
    public function test_anonymous_quiz_returns_empty_roster(): void {
        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $quiz = $this->build_quiz($course, 'anonymous');

        $this->setUser($student);
        $this->assertSame([], student_names::for_quiz($quiz['context'], $quiz['quiz']->id, $quiz['cm']));
    }

    /**
     * Separate groups return only active members of the current group.
     *
     * @covers ::for_quiz
     */
    public function test_separate_groups_filter_active_members(): void {
        global $DB;

        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $groupa = $generator->create_group(['courseid' => $course->id]);
        $groupb = $generator->create_group(['courseid' => $course->id]);

        $student1 = $generator->create_user();
        $student2 = $generator->create_user();
        $student3 = $generator->create_user();
        $generator->enrol_user($student1->id, $course->id, 'student');
        $generator->enrol_user($student2->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $generator->enrol_user($student3->id, $course->id, 'student');

        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $student1->id]);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $student2->id]);
        $generator->create_group_member(['groupid' => $groupb->id, 'userid' => $student3->id]);

        $quiz = $this->build_quiz($course);
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $quiz['cm']->id]);
        rebuild_course_cache($course->id, true);
        $cm = get_coursemodule_from_id('quiz', $quiz['cm']->id, 0, false, MUST_EXIST);

        $this->setUser($student1);
        $names = student_names::for_quiz($quiz['context'], $quiz['quiz']->id, $cm);

        $this->assertArrayHasKey('student-' . $student1->id, $names);
        $this->assertArrayNotHasKey('student-' . $student2->id, $names);
        $this->assertArrayNotHasKey('student-' . $student3->id, $names);
    }

    /**
     * Separate groups without a selected group send nothing.
     *
     * @covers ::for_quiz
     */
    public function test_separate_groups_without_group_returns_empty(): void {
        global $DB;

        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $student = $generator->create_user();
        $outsider = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $generator->enrol_user($outsider->id, $course->id, 'student');

        $quiz = $this->build_quiz($course);
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $quiz['cm']->id]);
        rebuild_course_cache($course->id, true);
        $cm = get_coursemodule_from_id('quiz', $quiz['cm']->id, 0, false, MUST_EXIST);

        $this->setUser($outsider);
        $this->assertSame([], student_names::for_quiz($quiz['context'], $quiz['quiz']->id, $cm));
    }

    /**
     * Users who can access all groups receive the whole active roster.
     *
     * @covers ::for_quiz
     */
    public function test_access_all_groups_returns_every_active_member(): void {
        global $DB;

        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $groupa = $generator->create_group(['courseid' => $course->id]);
        $groupb = $generator->create_group(['courseid' => $course->id]);

        $student1 = $generator->create_user();
        $student2 = $generator->create_user();
        $student3 = $generator->create_user();
        $generator->enrol_user($student1->id, $course->id, 'student');
        $generator->enrol_user($student2->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $generator->enrol_user($student3->id, $course->id, 'student');

        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $student1->id]);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $student2->id]);
        $generator->create_group_member(['groupid' => $groupb->id, 'userid' => $student3->id]);

        $quiz = $this->build_quiz($course);
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $quiz['cm']->id]);
        rebuild_course_cache($course->id, true);
        $cm = get_coursemodule_from_id('quiz', $quiz['cm']->id, 0, false, MUST_EXIST);

        $this->setAdminUser();
        $names = student_names::for_quiz($quiz['context'], $quiz['quiz']->id, $cm);

        $this->assertArrayHasKey('student-' . $student1->id, $names);
        $this->assertArrayNotHasKey('student-' . $student2->id, $names);
        $this->assertArrayHasKey('student-' . $student3->id, $names);
    }
}
