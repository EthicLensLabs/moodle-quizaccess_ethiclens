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
 * Unit tests for the deferred billable unlock observer (ADR-0016).
 *
 * Verifies that a billable (production) reservation is activated when the quiz
 * attempt actually starts, that demo/practice are never activated here, and
 * that the SESSION marker makes the emission idempotent.
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversDefaultClass \quizaccess_ethiclens\observer
 */
final class observer_test extends \advanced_testcase {
    /** @var int Quiz id used across tests. */
    private const QUIZID = 42;

    /**
     * Set up before each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        // A production token is required for unlock requests to be attempted.
        set_config('api_token', 'pa_testtoken', 'quizaccess_ethiclens');
        global $SESSION;
        unset($SESSION->ethiclens_start_issued);
        unset($SESSION->ethiclens_unlocked);
        unset($SESSION->ethiclens_unlock_failed);
        unset($SESSION->ethiclenscheckedquizzes);
        unset($SESSION->ethiclens_sessions);
    }

    /**
     * Tear down after each test.
     */
    protected function tearDown(): void {
        api_client::set_mock_curl(null);
        parent::tearDown();
    }

    /**
     * Build a curl mock that records the last POST URL and body.
     *
     * @param array $responsedata JSON payload returned by the request.
     * @return array{0: \curl, 1: \stdClass} The mock and a capture object.
     */
    private function create_capturing_curl_mock(array $responsedata): array {
        $capture = new \stdClass();
        $capture->url = null;
        $capture->body = null;

        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('get')->willReturn(json_encode($responsedata));
        $curlmock->method('post')->willReturnCallback(
            function ($url, $payload = null) use ($capture, $responsedata) {
                $capture->url = $url;
                $capture->body = $payload;
                return json_encode($responsedata);
            }
        );

        return [$curlmock, $capture];
    }

    /**
     * Build a curl mock that must never receive a POST.
     *
     * @return \curl
     */
    private function create_never_post_curl_mock(): \curl {
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->expects($this->never())->method('post');
        return $curlmock;
    }

