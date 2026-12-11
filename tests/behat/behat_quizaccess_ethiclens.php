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
 * Behat steps for the EthicLens quiz access rule.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../../lib/behat/behat_base.php');

use Behat\Mink\Exception\ExpectationException;

/**
 * Steps definitions related to the EthicLens quiz access rule.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */
class behat_quizaccess_ethiclens extends behat_base {
    /**
     * Assert the persisted practice mode setting for a quiz.
     *
     * @Then /^the practice mode setting for quiz "(?P<quizname>(?:[^"]|\\")*)" should be "(?P<expected>(?:[^"]|\\")*)"$/
     * @param string $quizname Quiz name.
     * @param string $expected Expected value ("Yes" or "No").
     */
    public function the_practice_mode_setting_for_quiz_should_be(string $quizname, string $expected): void {
        global $DB;

        $quiz = $DB->get_record('quiz', ['name' => $quizname], 'id', MUST_EXIST);
        $record = $DB->get_record('quizaccess_ethiclens', ['quizid' => $quiz->id]);
        if (empty($record)) {
            throw new ExpectationException(
                'No EthicLens settings found for quiz "' . $quizname . '".',
                $this->getSession()
            );
        }

        $actual = !empty($record->practice_mode) ? 'Yes' : 'No';
        if ($actual !== $expected) {
            throw new ExpectationException(
                'Expected practice mode "' . $expected . '" for quiz "' . $quizname
                    . '" but found "' . $actual . '".',
                $this->getSession()
            );
        }
    }

    /**
     * Assert the site-wide default PII format stored in configuration.
     *
     * @Then /^the site-wide default PII format should be "(?P<expected>[a-z]+)"$/
     * @param string $expected Expected format key.
     */
    public function the_site_wide_default_pii_format_should_be(string $expected): void {
        $actual = (string) get_config('quizaccess_ethiclens', 'default_pii_format');
        if ($actual !== $expected) {
            throw new ExpectationException(
                'Expected the site-wide default PII format to be "' . $expected
                    . '" but found "' . $actual . '".',
                $this->getSession()
            );
        }
    }

    /**
     * Assert the setup panel exposes a given language string to the JS glue
     * config (the server-side half of the end-of-session messaging).
     *
     * @Then /^the EthicLens setup config should expose the "(?P<key>[a-z_]+)" message$/
     * @param string $key Language string key without the component prefix.
     */
    public function the_ethiclens_setup_config_should_expose_the_message(string $key): void {
        $panel = $this->getSession()->getPage()->find('css', '#ethiclens-setup-panel');
        if (!$panel) {
            throw new ExpectationException(
                'EthicLens setup panel (#ethiclens-setup-panel) was not found on the page.',
                $this->getSession()
            );
        }

        $config = json_decode((string) $panel->getAttribute('data-config'), true);
        if (!is_array($config) || !isset($config['str'][$key])) {
            throw new ExpectationException(
                'The EthicLens setup config does not expose the "' . $key . '" string.',
                $this->getSession()
            );
        }

        $expected = get_string($key, 'quizaccess_ethiclens');
        if ($config['str'][$key] !== $expected) {
            throw new ExpectationException(
                'Expected "' . $key . '" to be "' . $expected . '" but found "'
                    . $config['str'][$key] . '".',
                $this->getSession()
            );
        }
    }
}
