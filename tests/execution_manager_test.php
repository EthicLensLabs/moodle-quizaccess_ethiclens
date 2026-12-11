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
 * Tests for the execution table manager (ADR-0016 run_key authority).
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

namespace quizaccess_ethiclens;

/**
 * Execution manager tests.
 *
 * @covers \quizaccess_ethiclens\execution_manager
 */
final class execution_manager_test extends \advanced_testcase {
    /**
     * Create a quiz (with its course) for the tests.
     *
     * @return \stdClass
     */
    private function create_quiz(): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        return $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
    }

    /**
     * Generate a run_key of the expected length and charset.
     */
    public function test_generate_run_key_format(): void {
        $key = execution_manager::generate_run_key();
        $this->assertSame(execution_manager::RUN_KEY_MAX_LENGTH, strlen($key));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32}$/', $key);
    }

    /**
     * Two run_keys must differ (CSPRNG).
     */
    public function test_generate_run_key_is_random(): void {
        $keys = [];
        for ($i = 0; $i < 20; $i++) {
            $keys[] = execution_manager::generate_run_key();
        }
        $this->assertSame(count($keys), count(array_unique($keys)));
    }

    /**
     * get_or_create_active is idempotent per quiz.
     */
    public function test_get_or_create_active_is_idempotent(): void {
        $this->resetAfterTest();
        $quiz = $this->create_quiz();

        $first = execution_manager::get_or_create_active($quiz->id);
        $second = execution_manager::get_or_create_active($quiz->id);

        $this->assertEquals($first->id, $second->id);
        $this->assertSame($first->run_key, $second->run_key);
        $this->assertSame(execution_manager::STATUS_ACTIVE, $first->status);
    }

    /**
     * Only one active execution per quiz (unique active_quizid).
     */
    public function test_only_one_active_per_quiz(): void {
        global $DB;
        $this->resetAfterTest();
        $quiz = $this->create_quiz();

        execution_manager::get_or_create_active($quiz->id);

        $this->expectException(\dml_write_exception::class);
        $DB->insert_record(execution_manager::TABLE, (object) [
            'quizid' => $quiz->id,
            'run_key' => execution_manager::generate_run_key(),
            'status' => execution_manager::STATUS_ACTIVE,
            'active_quizid' => $quiz->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * rotate_run_key closes the previous active execution and creates a new one.
     */
    public function test_rotate_run_key_closes_previous_and_creates_new(): void {
        $this->resetAfterTest();
        $quiz = $this->create_quiz();

        $first = execution_manager::get_or_create_active($quiz->id);
        $second = execution_manager::rotate_run_key($quiz->id);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(execution_manager::STATUS_ACTIVE, $second->status);

        $firstreloaded = execution_manager::get_by_run_key($quiz->id, $first->run_key);
        $this->assertSame(execution_manager::STATUS_CLOSED, $firstreloaded->status);
        $this->assertNull($firstreloaded->active_quizid);

        $this->assertEquals($second->id, execution_manager::get_active($quiz->id)->id);
    }

    /**
     * list_for_quiz returns all executions, newest first.
     */
    public function test_list_for_quiz(): void {
        $this->resetAfterTest();
        $quiz = $this->create_quiz();

        execution_manager::get_or_create_active($quiz->id);
        execution_manager::rotate_run_key($quiz->id);

        $rows = execution_manager::list_for_quiz($quiz->id);
        $this->assertCount(2, $rows);
    }

    /**
     * get_by_run_key rejects a run_key that belongs to another quiz (IDOR
     * guard backing the review-token flow).
     */
    public function test_get_by_run_key_is_scoped_to_quiz(): void {
        $this->resetAfterTest();
        $quiza = $this->create_quiz();
        $quizb = $this->create_quiz();

        $runa = execution_manager::get_or_create_active($quiza->id);
        execution_manager::get_or_create_active($quizb->id);

        $this->assertNotNull(execution_manager::get_by_run_key($quiza->id, $runa->run_key));
        $this->assertNull(execution_manager::get_by_run_key($quizb->id, $runa->run_key));
    }

    /**
     * get_active is scoped to the quiz (via active_quizid) and ignores closed
     * executions of the same quiz.
     */
    public function test_get_active_is_scoped_and_ignores_closed(): void {
        $this->resetAfterTest();
        $quiza = $this->create_quiz();
        $quizb = $this->create_quiz();

        $runa = execution_manager::get_or_create_active($quiza->id);
        execution_manager::get_or_create_active($quizb->id);

        $this->assertEquals($runa->id, execution_manager::get_active($quiza->id)->id);

        // A rotation closes the previous row; only the new one is active.
        $newa = execution_manager::rotate_run_key($quiza->id);
        $this->assertEquals($newa->id, execution_manager::get_active($quiza->id)->id);
    }
}