    /**
     * Build a curl mock that returns an error response.
     *
     * @param int $httpcode HTTP status code.
     * @param array $body Decoded JSON body.
     * @return \curl
     */
    private function create_error_curl_mock(int $httpcode, array $body): \curl {
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => $httpcode]);
        $curlmock->method('get')->willReturn(json_encode($body));
        $curlmock->method('post')->willReturn(json_encode($body));
        return $curlmock;
    }

    /**
     * Set a server-issued preflight marker for the current session.
     *
     * @param string $mode Session mode.
     * @param string $blockid Reserved block id.
     * @return void
     */
    private function set_start_marker(string $mode, string $blockid = 'block-1'): void {
        global $SESSION;
        $SESSION->ethiclens_start_issued[self::QUIZID] = [
            'cmid' => 7,
            'time' => time(),
            'run_key' => 'runkey-abc',
            'run_id' => 'run-1',
            'block_id' => $blockid,
            'mode' => $mode,
        ];
    }

    /**
     * A pending billable reservation is activated and the marker is set.
     *
     * @covers ::unlock_billable_reservation
     */
    public function test_unlock_emitted_for_pending_billable_reservation(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('production');

        [$curlmock, $capture] = $this->create_capturing_curl_mock(['success' => true]);
        api_client::set_mock_curl($curlmock);

        $this->assertTrue(observer::unlock_billable_reservation(self::QUIZID));

        global $SESSION;
        $this->assertTrue($SESSION->ethiclens_unlocked[self::QUIZID]);
        $this->assertStringContainsString('/api/v1/sessions/unlock/', (string) $capture->url);
        $body = json_decode((string) $capture->body, true);
        $this->assertSame('runkey-abc', $body['run_key']);
        $this->assertSame((int) $user->id, $body['participant_id']);
        $this->assertSame('block-1', $body['block_id']);
    }

    /**
     * Demo/practice reservations are never activated by this observer.
     *
     * @covers ::unlock_billable_reservation
     */
    public function test_no_unlock_for_demo_reservation(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('demo');

        api_client::set_mock_curl($this->create_never_post_curl_mock());

        $this->assertFalse(observer::unlock_billable_reservation(self::QUIZID));

        global $SESSION;
        $this->assertFalse(isset($SESSION->ethiclens_unlocked[self::QUIZID]));
    }

    /**
     * Without a server-issued marker nothing is activated.
     *
     * @covers ::unlock_billable_reservation
     */
    public function test_no_unlock_without_marker(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        api_client::set_mock_curl($this->create_never_post_curl_mock());

        $this->assertFalse(observer::unlock_billable_reservation(self::QUIZID));
    }

    /**
     * An already-activated reservation is not sent to the backend again.
     *
     * @covers ::unlock_billable_reservation
     */
    public function test_unlock_is_idempotent_once_activated(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('production');

        global $SESSION;
        $SESSION->ethiclens_unlocked[self::QUIZID] = true;

        api_client::set_mock_curl($this->create_never_post_curl_mock());

        $this->assertTrue(observer::unlock_billable_reservation(self::QUIZID));
    }

    /**
     * A successful unlock clears the stale preflight lease from SESSION.
     *
     * The backend clears `start_lease_deadline_at` on unlock. The plugin must
     * do the same, otherwise startattempt.php (Continue quiz) keeps blocking a
     * live attempt once the original lease has elapsed.
     *
     * @covers ::unlock_billable_reservation
     */
    public function test_unlock_clears_stale_preflight_lease_deadline(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('production');

        global $SESSION;
        $SESSION->ethiclens_start_issued[self::QUIZID]['preflight_lease_deadline'] = time() - 5;

        [$curlmock] = $this->create_capturing_curl_mock(['success' => true]);
        api_client::set_mock_curl($curlmock);

        $this->assertTrue(observer::unlock_billable_reservation(self::QUIZID));

        $this->assertTrue($SESSION->ethiclens_unlocked[self::QUIZID]);
        $this->assertSame(
            0,
            $SESSION->ethiclens_start_issued[self::QUIZID]['preflight_lease_deadline']
        );
    }

    /**
     * The idempotent already-unlocked path also clears a stale lease.
     *
     * @covers ::unlock_billable_reservation
     */
    public function test_already_unlocked_clears_stale_preflight_lease_deadline(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('production');

        global $SESSION;
        $SESSION->ethiclens_unlocked[self::QUIZID] = true;
        $SESSION->ethiclens_start_issued[self::QUIZID]['preflight_lease_deadline'] = time() - 5;

        api_client::set_mock_curl($this->create_never_post_curl_mock());

        $this->assertTrue(observer::unlock_billable_reservation(self::QUIZID));
        $this->assertSame(
            0,
            $SESSION->ethiclens_start_issued[self::QUIZID]['preflight_lease_deadline']
        );
    }

    /**
     * A lost reservation must not throw and must flag the failure.
     *
     * @covers ::unlock_billable_reservation
     */
    public function test_lost_reservation_does_not_throw_and_flags_failure(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('production');

        api_client::set_mock_curl(
            $this->create_error_curl_mock(409, ['error' => 'NO_ACTIVE_RESERVATION'])
        );

        $this->assertFalse(observer::unlock_billable_reservation(self::QUIZID));

        global $SESSION;
        $this->assertTrue($SESSION->ethiclens_unlock_failed[self::QUIZID]);
    }

    /**
     * A run closed since start (RUN_CLOSED) also flags the failure (ADR-0026).
     *
     * @covers ::unlock_billable_reservation
     */
    public function test_closed_run_flags_failure(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('production');

        api_client::set_mock_curl(
            $this->create_error_curl_mock(409, ['error' => 'RUN_CLOSED'])
        );

        $this->assertFalse(observer::unlock_billable_reservation(self::QUIZID));

        global $SESSION;
        $this->assertTrue($SESSION->ethiclens_unlock_failed[self::QUIZID]);
    }

    /**
     * A transient (non-definitive) unlock error does not flag the failure.
     *
     * @covers ::unlock_billable_reservation
     */
    public function test_transient_unlock_error_does_not_flag(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('production');

        global $SESSION;
        unset($SESSION->ethiclens_unlock_failed[self::QUIZID]);

        api_client::set_mock_curl(
            $this->create_error_curl_mock(500, ['error' => 'SERVER_ERROR'])
        );

        $this->assertFalse(observer::unlock_billable_reservation(self::QUIZID));
        $this->assertEmpty($SESSION->ethiclens_unlock_failed[self::QUIZID] ?? null);
    }

    /**
     * The attempt_started observer resolves the quiz and activates the block.
     *
     * @covers ::attempt_started
     */
    public function test_attempt_started_observer_activates_billable_block(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('production');

        [$curlmock, $capture] = $this->create_capturing_curl_mock(['success' => true]);
        api_client::set_mock_curl($curlmock);

        $event = \mod_quiz\event\attempt_started::create([
            'context' => \context_system::instance(),
            'objectid' => 99,
            'relateduserid' => $user->id,
        ]);
        // Full field list so add_record_snapshot() does not warn about a
        // mismatched snapshot record.
        $event->add_record_snapshot('quiz_attempts', (object) [
            'id' => 99,
            'quiz' => self::QUIZID,
            'userid' => $user->id,
            'attempt' => 1,
            'uniqueid' => 1,
            'layout' => '0,',
            'currentpage' => 0,
            'preview' => 0,
            'state' => 'inprogress',
            'timestart' => time(),
            'timefinish' => 0,
            'timemodified' => time(),
            'timemodifiedoffline' => 0,
            'timecheckstate' => 0,
            'sumgrades' => null,
            'gradednotificationsenttime' => null,
        ]);

        observer::attempt_started($event);

        $this->assertStringContainsString('/api/v1/sessions/unlock/', (string) $capture->url);
        global $SESSION;
        $this->assertTrue($SESSION->ethiclens_unlocked[self::QUIZID]);
    }

    /**
     * Build a real quiz fixture (course + enrolled student + quiz).
     *
     * @return array{0: int, 1: int} Quiz id and student user id.
     */
    private function create_quiz_fixture(): array {
        global $CFG;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $course->id, 'student');

        $quizgenerator = $generator->get_plugin_generator('mod_quiz');
        if (method_exists($quizgenerator, 'create_test_quiz')) {
            $quizobj = $quizgenerator->create_test_quiz([
                ['Q1', 1, 'truefalse'],
            ], [
                'course' => $course->id,
                'name' => 'Proctored Quiz',
            ]);
            $quiz = $quizobj->get_quiz();
        } else {
            // Moodle 4.2 has no create_test_quiz(): create the quiz and add one
            // question so it has a layout and create_attempt() can start an
            // attempt (an empty quiz fails with an undefined layout key).
            require_once($CFG->dirroot . '/mod/quiz/locallib.php');
            $quiz = $quizgenerator->create_instance([
                'course' => $course->id,
                'name' => 'Proctored Quiz',
                'sumgrades' => 1,
            ]);
            $questiongenerator = $generator->get_plugin_generator('core_question');
            $category = $questiongenerator->create_question_category();
            $question = $questiongenerator->create_question('truefalse', null, [
                'name' => 'Q1',
                'category' => $category->id,
            ]);
            quiz_add_quiz_question($question->id, $quiz);
        }

        return [(int) $quiz->id, (int) $user->id];
    }

    /**
     * Insert a quiz attempt for the given user in the requested state.
     *
     * @param int $quizid Quiz id.
     * @param int $userid User id.
     * @param string $state Moodle attempt state.
     * @param bool $preview Whether the attempt is a preview attempt.
     * @return int Inserted attempt id.
     */
    private function add_quiz_attempt(int $quizid, int $userid, string $state, bool $preview = false): int {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $quizobj = \mod_quiz\quiz_settings::create($quizid, $userid);
        $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, $userid);
        $attempt->state = $state;
        $attempt->preview = $preview ? 1 : 0;
        $attempt->timefinish = $state === \mod_quiz\quiz_attempt::FINISHED ? time() : 0;
        $attempt->timemodified = time();
        return (int) $DB->insert_record('quiz_attempts', $attempt);
    }

    /**
     * An in-progress non-preview attempt is detected as unfinished.
     *
     * @covers ::has_unfinished_attempt
     */
    public function test_has_unfinished_attempt_true_for_in_progress(): void {
        [$quizid, $userid] = $this->create_quiz_fixture();
        $this->add_quiz_attempt($quizid, $userid, \mod_quiz\quiz_attempt::IN_PROGRESS);

        $this->assertTrue(observer::has_unfinished_attempt($quizid, $userid));
    }

    /**
     * A finished attempt is not detected as unfinished.
     *
     * @covers ::has_unfinished_attempt
     */
    public function test_has_unfinished_attempt_false_for_finished(): void {
        [$quizid, $userid] = $this->create_quiz_fixture();
        $this->add_quiz_attempt($quizid, $userid, \mod_quiz\quiz_attempt::FINISHED);

        $this->assertFalse(observer::has_unfinished_attempt($quizid, $userid));
    }

    /**
     * A preview attempt is ignored even while in progress.
     *
     * @covers ::has_unfinished_attempt
     */
    public function test_has_unfinished_attempt_ignores_preview(): void {
        [$quizid, $userid] = $this->create_quiz_fixture();
        $this->add_quiz_attempt($quizid, $userid, \mod_quiz\quiz_attempt::IN_PROGRESS, true);

        $this->assertFalse(observer::has_unfinished_attempt($quizid, $userid));
    }

    /**
     * No attempts means the user is not unfinished.
     *
     * @covers ::has_unfinished_attempt
     */
    public function test_has_unfinished_attempt_false_without_attempts(): void {
        [$quizid, $userid] = $this->create_quiz_fixture();

        $this->assertFalse(observer::has_unfinished_attempt($quizid, $userid));
    }

    /**
     * No open attempt returns null explicitly.
     *
     * @covers ::get_unfinished_attempt_id
     */
    public function test_get_unfinished_attempt_id_null_without_attempts(): void {
        [$quizid, $userid] = $this->create_quiz_fixture();

        $this->assertNull(observer::get_unfinished_attempt_id($quizid, $userid));
    }

    /**
     * An in-progress attempt returns its id.
     *
     * @covers ::get_unfinished_attempt_id
     */
    public function test_get_unfinished_attempt_id_returns_in_progress_attempt(): void {
        [$quizid, $userid] = $this->create_quiz_fixture();
        $attemptid = $this->add_quiz_attempt($quizid, $userid, \mod_quiz\quiz_attempt::IN_PROGRESS);

        $this->assertSame($attemptid, observer::get_unfinished_attempt_id($quizid, $userid));
    }

    /**
     * A preview attempt is not an open attempt for the live session.
     *
     * @covers ::get_unfinished_attempt_id
     */
    public function test_get_unfinished_attempt_id_ignores_preview(): void {
        [$quizid, $userid] = $this->create_quiz_fixture();
        $this->add_quiz_attempt($quizid, $userid, \mod_quiz\quiz_attempt::IN_PROGRESS, true);

        $this->assertNull(observer::get_unfinished_attempt_id($quizid, $userid));
    }

    /**
     * A real in-progress attempt is submitted by finish_open_attempt.
     *
     * @covers ::finish_open_attempt
     */
    public function test_finish_open_attempt_submits_in_progress_attempt(): void {
        global $DB;

        [$quizid, $userid] = $this->create_quiz_fixture();
        $this->setUser($userid);

        $quizgenerator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $attempt = $quizgenerator->create_attempt($quizid, $userid);

        $result = observer::finish_open_attempt($quizid, $userid);

        $this->assertTrue($result['finished']);
        $this->assertSame('submitted', $result['reason']);
        $this->assertSame((int) $attempt->id, $result['attemptid']);
        $this->assertSame(
            \mod_quiz\quiz_attempt::FINISHED,
            $DB->get_field('quiz_attempts', 'state', ['id' => $attempt->id])
        );
    }

    /**
     * Without an open attempt the finish is a no-op (idempotent).
     *
     * @covers ::finish_open_attempt
     */
    public function test_finish_open_attempt_noop_without_attempt(): void {
        [$quizid, $userid] = $this->create_quiz_fixture();
        $this->setUser($userid);

        $result = observer::finish_open_attempt($quizid, $userid);

        $this->assertFalse($result['finished']);
        $this->assertSame('no_open_attempt', $result['reason']);
    }

    /**
     * Only the attempt owner is affected: another user's open attempt is left
     * untouched and reported as "no open attempt".
     *
     * @covers ::finish_open_attempt
     */
    public function test_finish_open_attempt_ignores_other_users_attempt(): void {
        global $DB;

        [$quizid, $ownerid] = $this->create_quiz_fixture();
        $this->setUser($ownerid);
        $quizgenerator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $quizgenerator->create_attempt($quizid, $ownerid);

        $other = $this->getDataGenerator()->create_user();
        $result = observer::finish_open_attempt($quizid, (int) $other->id);

        $this->assertFalse($result['finished']);
        $this->assertSame('no_open_attempt', $result['reason']);
        $this->assertSame(
            \mod_quiz\quiz_attempt::IN_PROGRESS,
            $DB->get_field('quiz_attempts', 'state', ['quiz' => $quizid, 'userid' => $ownerid])
        );
    }

    /**
     * A preview attempt is never submitted by finish_open_attempt.
     *
     * @covers ::finish_open_attempt
     */
    public function test_finish_open_attempt_ignores_preview(): void {
        [$quizid, $userid] = $this->create_quiz_fixture();
        $this->setUser($userid);
        $this->add_quiz_attempt($quizid, $userid, \mod_quiz\quiz_attempt::IN_PROGRESS, true);

        $result = observer::finish_open_attempt($quizid, $userid);

        $this->assertFalse($result['finished']);
        $this->assertSame('no_open_attempt', $result['reason']);
    }

    /**
     * Build an attempt_submitted event with a matching attempt snapshot.
     *
     * @param int $quizid Quiz id.
     * @param int $userid User id.
     * @param bool $preview Whether the attempt is a preview attempt.
     * @return \mod_quiz\event\attempt_submitted
     */
    private function create_submitted_event(int $quizid, int $userid, bool $preview = false): \mod_quiz\event\attempt_submitted {
        $event = \mod_quiz\event\attempt_submitted::create([
            'context' => \context_system::instance(),
            'objectid' => 99,
            'relateduserid' => $userid,
            'other' => ['submitterid' => $userid],
        ]);
        $event->add_record_snapshot('quiz_attempts', (object) [
            'id' => 99,
            'quiz' => $quizid,
            'userid' => $userid,
            'attempt' => 1,
            'uniqueid' => 1,
            'layout' => '0,',
            'currentpage' => 0,
            'preview' => $preview ? 1 : 0,
            'state' => 'finished',
            'timestart' => time(),
            'timefinish' => time(),
            'timemodified' => time(),
            'timemodifiedoffline' => 0,
            'timecheckstate' => 0,
            'sumgrades' => 1,
            'gradednotificationsenttime' => null,
        ]);
        return $event;
    }

    /**
     * Submitting an attempt ends the session and clears the per-session markers.
     *
     * @covers ::attempt_submitted
     */
    public function test_attempt_submitted_finishes_session_and_clears_markers(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('production');
        global $SESSION;
        $SESSION->ethiclenscheckedquizzes[self::QUIZID] = true;
        $SESSION->ethiclens_sessions[self::QUIZID] = ['token' => 't'];

        [$curlmock, $capture] = $this->create_capturing_curl_mock(['finished' => true]);
        api_client::set_mock_curl($curlmock);

        observer::attempt_submitted($this->create_submitted_event(self::QUIZID, (int) $user->id));

        $this->assertStringContainsString('/api/v1/sessions/student-finish/', (string) $capture->url);
        $body = json_decode((string) $capture->body, true);
        $this->assertSame('runkey-abc', $body['run_key']);
        $this->assertSame((int) $user->id, $body['participant_id']);
        $this->assertSame(99, $body['attempt_id']);
        $this->assertFalse(isset($SESSION->ethiclens_start_issued[self::QUIZID]));
        $this->assertFalse(isset($SESSION->ethiclenscheckedquizzes[self::QUIZID]));
        $this->assertFalse(isset($SESSION->ethiclens_sessions[self::QUIZID]));
    }

    /**
     * A preview attempt submission never ends a supervision session.
     *
     * @covers ::attempt_submitted
     */
    public function test_attempt_submitted_ignores_preview(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->set_start_marker('production');

        api_client::set_mock_curl($this->create_never_post_curl_mock());

        observer::attempt_submitted($this->create_submitted_event(self::QUIZID, (int) $user->id, true));
    }

    /**
     * Without a server-issued marker nothing is closed.
     *
     * @covers ::attempt_submitted
     */
    public function test_attempt_submitted_skips_without_marker(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        api_client::set_mock_curl($this->create_never_post_curl_mock());

        observer::attempt_submitted($this->create_submitted_event(self::QUIZID, (int) $user->id));
    }

    /**
     * A submission that leaves another unfinished attempt is not closed.
     *
     * @covers ::attempt_submitted
     */
    public function test_attempt_submitted_skips_with_unfinished_attempt(): void {
        [$quizid, $userid] = $this->create_quiz_fixture();
        $this->setUser($userid);
        $this->set_start_marker('production');
        global $SESSION;
        $SESSION->ethiclens_start_issued[$quizid] = $SESSION->ethiclens_start_issued[self::QUIZID];
        unset($SESSION->ethiclens_start_issued[self::QUIZID]);

        $this->add_quiz_attempt($quizid, $userid, \mod_quiz\quiz_attempt::IN_PROGRESS);

        api_client::set_mock_curl($this->create_never_post_curl_mock());

        observer::attempt_submitted($this->create_submitted_event($quizid, $userid));
    }
}
