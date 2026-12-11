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
 * Unit tests for the quizaccess_ethiclens class.
 *
 * This test suite verifies the core access rule logic that determines whether a user
 * is allowed to attempt a quiz. It simulates a real Moodle environment by generating
 * courses, quizzes, students, and teachers to test role-based access controls and
 * SDK session validations.
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversDefaultClass \quizaccess_ethiclens
 */
final class rule_test extends \advanced_testcase {
    /** @var \stdClass $course The test course */
    protected $course;

    /** @var \stdClass $quiz The test quiz */
    protected $quiz;

    /** @var \stdClass $student The test student */
    protected $student;

    /** @var \stdClass $teacher The test teacher */
    protected $teacher;

    /**
     * Set up before each test.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest(true);

        $generator = $this->getDataGenerator();

        // Create course and users.
        $this->course = $generator->create_course();
        $this->student = $generator->create_user();
        $this->teacher = $generator->create_user();

        // Enrol users.
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
        $generator->enrol_user($this->teacher->id, $this->course->id, 'editingteacher');

        // Create quiz.
        $quizgenerator = $generator->get_plugin_generator('mod_quiz');
        $this->quiz = $this->create_quiz_for_tests($quizgenerator);

        // Enable ethiclens for this quiz.
        $DB->insert_record('quizaccess_ethiclens', [
            'quizid' => $this->quiz->id,
            'enabled' => 1,
            'pii_format' => 'fullname',
        ]);
    }

    /**
     * Helper to get the rule instance.
     *
     * @param int $userid
     * @return \quizaccess_ethiclens
     */
    protected function get_rule(int $userid): \quizaccess_ethiclens {
        $this->setUser($userid);
        $quizobj = \mod_quiz\quiz_settings::create($this->quiz->id, $userid);
        $rule = \quizaccess_ethiclens::make($quizobj, time(), false);
        $this->assertInstanceOf(\quizaccess_ethiclens::class, $rule);
        return $rule;
    }

    /**
     * Create a quiz fixture compatible with supported Moodle branches.
     *
     * Moodle 4.5+ provides `create_test_quiz()` in the quiz generator, while
     * older branches (e.g. 4.2) may not include that helper.
     *
     * @param object $quizgenerator Quiz plugin generator instance.
     * @return \stdClass Quiz record.
     */
    protected function create_quiz_for_tests(object $quizgenerator): \stdClass {
        global $CFG;

        if (method_exists($quizgenerator, 'create_test_quiz')) {
            $quizobj = $quizgenerator->create_test_quiz([
                ['Q1', 1, 'truefalse'],
            ], [
                'course' => $this->course->id,
                'name' => 'Proctored Quiz',
            ]);
            return $quizobj->get_quiz();
        }

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $quiz = $quizgenerator->create_instance([
            'course' => $this->course->id,
            'name' => 'Proctored Quiz',
            'sumgrades' => 1,
        ]);

        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $questioncategory = $questiongenerator->create_question_category();
        $question = $questiongenerator->create_question('truefalse', null, [
            'name' => 'Q1',
            'category' => $questioncategory->id,
        ]);
        quiz_add_quiz_question($question->id, $quiz, 0, 1);

        return $quiz;
    }

