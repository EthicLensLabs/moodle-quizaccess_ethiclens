# This file is part of Moodle - https://moodle.org/
#
# Moodle is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version.
#
# Moodle is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with Moodle.  If not, see <https://www.gnu.org/licenses/>.
#
# @package     quizaccess_ethiclens
# @copyright   2026 onwards, EthicLens S.L.
# @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later

@mod @mod_quiz @quizaccess @quizaccess_ethiclens
Feature: Student must complete preflight check before attempting quiz
  In order to ensure exam integrity
  As a student
  I must not be able to start a proctored quiz without completing the EthicLens setup

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | 1        | teacher1@example.com |
      | student1 | Student   | 1        | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following config values are set as admin:
      | api_url      | https://api.ethiclens.com | quizaccess_ethiclens |
      | frontend_url | https://app.ethiclens.com | quizaccess_ethiclens |
    And I log in as "teacher1"
    And I add a "quiz" activity to course "Course 1" section "1"
    And I set the following fields to these values:
      | Name                 | Proctored Final Exam |
      | Description          | This is a proctored exam |
      | Enable EthicLens | Yes |
    And I press "Save and return to course"
    And I log out

  Scenario: Student views a proctored quiz and sees the preflight instructions
    Given I log in as "student1"
    And I am on the "Proctored Final Exam" "quiz activity" page
    Then I should see "EthicLens Setup"
    And I should see "I understand and accept the proctoring requirements"
    And I should see "Start setup"
    And I should not see "Attempt quiz"
    And I should not see "Attempt quiz now"
