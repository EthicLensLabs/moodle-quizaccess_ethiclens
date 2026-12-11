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
 * Unit tests for the Moodle quiz Timing resolver (ADR-0018).
 *
 * The plugin no longer computes a TTL: it only resolves the effective close and
 * grace. Covers the two resolution modes:
 *
 * - run-wide: latest close across all overrides (supervisor).
 * - per-user: Moodle's own `quiz_update_effective_access` precedence, i.e.
 *   user override > most permissive group override > quiz default (student).
 *
 * `timeopen`/`timelimit` do not bound the run (ADR-0018 §1).
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversDefaultClass \quizaccess_ethiclens\session_ttl
 */
final class session_ttl_test extends \advanced_testcase {
    /** @var int Reference "now" for deterministic math. */
    const NOW = 1000000000;

    /** @var int Quiz id used for override rows. */
    protected int $quizid;

    /** @var int Course id (required by quiz_update_effective_access). */
    protected int $courseid;

    /**
     * Set up before each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
        ]);
        $this->quizid = (int) $quiz->id;
        $this->courseid = (int) $course->id;
    }

    /**
     * Build a quiz record.
     *
     * @param array $fields Overrides for the default timing fields.
     * @return \stdClass
     */
    private function quiz(array $fields = []): \stdClass {
        return (object) array_merge([
            'id' => $this->quizid,
            'course' => $this->courseid,
            'timeopen' => 0,
            'timeclose' => 0,
            'timelimit' => 0,
            'overduehandling' => 'autosubmit',
            'graceperiod' => 0,
        ], $fields);
    }

    /**
     * Insert a quiz override row.
     *
     * @param array $fields
     * @return void
     */
    private function add_override(array $fields): void {
        global $DB;
        $DB->insert_record('quiz_overrides', array_merge(['quiz' => $this->quizid], $fields));
    }