    /**
     * Tests that teachers/admins can preview the quiz without proctoring checks.
     *
     * Given a user with the 'mod/quiz:preview' capability (like an editing teacher).
     * When the access rule evaluates their permission to attempt the quiz.
     * Then it should immediately return false (allow access), bypassing any checks
     * for active proctoring sessions.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_for_preview_users(): void {
        // Teacher has mod/quiz:preview capability (is_preview_user() == true).
        $rule = $this->get_rule($this->teacher->id);

        // Should return false (allow access without proctoring checks).
        $this->assertFalse($rule->prevent_access());
    }

    /**
     * Tests that unverified students are initially blocked from the exam.
     *
     * Given a standard student navigating to the quiz page for the first time
     * (the SDK has not yet performed hardware/environment checks).
     * When the access rule is evaluated.
     * Then it should return the HTML setup instructions containing 'pa-prevent-msg',
     * which prompts Moodle to hide the 'Attempt Quiz' button.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_blocks_unverified_student(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);

        // Ensure session flag is not set.
        unset($SESSION->ethiclenscheckedquizzes);

        // Should return a string containing the setup message/block.
        $result = $rule->prevent_access();
        $this->assertIsString($result);
        $this->assertStringContainsString('id="pa-prevent-msg"', $result);
    }

    /**
     * Tests that a student can take the exam after passing the proctoring checks.
     *
     * Given a student who has completed the preflight setup (the EthicLens SDK
     * has signaled readiness to `ajax_proctoring_ready.php`, setting the session flag).
     * When the access rule evaluates their permission.
     * Then it should return false (allow access), allowing the attempt to start.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_allows_verified_student(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);

        // Simulate ajax_proctoring_ready.php setting the flag.
        if (!isset($SESSION->ethiclenscheckedquizzes)) {
            $SESSION->ethiclenscheckedquizzes = [];
        }
        $SESSION->ethiclenscheckedquizzes[$this->quiz->id] = true;

        // Should return false (allow access).
        $this->assertFalse($rule->prevent_access());
    }

    /**
     * An expired billable preflight is blocked before the attempt is created.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_blocks_expired_billable_preflight(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);

        $SESSION->ethiclenscheckedquizzes = [$this->quiz->id => true];
        $SESSION->ethiclens_start_issued = [$this->quiz->id => [
            'mode' => 'production',
            'preflight_lease_deadline' => time() - 5,
        ]];
        unset($SESSION->ethiclens_unlock_failed);

        $result = $rule->prevent_access();
        $this->assertIsString($result);
        // Plain text: Moodle's attempterror page escapes markup, so no span.
        $this->assertSame(
            get_string('prevent_access_preflight_expired', 'quizaccess_ethiclens'),
            $result
        );
        $this->assertStringNotContainsString('pa-prevent-msg', $result);

        unset($SESSION->ethiclens_start_issued);
    }

    /**
     * A live billable preflight still allows the attempt.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_allows_live_billable_preflight(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);

        $SESSION->ethiclenscheckedquizzes = [$this->quiz->id => true];
        $SESSION->ethiclens_start_issued = [$this->quiz->id => [
            'mode' => 'production',
            'preflight_lease_deadline' => time() + 600,
        ]];
        unset($SESSION->ethiclens_unlock_failed);

        $this->assertFalse($rule->prevent_access());

        unset($SESSION->ethiclens_start_issued);
    }

    /**
     * A started block (no stored lease) never gates: absence means active.
     *
     * The backend omits `preflight_lease_seconds` once the block has started,
     * so ajax_start_session stores a 0 deadline. That must allow the attempt
     * even though 0 is not a future timestamp.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_allows_billable_preflight_without_lease(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);

        $SESSION->ethiclenscheckedquizzes = [$this->quiz->id => true];
        $SESSION->ethiclens_start_issued = [$this->quiz->id => [
            'mode' => 'production',
            'preflight_lease_deadline' => 0,
        ]];
        unset($SESSION->ethiclens_unlock_failed);

        $this->assertFalse($rule->prevent_access());

        unset($SESSION->ethiclens_start_issued);
    }

    /**
     * A confirmed (unlocked) block is not gated by a stale stored lease.
     *
     * Reproduces the "Continue quiz" path after closing Tab 2 on a long
     * production attempt: the popup lands on startattempt.php, the backend
     * lease was cleared at unlock, but SESSION still holds the original
     * deadline. The unlocked marker must disable the gate.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_allows_unlocked_billable_session_with_stale_lease(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);

        $SESSION->ethiclenscheckedquizzes = [$this->quiz->id => true];
        $SESSION->ethiclens_start_issued = [$this->quiz->id => [
            'mode' => 'production',
            'preflight_lease_deadline' => time() - 5,
        ]];
        $SESSION->ethiclens_unlocked = [$this->quiz->id => true];
        unset($SESSION->ethiclens_unlock_failed);

        $originalscriptname = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/mod/quiz/startattempt.php';

        try {
            $this->assertFalse($rule->prevent_access());
        } finally {
            if ($originalscriptname === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $originalscriptname;
            }
        }

        unset($SESSION->ethiclens_start_issued);
        unset($SESSION->ethiclens_unlocked);
    }

    /**
     * A definitive unlock failure wins over the unlocked marker.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_blocks_when_unlock_failed_even_if_unlocked(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);

        $SESSION->ethiclenscheckedquizzes = [$this->quiz->id => true];
        $SESSION->ethiclens_start_issued = [$this->quiz->id => [
            'mode' => 'production',
            'preflight_lease_deadline' => time() + 600,
        ]];
        $SESSION->ethiclens_unlock_failed = [$this->quiz->id => true];
        $SESSION->ethiclens_unlocked = [$this->quiz->id => true];

        $originalscriptname = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/mod/quiz/startattempt.php';

        try {
            $this->assertSame(
                get_string('prevent_access_preflight_expired', 'quizaccess_ethiclens'),
                $rule->prevent_access()
            );
        } finally {
            if ($originalscriptname === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $originalscriptname;
            }
        }

        unset($SESSION->ethiclens_start_issued);
        unset($SESSION->ethiclens_unlock_failed);
        unset($SESSION->ethiclens_unlocked);
    }

    /**
     * Demo/practice leases never gate the attempt.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_ignores_expired_demo_lease(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);

        $SESSION->ethiclenscheckedquizzes = [$this->quiz->id => true];
        $SESSION->ethiclens_start_issued = [$this->quiz->id => [
            'mode' => 'demo',
            'preflight_lease_deadline' => time() - 5,
        ]];

        $this->assertFalse($rule->prevent_access());

        unset($SESSION->ethiclens_start_issued);
    }

    /**
     * Tests that Tab 2 reload is allowed when an unfinished attempt exists.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_allows_tab2_route_with_unfinished_attempt(): void {
        global $DB, $SESSION;

        unset($SESSION->ethiclenscheckedquizzes);

        $quizobj = \mod_quiz\quiz_settings::create($this->quiz->id, $this->student->id);
        $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, $this->student->id);
        $attempt->state = \mod_quiz\quiz_attempt::IN_PROGRESS;
        $attempt->timefinish = 0;
        $attempt->timemodified = time();
        $DB->insert_record('quiz_attempts', $attempt);

        $rule = $this->get_rule($this->student->id);

        $originalscriptname = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/mod/quiz/attempt.php';

        try {
            $this->assertFalse($rule->prevent_access());
        } finally {
            if ($originalscriptname === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $originalscriptname;
            }
        }
    }

    /**
     * Tests that Tab 2 direct access is still blocked without active attempt.
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_blocks_tab2_route_without_unfinished_attempt(): void {
        global $SESSION;

        unset($SESSION->ethiclenscheckedquizzes);

        $rule = $this->get_rule($this->student->id);

        $originalscriptname = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/mod/quiz/attempt.php';

        try {
            $result = $rule->prevent_access();
            $this->assertIsString($result);
            $this->assertStringContainsString('id="pa-prevent-msg"', $result);
        } finally {
            if ($originalscriptname === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $originalscriptname;
            }
        }
    }

    /**
     * On the attempt/summary routes, prevent_access must NOT throw for a closed
     * run: setup_attempt_page() renders the full-screen blocking shell instead
     * (ADR-0026).
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_allows_attempt_route_when_run_closed(): void {
        global $DB, $SESSION;

        $rule = $this->get_rule($this->student->id);

        unset($SESSION->ethiclenscheckedquizzes);
        $SESSION->ethiclens_run_closed = [$this->quiz->id => true];

        $quizobj = \mod_quiz\quiz_settings::create($this->quiz->id, $this->student->id);
        $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, $this->student->id);
        $attempt->state = \mod_quiz\quiz_attempt::IN_PROGRESS;
        $attempt->timefinish = 0;
        $attempt->timemodified = time();
        $DB->insert_record('quiz_attempts', $attempt);

        $originalscriptname = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/mod/quiz/attempt.php';

        try {
            $this->assertFalse($rule->prevent_access());
        } finally {
            if ($originalscriptname === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $originalscriptname;
            }
            unset($SESSION->ethiclens_run_closed);
        }
    }

    /**
     * Off the attempt routes, a closed run behaves like "setup required" so the
     * wizard (and its Start, the only recovery) is available (ADR-0026).
     *
     * @covers ::prevent_access
     */
    public function test_prevent_access_returns_setup_message_on_view_when_run_closed(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);
        unset($SESSION->ethiclenscheckedquizzes);
        $SESSION->ethiclens_run_closed = [$this->quiz->id => true];

