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
Feature: Require EthicLens in a quiz
  In order to secure my exams
  As a teacher
  I need to be able to enable EthicLens live proctoring on a quiz

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | 1        | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And the following config values are set as admin:
      | api_url      | https://api.ethiclens.com | quizaccess_ethiclens |
      | frontend_url | https://app.ethiclens.com | quizaccess_ethiclens |

  Scenario: Teacher adds EthicLens restriction to a new quiz
    Given I log in as "teacher1"
    And I add a "quiz" activity to course "Course 1" section "1"
    And I set the following fields to these values:
      | Name                 | Proctored Midterm Exam |
      | Description          | This is a proctored exam |
      | Enable EthicLens | Yes |
    And I press "Save and return to course"
    Then I should see "Proctored Midterm Exam"

    When I am on the "Proctored Midterm Exam" "quiz activity" page
    Then I should see "This quiz is monitored by EthicLens live proctoring."

  Scenario: Teacher configures a quiz as a practice session
    Given I log in as "teacher1"
    And I add a "quiz" activity to course "Course 1" section "1"
    And I set the following fields to these values:
      | Name                                | Practice Quiz           |
      | Description                         | This is a practice quiz |
      | Enable EthicLens                | Yes                     |
      | Practice mode (no credit consumed) | Yes                     |
    And I press "Save and return to course"
    Then the practice mode setting for quiz "Practice Quiz" should be "Yes"

  Scenario: Practice quizzes use a practice-specific end message
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Student   | 1        | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student1 | C1     | student |
    And I log in as "teacher1"
    And I add a "quiz" activity to course "Course 1" section "1"
    And I set the following fields to these values:
      | Name                                | Practice Quiz           |
      | Description                         | This is a practice quiz |
      | Enable EthicLens                | Yes                     |
      | Practice mode (no credit consumed) | Yes                     |
    And I press "Save and return to course"
    And I log out
    And I log in as "student1"
    And I am on the "Practice Quiz" "quiz activity" page
    Then the EthicLens setup config should expose the "session_end_practice" message