    /**
     * Create a course-enrolled user and return its id.
     *
     * Enrollment is required for group membership (`groups_add_member`
     * silently returns false for non-enrolled users).
     *
     * @return int
     */
    private function user(): int {
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $this->courseid);
        return (int) $user->id;
    }

    // Run-wide (supervisor).

    /**
     * Without overrides the run-wide close is the quiz default.
     *
     * @covers ::effective_timing
     */
    public function test_run_wide_uses_quiz_default(): void {
        $timing = session_ttl::effective_timing($this->quiz(['timeclose' => self::NOW + 1000]));
        $this->assertSame(self::NOW + 1000, $timing->timeclose);
        $this->assertSame(0, $timing->grace);
    }

    /**
     * The run-wide close is the latest override.
     *
     * @covers ::effective_timing
     */
    public function test_run_wide_takes_latest_override(): void {
        $this->add_override(['timeclose' => self::NOW + 2000]);
        $this->add_override(['timeclose' => self::NOW + 3000]);

        $timing = session_ttl::effective_timing($this->quiz(['timeclose' => self::NOW + 1000]));

        $this->assertSame(self::NOW + 3000, $timing->timeclose);
    }

    /**
     * An override with close 0 disables the bound entirely.
     *
     * @covers ::effective_timing
     */
    public function test_run_wide_override_zero_is_unlimited(): void {
        $this->add_override(['timeclose' => 0]);

        $timing = session_ttl::effective_timing($this->quiz(['timeclose' => self::NOW + 1000]));

        $this->assertSame(0, $timing->timeclose);
    }

    /**
     * Grace is read from overduehandling/graceperiod.
     *
     * @covers ::effective_timing
     */
    public function test_run_wide_grace_period(): void {
        $timing = session_ttl::effective_timing($this->quiz([
            'overduehandling' => 'graceperiod',
            'graceperiod' => 600,
        ]));

        $this->assertSame(600, $timing->grace);
    }

    /**
     * Grace is ignored unless overduehandling is 'graceperiod'.
     *
     * @covers ::effective_timing
     */
    public function test_run_wide_grace_ignored_for_autosubmit(): void {
        $timing = session_ttl::effective_timing($this->quiz([
            'overduehandling' => 'autosubmit',
            'graceperiod' => 600,
        ]));

        $this->assertSame(0, $timing->grace);
    }

    // Per-user (student).

    /**
     * Without a user/group override the student gets the quiz default.
     *
     * @covers ::effective_timing
     */
    public function test_per_user_uses_quiz_default(): void {
        $timing = session_ttl::effective_timing(
            $this->quiz(['timeclose' => self::NOW + 1000]),
            $this->user(),
        );

        $this->assertSame(self::NOW + 1000, $timing->timeclose);
    }

    /**
     * A user override wins over the quiz default.
     *
     * @covers ::effective_timing
     */
    public function test_per_user_override_wins(): void {
        $userid = $this->user();
        $this->add_override(['userid' => $userid, 'timeclose' => self::NOW + 5000]);

        $timing = session_ttl::effective_timing(
            $this->quiz(['timeclose' => self::NOW + 1000]),
            $userid,
        );

        $this->assertSame(self::NOW + 5000, $timing->timeclose);
    }

    /**
     * A user override with close 0 means unlimited for that user.
     *
     * @covers ::effective_timing
     */
    public function test_per_user_override_zero_is_unlimited(): void {
        $userid = $this->user();
        $this->add_override(['userid' => $userid, 'timeclose' => 0]);

        $timing = session_ttl::effective_timing(
            $this->quiz(['timeclose' => self::NOW + 1000]),
            $userid,
        );

        $this->assertSame(0, $timing->timeclose);
    }

    /**
     * A group override applies to its members.
     *
     * @covers ::effective_timing
     */
    public function test_per_user_group_override_applies(): void {
        $userid = $this->user();
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->courseid]);
        $this->getDataGenerator()->create_group_member([
            'groupid' => $group->id,
            'userid' => $userid,
        ]);
        $this->add_override(['groupid' => $group->id, 'timeclose' => self::NOW + 4000]);

        $timing = session_ttl::effective_timing(
            $this->quiz(['timeclose' => self::NOW + 1000]),
            $userid,
        );

        $this->assertSame(self::NOW + 4000, $timing->timeclose);
    }

    /**
     * A user override beats a group override.
     *
     * @covers ::effective_timing
     */
    public function test_per_user_override_beats_group(): void {
        $userid = $this->user();
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->courseid]);
        $this->getDataGenerator()->create_group_member([
            'groupid' => $group->id,
            'userid' => $userid,
        ]);
        $this->add_override(['groupid' => $group->id, 'timeclose' => self::NOW + 4000]);
        $this->add_override(['userid' => $userid, 'timeclose' => self::NOW + 6000]);

        $timing = session_ttl::effective_timing(
            $this->quiz(['timeclose' => self::NOW + 1000]),
            $userid,
        );

        $this->assertSame(self::NOW + 6000, $timing->timeclose);
    }

    /**
     * With several group overrides Moodle picks the most permissive close.
     *
     * @covers ::effective_timing
     */
    public function test_per_user_group_overrides_pick_latest(): void {
        $userid = $this->user();
        $groupa = $this->getDataGenerator()->create_group(['courseid' => $this->courseid]);
        $groupb = $this->getDataGenerator()->create_group(['courseid' => $this->courseid]);
        $this->getDataGenerator()->create_group_member([
            'groupid' => $groupa->id,
            'userid' => $userid,
        ]);
        $this->getDataGenerator()->create_group_member([
            'groupid' => $groupb->id,
            'userid' => $userid,
        ]);
        $this->add_override(['groupid' => $groupa->id, 'timeclose' => self::NOW + 2000]);
        $this->add_override(['groupid' => $groupb->id, 'timeclose' => self::NOW + 7000]);

        $timing = session_ttl::effective_timing(
            $this->quiz(['timeclose' => self::NOW + 1000]),
            $userid,
        );

        $this->assertSame(self::NOW + 7000, $timing->timeclose);
    }

    /**
     * Per-user resolution keeps reading grace from the quiz.
     *
     * @covers ::effective_timing
     */
    public function test_per_user_grace_from_quiz(): void {
        $timing = session_ttl::effective_timing(
            $this->quiz([
                'timeclose' => self::NOW + 1000,
                'overduehandling' => 'graceperiod',
                'graceperiod' => 120,
            ]),
            $this->user(),
        );

        $this->assertSame(120, $timing->grace);
    }
}
