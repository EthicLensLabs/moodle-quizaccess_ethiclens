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
Feature: Configure EthicLens plugin settings
  In order to enable live proctoring for exams
  As an administrator
  I need to configure plugin settings following visibility rules

  Scenario: Admin sees only unconditional settings by default
    Given I log in as "admin"
    And I navigate to "Plugins > Activity modules > Quiz > Access rules > EthicLens" in site administration
    Then I should not see "API URL"
    And I should not see "Frontend URL"
    And I should not see "Portal URL"
    And I should see "Connection Status"
    And I should see "Default student name format"

  Scenario: Admin sets the site-wide default student name format
    Given I log in as "admin"
    And I navigate to "Plugins > Activity modules > Quiz > Access rules > EthicLens" in site administration
    And I set the field "Default student name format" to "Anonymous (Student + ID)"
    And I press "Save changes"
    Then the site-wide default PII format should be "anonymous"
