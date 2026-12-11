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
 * Event observer registration for the EthicLens quiz access rule.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        // Billable license activation is anchored to the real quiz start
        // (ADR-0016): see \quizaccess_ethiclens\observer.
        'eventname' => '\mod_quiz\event\attempt_started',
        'callback'  => '\quizaccess_ethiclens\observer::attempt_started',
    ],
    [
        // Submitting the attempt ends the supervision session: the continuous
        // session is closed, the mobile identity is removed and the next
        // preflight allocates a fresh billable block ("one block per attempt").
        'eventname' => '\mod_quiz\event\attempt_submitted',
        'callback'  => '\quizaccess_ethiclens\observer::attempt_submitted',
    ],
];