        $originalscriptname = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/mod/quiz/view.php';

        try {
            $result = $rule->prevent_access();
            $this->assertIsString($result);
            $this->assertStringContainsString('id="pa-prevent-msg"', $result);
            $this->assertStringContainsString(
                get_string('prevent_access_setup_required', 'quizaccess_ethiclens'),
                $result
            );
        } finally {
            if ($originalscriptname === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $originalscriptname;
            }
            unset($SESSION->ethiclens_run_closed);
        }
    }

    /**
     * A closed-run flag survives a view.php load with an open attempt.
     *
     * @covers ::description
     */
    public function test_description_keeps_run_closed_flag_while_unfinished(): void {
        global $DB, $SESSION;

        $rule = $this->get_rule($this->student->id);

        unset($SESSION->ethiclenscheckedquizzes);
        $SESSION->ethiclens_run_closed = [$this->quiz->id => true];

        $quizobj = \mod_quiz\quiz_settings::create($this->quiz->id, $this->student->id);
        $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, $this->student->id);
        $attempt->state = \mod_quiz\quiz_attempt::IN_PROGRESS;
        $attempt->timefinish = 0;
        $attempt->timemodified = time();
        $DB->insert_record('quiz_attempts', $attempt);

        $rule->description();

        // Tab 2 must stay blocked after an F5: the flag is not cleared here.
        $this->assertTrue(!empty($SESSION->ethiclens_run_closed[$this->quiz->id]));
        unset($SESSION->ethiclens_run_closed);
    }

    /**
     * A closed run on view.php still paints the setup wizard (ADR-0026), so the
     * student can Start and clear the flag (the only recovery path).
     *
     * @covers ::description
     */
    public function test_description_shows_setup_when_run_closed(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);
        unset($SESSION->ethiclenscheckedquizzes);
        $SESSION->ethiclens_run_closed = [$this->quiz->id => true];

        $originalscriptname = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/mod/quiz/view.php';

        try {
            $description = $rule->description();
            $this->assertStringContainsString(
                'ethiclens-setup-panel',
                implode('', $description)
            );
        } finally {
            if ($originalscriptname === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $originalscriptname;
            }
            unset($SESSION->ethiclens_run_closed);
        }
    }

    /**
     * resolve_run_closed uses the persistent flag without a backend call.
     *
     * @covers ::resolve_run_closed
     */
    public function test_resolve_run_closed_uses_persistent_flag(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);

        $SESSION->ethiclens_run_closed = [$this->quiz->id => true];
        $SESSION->ethiclens_run_gate = [$this->quiz->id => ['state' => 'open', 'at' => time()]];

        $method = new \ReflectionMethod(\quizaccess_ethiclens::class, 'resolve_run_closed');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($rule, $this->quiz->id));
        unset($SESSION->ethiclens_run_closed, $SESSION->ethiclens_run_gate);
    }

    /**
     * A cached closed state blocks; a cached unknown does not (B3e).
     *
     * `resolve_run_closed` is the attempt.php/summary.php path: on a backend
     * failure the gate state is `unknown`, which must NOT block the page (the
     * SDK report is fail-closed instead). A cached `closed` does block.
     *
     * @covers ::resolve_run_closed
     */
    public function test_resolve_run_closed_uses_cache_and_ignores_unknown(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);

        unset($SESSION->ethiclens_run_closed);
        $SESSION->ethiclens_run_gate = [$this->quiz->id => ['state' => 'closed', 'at' => time()]];

        $method = new \ReflectionMethod(\quizaccess_ethiclens::class, 'resolve_run_closed');
        $method->setAccessible(true);
        $this->assertTrue($method->invoke($rule, $this->quiz->id));

        // Unknown (backend failure) must NOT block the attempt-page path.
        unset($SESSION->ethiclens_run_closed);
        $SESSION->ethiclens_run_gate = [$this->quiz->id => ['state' => 'unknown', 'at' => time()]];
        $this->assertFalse($method->invoke($rule, $this->quiz->id));
        $this->assertEmpty($SESSION->ethiclens_run_closed[$this->quiz->id] ?? null);

        unset($SESSION->ethiclens_run_gate);
    }

    /**
     * Tests that the plugin disables itself gracefully when turned off.
     *
     * Given a quiz where the 'Enable EthicLens' setting is set to false.
     * When Moodle evaluates if this access rule should be instantiated (make()).
     * Then it must return null, ensuring the plugin consumes zero resources
     * and does not interfere with standard quizzes.
     *
     * @covers ::make
     */
    public function test_make_returns_null_when_disabled(): void {
        global $DB;

        // Disable ethiclens for this quiz.
        $DB->set_field('quizaccess_ethiclens', 'enabled', 0, ['quizid' => $this->quiz->id]);

        $this->setUser($this->student->id);
        $quizobj = \mod_quiz\quiz_settings::create($this->quiz->id, $this->student->id);
        $rule = \quizaccess_ethiclens::make($quizobj, time(), false);

        $this->assertNull($rule);
    }

    /**
     * Tests that the setup UI is hidden when quiz open date is in the future.
     *
     * @covers ::description
     */
    public function test_description_hides_setup_when_quiz_not_open_yet(): void {
        global $DB;

        $DB->set_field('quiz', 'timeopen', time() + HOURSECS, ['id' => $this->quiz->id]);

        $rule = $this->get_rule($this->student->id);
        $description = $rule->description();

        $this->assertContains(get_string('requireproctoring', 'quizaccess_ethiclens'), $description);
        $this->assertStringNotContainsString('ethiclens-setup-panel', implode('', $description));
    }

    /**
     * Tests that the setup UI is hidden when quiz close date has passed.
     *
     * @covers ::description
     */
    public function test_description_hides_setup_when_quiz_closed(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - DAYSECS,
            'timeclose' => time() - HOURSECS,
            'overduehandling' => 'autosubmit',
            'graceperiod' => 0,
        ]);

        $rule = $this->get_rule($this->student->id);
        $description = $rule->description();

        $this->assertContains(get_string('requireproctoring', 'quizaccess_ethiclens'), $description);
        $this->assertStringNotContainsString('ethiclens-setup-panel', implode('', $description));
    }

    /**
     * Tests that setup UI is hidden when delay-between-attempts blocks reattempts.
     *
     * @covers ::description
     */
    public function test_description_hides_setup_when_delay_between_attempts_applies(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - DAYSECS,
            'timeclose' => 0,
            'delay1' => HOURSECS,
            'attempts' => 2,
        ]);

        $quizobj = \mod_quiz\quiz_settings::create($this->quiz->id, $this->student->id);
        $attempt = quiz_create_attempt($quizobj, 1, false, time() - 300, false, $this->student->id);
        $attempt->timefinish = time() - 300;
        $attempt->timemodified = $attempt->timefinish;
        $attempt->state = \mod_quiz\quiz_attempt::FINISHED;
        $DB->insert_record('quiz_attempts', $attempt);

        $rule = $this->get_rule($this->student->id);
        $description = $rule->description();

        $this->assertContains(get_string('requireproctoring', 'quizaccess_ethiclens'), $description);
        $this->assertStringNotContainsString('ethiclens-setup-panel', implode('', $description));
    }

    /**
     * Tests that the setup UI is shown when quiz is available.
     *
     * @covers ::description
     */
    public function test_description_shows_setup_when_quiz_available(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - HOURSECS,
            'timeclose' => time() + HOURSECS,
        ]);

        $rule = $this->get_rule($this->student->id);
        $description = $rule->description();

        $this->assertContains(get_string('requireproctoring', 'quizaccess_ethiclens'), $description);
        $this->assertStringContainsString('ethiclens-setup-panel', implode('', $description));
    }

    /**
     * Teachers always see the per-session capacity guardrail (ADR-0025).
     *
     * @covers ::description
     */
    public function test_description_shows_capacity_notice_for_teacher(): void {
        $rule = $this->get_rule($this->teacher->id);
        $description = implode('', $rule->description());

        $max = api_client::get_max_student_participants();
        $this->assertStringContainsString(
            get_string('capacity_notice', 'quizaccess_ethiclens', $max),
            $description
        );
    }

    /**
     * An overflow warning is added when candidates exceed the session cap.
     *
     * @covers ::description
     */
    public function test_description_warns_when_candidates_exceed_cap(): void {
        set_config('max_student_participants_per_run', 1, 'quizaccess_ethiclens');

        // Two attempt-capable students vs a cap of one.
        $extra = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($extra->id, $this->course->id, 'student');

        $rule = $this->get_rule($this->teacher->id);
        $description = implode('', $rule->description());

        $this->assertStringContainsString(
            get_string('capacity_overflow', 'quizaccess_ethiclens', (object) [
                'count' => 2,
                'max' => 1,
            ]),
            $description
        );
    }

    /**
     * An in-flight attempt must not expose Moodle's native "Continue your
     * attempt" button on view.php: description() clears the "setup complete"
     * access gate on every load (so prevent_access() keeps the rule
     * unsatisfied), while keeping the Tab-2 markers intact.
     *
     * @covers ::description
     * @covers ::prevent_access
     */
    public function test_description_clears_access_gate_but_keeps_tab2_markers_while_unfinished(): void {
        global $DB, $SESSION;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - HOURSECS,
            'timeclose' => time() + HOURSECS,
        ]);

        $quizobj = \mod_quiz\quiz_settings::create($this->quiz->id, $this->student->id);
        $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, $this->student->id);
        $attempt->state = \mod_quiz\quiz_attempt::IN_PROGRESS;
        $attempt->timefinish = 0;
        $attempt->timemodified = time();
        $DB->insert_record('quiz_attempts', $attempt);

        $rule = $this->get_rule($this->student->id);

        // Set after get_rule(): creating the rule / setting the user resets $SESSION.
        $SESSION->ethiclenscheckedquizzes = [$this->quiz->id => true];
        $SESSION->ethiclens_sessions = [$this->quiz->id => ['block_id' => 'block-x']];

        // Sanity: the attempt is unfinished.
        $this->assertTrue(
            \quizaccess_ethiclens\observer::has_unfinished_attempt($this->quiz->id, $this->student->id)
        );

        $rule->description();

        // The access gate is cleared on view.php, so the native start/continue
        // button is not rendered and prevent_access() keeps blocking.
        $this->assertFalse(isset($SESSION->ethiclenscheckedquizzes[$this->quiz->id]));
        $result = $rule->prevent_access();
        $this->assertIsString($result);
        $this->assertStringContainsString('id="pa-prevent-msg"', $result);

        // The Tab-2 markers are preserved for the open popup.
        $this->assertTrue(isset($SESSION->ethiclens_sessions[$this->quiz->id]));

        unset($SESSION->ethiclens_sessions);
    }

    /**
     * Tests that the scoped CSS keeps the acceptance checkbox attached to its
     * label across Bootstrap 4 and Bootstrap 5 layouts.
     *
     * @covers ::description
     */
    public function test_description_centers_acceptance_checkbox_with_label(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - HOURSECS,
            'timeclose' => time() + HOURSECS,
        ]);

        $rule = $this->get_rule($this->student->id);
        $description = implode('', $rule->description());

        // The wrapper becomes a centered flex row regardless of the Bootstrap
        // version in use.
        $this->assertStringContainsString(
            '#ethiclens-setup-panel .form-check {display:flex',
            $description
        );
        // The input stops being absolutely positioned (BS4) or floated (BS5).
        $this->assertStringContainsString(
            '#ethiclens-setup-panel .form-check .form-check-input {position:static;float:none;margin:0;flex:0 0 auto;}',
            $description
        );
        // The input+label pair sits in a nowrap inner row so a long label wraps
        // its own text instead of dropping below the checkbox.
        $this->assertStringContainsString(
            '#ethiclens-setup-panel .form-check .ethiclens-accept-row '
                . '{display:flex;flex-wrap:nowrap;align-items:center;gap:0.5rem;min-width:0;}',
            $description
        );
        $this->assertStringContainsString(
            'class="ethiclens-accept-row"',
            $description
        );
        // The "Start setup" button is centered too.
        $this->assertStringContainsString(
            '#ethiclens-setup-panel #ethiclens-start-setup-btn {display:block;margin-left:auto;margin-right:auto;}',
            $description
        );
    }

    /**
     * Tests that the "Start setup" button is rendered server-side (present on
     * the first paint, not injected by proctoring.js).
     *
     * @covers ::description
     */
    public function test_description_renders_start_setup_button_server_side(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - HOURSECS,
            'timeclose' => time() + HOURSECS,
        ]);

        $rule = $this->get_rule($this->student->id);
        $description = implode('', $rule->description());

        $this->assertStringContainsString('id="ethiclens-start-setup-btn"', $description);
        $this->assertStringContainsString('class="btn btn-primary mt-2 mb-2"', $description);
        $this->assertStringContainsString('disabled="disabled"', $description);
        $this->assertStringContainsString('aria-busy="true"', $description);
        $this->assertStringContainsString('aria-describedby="ethiclens-start-status"', $description);
        $this->assertStringContainsString('id="ethiclens-start-status"', $description);
        $this->assertStringContainsString(
            get_string('preflight_start_setup', 'quizaccess_ethiclens'),
            $description
        );
    }

    /**
     * The Monitor link handed to teachers carries a session key.
     *
     * @covers ::description
     */
    public function test_description_monitor_link_includes_sesskey(): void {
        $rule = $this->get_rule($this->teacher->id);
        $description = implode('', $rule->description());

        $this->assertMatchesRegularExpression(
            '~monitor_redirect\.php\?[^"]*sesskey=~',
            $description
        );
    }

    /**
     * Tests that duplicate-device end message is passed to the JS config.
     *
     * @covers ::description
     */
    public function test_description_passes_duplicate_device_message_to_js_config(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - HOURSECS,
            'timeclose' => time() + HOURSECS,
        ]);

        $rule = $this->get_rule($this->student->id);
        $description = implode('', $rule->description());

        $this->assertStringContainsString('data-config="', $description);
        $this->assertStringContainsString('session_end_duplicate_device', $description);
        $this->assertStringContainsString(
            get_string('session_end_duplicate_device', 'quizaccess_ethiclens'),
            html_entity_decode($description)
        );
    }

    /**
     * Tests that session-ended message is passed to the JS config.
     *
     * @covers ::description
     */
    public function test_description_passes_session_ended_message_to_js_config(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - HOURSECS,
            'timeclose' => time() + HOURSECS,
        ]);

        $rule = $this->get_rule($this->student->id);
        $description = implode('', $rule->description());

        $this->assertStringContainsString('data-config="', $description);
        $this->assertStringContainsString('session_end_finished', $description);
        $this->assertStringContainsString(
            get_string('session_end_finished', 'quizaccess_ethiclens'),
            html_entity_decode($description)
        );
    }

    /**
     * Tests that the practice-mode session-ended message is passed to the JS
     * config so the glue layer can show a practice-specific notice instead of
     * the generic demo one.
     *
     * @covers ::description
     */
    public function test_description_passes_practice_mode_end_message_to_js_config(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - HOURSECS,
            'timeclose' => time() + HOURSECS,
        ]);

        $rule = $this->get_rule($this->student->id);
        $description = implode('', $rule->description());

        $this->assertStringContainsString('data-config="', $description);
        $this->assertStringContainsString('session_end_practice', $description);
        $this->assertStringContainsString(
            get_string('session_end_practice', 'quizaccess_ethiclens'),
            html_entity_decode($description)
        );
    }

    /**
     * Tests that the preflight-lease expiry message is passed to the JS config
     * so the glue layer can explain that the reservation was released before
     * the student ever started, instead of reusing the demo/practice limit
     * wording.
     *
     * @covers ::description
     */
    public function test_description_passes_preflight_expired_message_to_js_config(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - HOURSECS,
            'timeclose' => time() + HOURSECS,
        ]);

        $rule = $this->get_rule($this->student->id);
        $description = implode('', $rule->description());

        $this->assertStringContainsString('data-config="', $description);
        $this->assertStringContainsString('session_end_preflight_expired', $description);
        $this->assertStringContainsString(
            get_string('session_end_preflight_expired', 'quizaccess_ethiclens'),
            html_entity_decode($description)
        );
    }

    /**
     * Block-cap end (ADR-0019): both the end message and the retry label must
     * reach the JS glue config, otherwise the block-limit message and the
     * "Retry" button silently fall back to hardcoded English.
     *
     * @covers ::description
     */
    public function test_description_passes_session_limit_reached_and_retry_to_js_config(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - HOURSECS,
            'timeclose' => time() + HOURSECS,
        ]);

        $rule = $this->get_rule($this->student->id);
        $description = implode('', $rule->description());
        $decoded = html_entity_decode($description);

        $this->assertStringContainsString('data-config="', $description);
        $this->assertStringContainsString('session_end_limit_reached', $description);
        $this->assertStringContainsString('session_setup_retry', $description);
        $this->assertStringContainsString(
            get_string('session_end_limit_reached', 'quizaccess_ethiclens'),
            $decoded
        );
        $this->assertStringContainsString(
            get_string('session_setup_retry', 'quizaccess_ethiclens'),
            $decoded
        );
    }

    /**
     * The SDK URL is cache-busted with the SDK build id from the frontend
     * manifest (decoupled from the plugin version).
     *
     * @covers ::description
     */
    public function test_description_sdk_url_uses_build_id_cache_buster(): void {
        global $DB;

        $DB->update_record('quiz', (object) [
            'id' => $this->quiz->id,
            'timeopen' => time() - HOURSECS,
            'timeclose' => time() + HOURSECS,
        ]);

        // Mock the frontend manifest fetch so get_sdk_build_id() returns a value.
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('get')->willReturn(json_encode(['version' => 'sdkbuild123']));
        \quizaccess_ethiclens\api_client::set_mock_curl($curlmock);

        try {
            $cache = \cache::make('quizaccess_ethiclens', 'i18n_metadata');
            $cache->delete('sdk_build_id');
        } catch (\Throwable $exception) {
            debugging('EthicLens: SDK build id cache purge failed: ' . $exception->getMessage(), DEBUG_DEVELOPER);
        }

        $rule = $this->get_rule($this->student->id);
        $description = implode('', $rule->description());

        $this->assertStringContainsString('ethiclens-client.js?v=sdkbuild123', $description);

        \quizaccess_ethiclens\api_client::set_mock_curl(null);
    }

    /**
     * The Tab-2 overlay config uses the mode and demo expiry stored in SESSION
     * by ajax_proctoring_ready.php (authoritative window), and the per-session
     * max_duration from the unlock response.
     *
     * @covers ::build_monitor_config
     */
    public function test_build_monitor_config_reads_session_mode_and_expiry(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);
        $SESSION->ethiclens_sessions[$this->quiz->id] = [
            'mode' => 'demo',
            'max_duration' => 420,
            'demo_expires_at' => 1750000000000,
        ];

        $config = $rule->build_monitor_config(false);

        $this->assertSame('demo', $config['mode']);
        $this->assertSame(420, $config['maxDuration']);
        $this->assertSame(1750000000000, $config['demoExpiresAt']);
        $this->assertSame((int) $this->student->id, $config['userId']);
    }

    /**
     * The monitor config carries the page and live attempt ids as integers.
     *
     * @covers ::build_monitor_config
     */
    public function test_build_monitor_config_includes_attempt_scope(): void {
        $rule = $this->get_rule($this->student->id);

        $config = $rule->build_monitor_config(false, 123, 456);
        $this->assertSame(123, $config['attemptId']);
        $this->assertSame(456, $config['currentAttemptId']);

        $unknown = $rule->build_monitor_config(false, 0, null);
        $this->assertSame(0, $unknown['attemptId']);
        $this->assertSame(0, $unknown['currentAttemptId']);
    }

    /**
     * Review uses the supervised attempt's block id, not a newer session's.
     *
     * @covers ::apply_supervised_review_scope
     */
    public function test_apply_supervised_review_scope_marker_a_wins_over_new_session_b(): void {
        $config = [
            'blockId' => 'block-new-session',
            'attemptId' => 0,
            'currentAttemptId' => 0,
        ];
        $marker = [
            'attemptid' => 101,
            'blockid' => 'block-attempt-a',
        ];

        $result = \quizaccess_ethiclens::apply_supervised_review_scope(
            $config,
            101,
            $marker
        );

        $this->assertSame(101, $result['attemptId']);
        $this->assertSame(101, $result['currentAttemptId']);
        $this->assertSame('block-attempt-a', $result['blockId']);
        $this->assertNotSame('block-new-session', $result['blockId']);
    }

    /**
     * Review of a different attempt stays fail-closed.
     *
     * @covers ::apply_supervised_review_scope
     */
    public function test_apply_supervised_review_scope_rejects_other_attempt(): void {
        $result = \quizaccess_ethiclens::apply_supervised_review_scope(
            ['blockId' => 'block-new-session', 'attemptId' => 0, 'currentAttemptId' => 0],
            102,
            ['attemptid' => 101, 'blockid' => 'block-attempt-a']
        );

        $this->assertSame(102, $result['attemptId']);
        $this->assertSame(0, $result['currentAttemptId']);
    }

    /**
     * A missing marker or an empty block id is fail-closed.
     *
     * @covers ::apply_supervised_review_scope
     */
    public function test_apply_supervised_review_scope_rejects_missing_scope(): void {
        $base = [
            'blockId' => 'block-new-session',
            'attemptId' => 0,
            'currentAttemptId' => 0,
        ];

        $missing = \quizaccess_ethiclens::apply_supervised_review_scope(
            $base,
            101,
            null
        );
        $this->assertSame(0, $missing['currentAttemptId']);

        $emptyblock = \quizaccess_ethiclens::apply_supervised_review_scope(
            $base,
            101,
            ['attemptid' => 101, 'blockid' => '']
        );
        $this->assertSame(0, $emptyblock['currentAttemptId']);
    }

    /**
     * Without a SESSION entry the overlay config falls back to the site mode
     * and demo duration; in demo mode a missing expiry is approximated so a
     * countdown always shows.
     *
     * @covers ::build_monitor_config
     */
    public function test_build_monitor_config_falls_back_without_session(): void {
        global $SESSION;

        $rule = $this->get_rule($this->student->id);
        unset($SESSION->ethiclens_sessions[$this->quiz->id]);

        $before = time();
        $config = $rule->build_monitor_config(false);

        $this->assertSame(\quizaccess_ethiclens\api_client::get_mode(), $config['mode']);
        $this->assertSame(\quizaccess_ethiclens\api_client::get_max_demo_session_duration(), $config['maxDuration']);
        $expected = ($before + $config['maxDuration']) * 1000;
        $this->assertGreaterThanOrEqual($expected, $config['demoExpiresAt']);
    }

    /**
     * The per-quiz practice mode flag is persisted by save_settings and exposed
     * by get_settings_sql for native settings loading.
     *
     * @covers ::save_settings
     * @covers ::get_settings_sql
     */
    public function test_practice_mode_setting_round_trip(): void {
        global $DB;

        // Default row has practice mode disabled.
        $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $this->quiz->id]);
        $this->assertEquals(0, (int) $record->practice_mode);

        // Save with practice mode enabled.
        $this->quiz->ethiclens_enabled = 1;
        $this->quiz->ethiclens_pii_format = 'fullname';
        $this->quiz->ethiclens_practice_mode = 1;
        \quizaccess_ethiclens::save_settings($this->quiz);

        $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $this->quiz->id]);
        $this->assertEquals(1, (int) $record->practice_mode);

        [$fields] = \quizaccess_ethiclens::get_settings_sql($this->quiz->id);
        $this->assertStringContainsString('practice_mode AS ethiclens_practice_mode', $fields);
    }

    /**
     * Existing quizzes keep the gate disabled; new quizzes default enabled.
     * The teacher can explicitly opt out or opt in (ADR-0030).
     *
     * @covers ::save_settings
     * @covers ::get_settings_sql
     */
    public function test_require_fullscreen_setting_round_trip(): void {
        global $DB;

        $this->quiz->ethiclens_enabled = 1;
        $this->quiz->ethiclens_pii_format = 'fullname';
        $this->quiz->ethiclens_practice_mode = 0;

        // A partial/legacy save on an existing record preserves its value.
        unset($this->quiz->ethiclens_require_fullscreen);
        \quizaccess_ethiclens::save_settings($this->quiz);
        $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $this->quiz->id]);
        $this->assertEquals(0, (int) $record->require_fullscreen);

        // An explicit opt-out persists.
        $this->quiz->ethiclens_require_fullscreen = 0;
        \quizaccess_ethiclens::save_settings($this->quiz);
        $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $this->quiz->id]);
        $this->assertEquals(0, (int) $record->require_fullscreen);

        // An explicit enable persists.
        $this->quiz->ethiclens_require_fullscreen = 1;
        \quizaccess_ethiclens::save_settings($this->quiz);
        $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $this->quiz->id]);
        $this->assertEquals(1, (int) $record->require_fullscreen);

        // A brand-new quiz without an explicit value defaults to enabled.
        $newquiz = $this->create_quiz_for_tests(
            $this->getDataGenerator()->get_plugin_generator('mod_quiz')
        );
        $newquiz->ethiclens_enabled = 1;
        $newquiz->ethiclens_pii_format = 'fullname';
        $newquiz->ethiclens_practice_mode = 0;
        unset($newquiz->ethiclens_require_fullscreen);
        \quizaccess_ethiclens::save_settings($newquiz);
        $newrecord = $DB->get_record('quizaccess_ethiclens', ['quizid' => $newquiz->id]);
        $this->assertEquals(1, (int) $newrecord->require_fullscreen);

        [$fields] = \quizaccess_ethiclens::get_settings_sql($this->quiz->id);
        $this->assertStringContainsString(
            'require_fullscreen AS ethiclens_require_fullscreen',
            $fields
        );
    }

    /**
     * A site-wide fullscreen default of disabled applies to new quizzes.
     *
     * @covers ::save_settings
     * @covers \quizaccess_ethiclens\fullscreen_policy::site_default
     */
    public function test_require_fullscreen_new_quiz_uses_site_default(): void {
        global $DB;

        // Historical behaviour: fullscreen enabled when the setting is unset.
        $this->assertEquals(1, fullscreen_policy::site_default());

        set_config('default_require_fullscreen', 0, 'quizaccess_ethiclens');
        $this->assertEquals(0, fullscreen_policy::site_default());

        $newquiz = $this->create_quiz_for_tests(
            $this->getDataGenerator()->get_plugin_generator('mod_quiz')
        );
        $newquiz->ethiclens_enabled = 1;
        $newquiz->ethiclens_pii_format = 'fullname';
        $newquiz->ethiclens_practice_mode = 0;
        unset($newquiz->ethiclens_require_fullscreen);
        \quizaccess_ethiclens::save_settings($newquiz);

        $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $newquiz->id]);
        $this->assertEquals(0, (int) $record->require_fullscreen);
    }

    /**
     * Upgrade from 2026093000 adds the column disabled for existing rows.
     *
     * @coversNothing
     */
    public function test_upgrade_from_previous_version_keeps_existing_quiz_disabled(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $tablename = 'quizaccess_ethiclens_uprobe';
        $table = new \xmldb_table($tablename);
        $table->add_field('id', \XMLDB_TYPE_INTEGER, '10', null, \XMLDB_NOTNULL, \XMLDB_SEQUENCE, null);
        $table->add_field('quizid', \XMLDB_TYPE_INTEGER, '10', null, \XMLDB_NOTNULL, null, null);
        $table->add_field('enabled', \XMLDB_TYPE_INTEGER, '1', null, \XMLDB_NOTNULL, null, '0');
        $table->add_field('practice_mode', \XMLDB_TYPE_INTEGER, '1', null, \XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', \XMLDB_KEY_PRIMARY, ['id']);

        require_once(__DIR__ . '/../db/upgrade.php');

        $dbman->create_table($table);
        try {
            $DB->insert_record($tablename, ['quizid' => 101, 'enabled' => 1]);

            \quizaccess_ethiclens_upgrade_require_fullscreen($dbman, $tablename);

            $row = $DB->get_record($tablename, ['quizid' => 101]);
            $this->assertEquals(0, (int) $row->require_fullscreen);

            $columns = $DB->get_columns($tablename);
            $this->assertEquals(0, (int) $columns['require_fullscreen']->default_value);
        } finally {
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
        }
    }

    /**
     * The 0.10.1 upgrade fixes the default without rewriting stored rows.
     *
     * @coversNothing
     */
    public function test_upgrade_does_not_rewrite_existing_fullscreen_values(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $tablename = 'quizaccess_ethiclens_uprobe2';
        $table = new \xmldb_table($tablename);
        $table->add_field('id', \XMLDB_TYPE_INTEGER, '10', null, \XMLDB_NOTNULL, \XMLDB_SEQUENCE, null);
        $table->add_field('quizid', \XMLDB_TYPE_INTEGER, '10', null, \XMLDB_NOTNULL, null, null);
        $table->add_field('practice_mode', \XMLDB_TYPE_INTEGER, '1', null, \XMLDB_NOTNULL, null, '0');
        $table->add_field('require_fullscreen', \XMLDB_TYPE_INTEGER, '1', null, \XMLDB_NOTNULL, null, '1');
        $table->add_key('primary', \XMLDB_KEY_PRIMARY, ['id']);

        require_once(__DIR__ . '/../db/upgrade.php');

        $dbman->create_table($table);
        try {
            $DB->insert_record($tablename, ['quizid' => 102, 'practice_mode' => 0, 'require_fullscreen' => 1]);
            \quizaccess_ethiclens_upgrade_require_fullscreen($dbman, $tablename);

            $row = $DB->get_record($tablename, ['quizid' => 102]);
            $this->assertEquals(1, (int) $row->require_fullscreen);
            $columns = $DB->get_columns($tablename);
            $this->assertEquals(0, (int) $columns['require_fullscreen']->default_value);
        } finally {
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
        }
    }

    /**
     * The monitor config exposes the opt-in gate so monitor.js can enforce it.
     *
     * @covers ::build_monitor_config
     */
    public function test_build_monitor_config_exposes_require_fullscreen(): void {
        global $DB;

        $DB->set_field(
            'quizaccess_ethiclens',
            'require_fullscreen',
            1,
            ['quizid' => $this->quiz->id]
        );

        $rule = $this->get_rule($this->student->id);
        $config = $rule->build_monitor_config(true);

        $this->assertArrayHasKey('requireFullScreen', $config);
        $this->assertTrue($config['requireFullScreen']);
    }

    /**
     * The fullscreen gate shell is server-rendered with the controls and OS
     * hints monitor.js binds to.
     *
     * @covers ::render_fullscreen_gate
     */
    public function test_fullscreen_gate_markup_contains_controls(): void {
        $rule = $this->get_rule($this->student->id);

        $method = new \ReflectionMethod(\quizaccess_ethiclens::class, 'render_fullscreen_gate');
        $method->setAccessible(true);
        $html = $method->invoke($rule);

        $this->assertStringContainsString('id="ethiclens-fullscreen-gate"', $html);
        $this->assertStringContainsString('id="ethiclens-fullscreen-gate-title"', $html);
        $this->assertStringContainsString('tabindex="-1"', $html);
        $this->assertStringContainsString('role="alertdialog"', $html);
        $this->assertStringContainsString('aria-modal="true"', $html);
        $this->assertStringContainsString('aria-hidden="false"', $html);
        $this->assertStringNotContainsString('id="ethiclens-fullscreen-gate-primary"', $html);
        $this->assertStringContainsString('id="ethiclens-fullscreen-gate-problem"', $html);
        $this->assertStringContainsString('id="ethiclens-fullscreen-gate-skip"', $html);
        $this->assertStringContainsString('id="ethiclens-fullscreen-gate-hint-windows"', $html);
        $this->assertStringContainsString('id="ethiclens-fullscreen-gate-hint-macos"', $html);
        $this->assertStringContainsString('data-os="windows"', $html);
        $this->assertStringContainsString('data-os="macos"', $html);
        $this->assertStringContainsString('<kbd class="ethiclens-kbd">F11</kbd>', $html);
        $this->assertStringContainsString('<kbd class="ethiclens-kbd">Ctrl</kbd>', $html);
        $this->assertStringContainsString('<kbd class="ethiclens-kbd">Cmd</kbd>', $html);
        $this->assertStringContainsString('<kbd class="ethiclens-kbd">F</kbd>', $html);
    }

    /**
     * When a quiz submits no explicit PII format, save_settings persists the
     * site-wide default instead of a hardcoded fallback.
     *
     * @covers ::save_settings
     */
    public function test_save_settings_uses_site_default_pii_format(): void {
        global $DB;

        set_config('default_pii_format', 'anonymous', 'quizaccess_ethiclens');

        $this->quiz->ethiclens_enabled = 1;
        $this->quiz->ethiclens_pii_format = '';
        $this->quiz->ethiclens_practice_mode = 0;
        \quizaccess_ethiclens::save_settings($this->quiz);

        $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $this->quiz->id]);
        $this->assertSame('anonymous', $record->pii_format);
    }

    /**
     * The popup window.open options string is a local mirror of
     * popup_action::get_js_options() formatting: integers as "key=value",
     * booleans as a bare "key" (true) or "key=0" (false), comma-separated,
     * with no trailing comma.
     *
     * @covers ::build_popup_options_string
     */
    public function test_build_popup_options_string_format(): void {
        $this->assertSame(
            'left=0,width=800,scrollbars,toolbar=0',
            \quizaccess_ethiclens::build_popup_options_string([
                'left' => 0,
                'width' => 800,
                'scrollbars' => true,
                'toolbar' => false,
            ])
        );
    }

    /**
     * Regression guard for the exact features passed to the core
     * window.openpopup() helper when opening the quiz popup. The array mirrors
     * quizaccess_securewindow::$popupoptions (notably fullscreen => true), so
     * both the primary auto-open and the core fallback path maximise.
     *
     * @covers ::get_popup_options
     * @covers ::build_popup_options_string
     */
    public function test_quiz_popup_options_string_is_stable(): void {
        $rule = $this->get_rule($this->student->id);

        $this->assertSame(
            'left=0,top=0,fullscreen,scrollbars,resizeable=0,directories=0,'
                . 'toolbar=0,titlebar=0,location=0,status=0,menubar=0',
            \quizaccess_ethiclens::build_popup_options_string($rule->get_popup_options())
        );
    }

    /**
     * Tab 2 (and summary/review) must use the core 'secure' page layout so the
     * chrome matches quizaccess_securewindow: minimal navbar, no course-index
     * drawer, and blocks rendered inline. The securewindow key/mouse/print JS
     * is intentionally NOT loaded.
     *
     * Uses a preview user, so setup_attempt_page() takes the lightweight early
     * return path (no SDK URL resolution or JS injection) while still covering
     * the layout assignment, which happens for every user.
     *
     * @covers ::setup_attempt_page
     */
    public function test_setup_attempt_page_uses_secure_layout(): void {
        $rule = $this->get_rule($this->teacher->id);

        $page = new \moodle_page();
        $rule->setup_attempt_page($page);

        $this->assertSame('secure', $page->pagelayout);
    }

    /**
     * The monitor config must be queued in the AMD footer block before the
     * monitor module runs. Moodle emits js_call_amd() code before js_init_code(),
     * so a js_init_code() config would race the module callback and can leave
     * Tab 2 without the SDK overlay.
     *
     * @covers ::setup_attempt_page
     */
    public function test_setup_attempt_page_queues_monitor_config_before_init(): void {
        $rule = $this->get_rule($this->student->id);

        $page = new \moodle_page();
        $page->set_url(new \moodle_url('/mod/quiz/review.php', ['attempt' => 1]));
        $page->set_context(\context_module::instance($this->quiz->cmid));
        $rule->setup_attempt_page($page);

        $footer = $page->requires->get_end_code();
        $configpos = strpos($footer, 'window.ethiclensMonitorConfig');
        $initpos = strpos($footer, "require(['quizaccess_ethiclens/monitor']");

        $this->assertNotFalse($configpos);
        $this->assertNotFalse($initpos);
        $this->assertLessThan($initpos, $configpos);
    }

    /**
     * The fullscreen gate markup must also be queued before monitor.init().
     * initFullscreenGate() retries when the node is absent, but the normal path
     * must still bind immediately instead of waiting for a retry tick.
     *
     * @covers ::setup_attempt_page
     */
    public function test_setup_attempt_page_queues_fullscreen_gate_before_init(): void {
        global $DB;

        $DB->set_field('quizaccess_ethiclens', 'require_fullscreen', 1, ['quizid' => $this->quiz->id]);
        $this->quiz->ethiclens_require_fullscreen = 1;
        $rule = $this->get_rule($this->student->id);

        $page = new \moodle_page();
        $page->set_url(new \moodle_url('/mod/quiz/attempt.php', ['attempt' => 1]));
        $page->set_context(\context_module::instance($this->quiz->cmid));
        $rule->setup_attempt_page($page);

        $footer = $page->requires->get_end_code();
        $gatepos = strpos($footer, 'ethiclens-fullscreen-gate');
        $initpos = strpos($footer, "require(['quizaccess_ethiclens/monitor']");

        $this->assertNotFalse($gatepos);
        $this->assertNotFalse($initpos);
        $this->assertLessThan($initpos, $gatepos);
    }
}
