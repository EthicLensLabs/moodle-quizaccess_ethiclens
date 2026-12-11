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
 * Tests for the execution lifecycle service (close, reconciliation and purge).
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

namespace quizaccess_ethiclens;

/**
 * Execution service tests.
 *
 * @covers \quizaccess_ethiclens\execution_service
 */
final class execution_service_test extends \advanced_testcase {
    /**
     * Create a quiz (with its course).
     *
     * @return \stdClass
     */
    private function create_quiz(): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        return $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
    }

    /**
     * Build a curl mock returning the given JSON body and HTTP code.
     *
     * @param array $responsedata
     * @param int $httpcode
     * @return \curl
     */
    private function create_curl_mock(array $responsedata, int $httpcode = 200): \curl {
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => $httpcode]);
        $curlmock->method('post')->willReturn(json_encode($responsedata));
        $curlmock->method('get')->willReturn(json_encode($responsedata));
        return $curlmock;
    }

    /**
     * Close marks the Moodle row closed when the backend accepts.
     */
    public function test_close_execution_marks_row_closed(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);

        api_client::set_mock_curl($this->create_curl_mock(['run_id' => 'r1', 'status' => 'closed']));
        try {
            $result = execution_service::close_execution($quiz->id, 'proctor-1');
        } finally {
            api_client::set_mock_curl(null);
        }

        $this->assertTrue($result['success']);
        $row = execution_manager::get_by_run_key($quiz->id, $active->run_key);
        $this->assertSame(execution_manager::STATUS_CLOSED, $row->status);
        $this->assertNull($row->active_quizid);
        $this->assertNull(execution_manager::get_active($quiz->id));
    }

    /**
     * Close keeps the Moodle row active when the backend rejects (STUDENTS_PRESENT).
     */
    public function test_close_execution_keeps_row_on_backend_failure(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);

        api_client::set_mock_curl($this->create_curl_mock(
            ['error' => 'STUDENTS_PRESENT', 'message' => 'students connected'],
            409
        ));
        try {
            $result = execution_service::close_execution($quiz->id, 'proctor-1');
        } finally {
            api_client::set_mock_curl(null);
        }

        $this->assertFalse($result['success']);
        $this->assertSame('STUDENTS_PRESENT', $result['error']);
        $this->assertEquals($active->id, execution_manager::get_active($quiz->id)->id);
    }

    /**
     * Purge delegates to the backend for a closed execution.
     */
    public function test_purge_execution_on_closed_calls_backend(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        global $DB;
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);
        $DB->set_field(
            execution_manager::TABLE,
            'status',
            execution_manager::STATUS_CLOSED,
            ['id' => $active->id]
        );
        $DB->set_field(execution_manager::TABLE, 'active_quizid', null, ['id' => $active->id]);

        api_client::set_mock_curl($this->create_curl_mock([
            'run_key' => $active->run_key,
            'purged' => true,
            'already_purged' => false,
        ]));
        try {
            $result = execution_service::purge_execution(
                $quiz->id,
                $active->run_key,
                'proctor-1',
                'teacher_request'
            );
        } finally {
            api_client::set_mock_curl(null);
        }

        $this->assertTrue($result['success']);
    }

    /**
     * An active execution cannot be purged (guard before the backend call).
     */
    public function test_purge_execution_rejects_active(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);

        $result = execution_service::purge_execution($quiz->id, $active->run_key, 'proctor-1');

        $this->assertFalse($result['success']);
        $this->assertSame('not_closed', $result['error']);
    }

    /**
     * An unknown run_key is rejected (IDOR guard).
     */
    public function test_purge_execution_rejects_unknown_run_key(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();

        $result = execution_service::purge_execution($quiz->id, 'nope', 'proctor-1');

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_run_key', $result['error']);
    }

    /**
     * A run_key belonging to another quiz never resolves (cross-quiz IDOR).
     */
    public function test_purge_execution_rejects_cross_quiz_run_key(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        global $DB;
        $quiza = $this->create_quiz();
        $quizb = $this->create_quiz();
        $activea = execution_manager::get_or_create_active($quiza->id);
        // Close quiz A's run so it would otherwise be purgeable.
        $DB->set_field(execution_manager::TABLE, 'status', execution_manager::STATUS_CLOSED, ['id' => $activea->id]);
        $DB->set_field(execution_manager::TABLE, 'active_quizid', null, ['id' => $activea->id]);

        $result = execution_service::purge_execution($quizb->id, $activea->run_key, 'proctor-1');

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_run_key', $result['error']);
    }

    /**
     * Sync updates local rows from the backend and returns hidden/purged keys.
     */
    public function test_sync_from_backend_updates_rows_and_returns_flags(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        global $DB;
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);
        $now = time();
        $DB->insert_record(execution_manager::TABLE, (object) [
            'quizid' => $quiz->id,
            'run_key' => 'rk-b',
            'status' => execution_manager::STATUS_CLOSED,
            'active_quizid' => null,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        api_client::set_mock_curl($this->create_curl_mock([
            'server_time' => '2026-09-28T10:00:00+00:00',
            'runs' => [
                $active->run_key => [
                    'run_id' => 'uuid-a',
                    'status' => 'closed',
                    'closed_at' => '2026-09-27T09:00:00+00:00',
                    'hidden' => true,
                    'purged' => true,
                ],
                'rk-b' => [
                    'run_id' => 'uuid-b',
                    'status' => 'closed',
                    'closed_at' => '2026-09-27T09:00:00+00:00',
                    'hidden' => false,
                    'purged' => false,
                ],
            ],
            'missing' => [],
        ]));
        try {
            $result = execution_service::sync_from_backend($quiz->id);
        } finally {
            api_client::set_mock_curl(null);
        }

        $this->assertSame([$active->run_key], $result['hidden']);
        $this->assertSame([$active->run_key], $result['purged']);
        $updated = execution_manager::get_by_run_key($quiz->id, $active->run_key);
        $this->assertSame(execution_manager::STATUS_CLOSED, $updated->status);
        $this->assertNull($updated->active_quizid);
        $this->assertSame('uuid-a', $updated->session_id);
        $this->assertGreaterThan(0, (int) $updated->closed_at);
        $this->assertSame(
            'uuid-b',
            execution_manager::get_by_run_key($quiz->id, 'rk-b')->session_id
        );
        $this->assertNull(execution_manager::get_active($quiz->id));
    }

    /**
     * A transient backend 'closing' must not close the local active row: it
     * may revert to 'active', so the slot must be preserved.
     */
    public function test_sync_from_backend_leaves_closing_active_untouched(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);

        api_client::set_mock_curl($this->create_curl_mock([
            'server_time' => '2026-09-28T10:00:00+00:00',
            'runs' => [
                $active->run_key => [
                    'run_id' => 'uuid-a',
                    'status' => 'closing',
                    'closed_at' => null,
                    'hidden' => false,
                ],
            ],
            'missing' => [],
        ]));
        try {
            $result = execution_service::sync_from_backend($quiz->id);
        } finally {
            api_client::set_mock_curl(null);
        }

        $this->assertSame([], $result['hidden']);
        $this->assertSame([], $result['purged']);
        $row = execution_manager::get_by_run_key($quiz->id, $active->run_key);
        $this->assertSame(execution_manager::STATUS_ACTIVE, $row->status);
        $this->assertEquals($quiz->id, $row->active_quizid);
        $this->assertSame('uuid-a', $row->session_id);
    }

    /**
     * Sync is fail-safe: a backend error returns null and changes nothing.
     */
    public function test_sync_from_backend_tolerates_api_failure(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);

        api_client::set_mock_curl($this->create_curl_mock(['error' => 'BOOM'], 500));
        try {
            $result = execution_service::sync_from_backend($quiz->id);
        } finally {
            api_client::set_mock_curl(null);
        }

        $this->assertNull($result);
        $row = execution_manager::get_by_run_key($quiz->id, $active->run_key);
        $this->assertSame(execution_manager::STATUS_ACTIVE, $row->status);
        $this->assertEquals($quiz->id, $row->active_quizid);
    }

    /**
     * A quiz with no executions needs no backend call.
     */
    public function test_sync_from_backend_empty_quiz_returns_empty(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();

        $this->assertSame(
            ['hidden' => [], 'purged' => []],
            execution_service::sync_from_backend($quiz->id)
        );
    }

    /**
     * has_active_session: with no local active row there is nothing to verify.
     */
    public function test_has_active_session_false_without_local_row(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();

        $this->assertFalse(execution_service::has_active_session($quiz->id));
    }

    /**
     * has_active_session: a local row whose backend run is already closed is
     * stale; it is closed and the quiz reports no active session.
     */
    public function test_has_active_session_false_when_backend_closed(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);

        api_client::set_mock_curl($this->create_curl_mock([
            'server_time' => '2026-09-29T10:00:00+00:00',
            'runs' => [
                $active->run_key => [
                    'run_id' => 'uuid-a',
                    'status' => 'closed',
                    'closed_at' => '2026-09-29T09:00:00+00:00',
                    'hidden' => false,
                ],
            ],
            'missing' => [],
        ]));
        try {
            $result = execution_service::has_active_session($quiz->id);
        } finally {
            api_client::set_mock_curl(null);
        }

        $this->assertFalse($result);
        $this->assertNull(execution_manager::get_active($quiz->id));
    }

    /**
     * has_active_session: a backend-active run keeps the session.
     */
    public function test_has_active_session_true_when_backend_active(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);

        api_client::set_mock_curl($this->create_curl_mock([
            'server_time' => '2026-09-29T10:00:00+00:00',
            'runs' => [
                $active->run_key => [
                    'run_id' => 'uuid-a',
                    'status' => 'active',
                    'closed_at' => null,
                    'hidden' => false,
                ],
            ],
            'missing' => [],
        ]));
        try {
            $result = execution_service::has_active_session($quiz->id);
        } finally {
            api_client::set_mock_curl(null);
        }

        $this->assertTrue($result);
        $this->assertEquals($active->id, execution_manager::get_active($quiz->id)->id);
    }

    /**
     * has_active_session: a transient backend 'closing' still counts as active.
     */
    public function test_has_active_session_true_when_backend_closing(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);

        api_client::set_mock_curl($this->create_curl_mock([
            'server_time' => '2026-09-29T10:00:00+00:00',
            'runs' => [
                $active->run_key => [
                    'run_id' => 'uuid-a',
                    'status' => 'closing',
                    'closed_at' => null,
                    'hidden' => false,
                ],
            ],
            'missing' => [],
        ]));
        try {
            $result = execution_service::has_active_session($quiz->id);
        } finally {
            api_client::set_mock_curl(null);
        }

        $this->assertTrue($result);
        $this->assertSame(execution_manager::STATUS_ACTIVE, execution_manager::get_active($quiz->id)->status);
    }

    /**
     * has_active_session is fail-safe: on a backend failure the local active
     * row wins, so a transient outage never blocks the teacher.
     */
    public function test_has_active_session_true_on_api_failure(): void {
        $this->resetAfterTest();
        set_config('registration_token', 'reg_test', 'quizaccess_ethiclens');
        $quiz = $this->create_quiz();
        $active = execution_manager::get_or_create_active($quiz->id);

        api_client::set_mock_curl($this->create_curl_mock(['error' => 'BOOM'], 500));
        try {
            $result = execution_service::has_active_session($quiz->id);
        } finally {
            api_client::set_mock_curl(null);
        }

        $this->assertTrue($result);
        $this->assertEquals($active->id, execution_manager::get_active($quiz->id)->id);
    }
}
