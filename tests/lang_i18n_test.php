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
 * Unit tests for i18n contract and language coverage.
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversDefaultClass \quizaccess_ethiclens\api_client
 */
final class lang_i18n_test extends \advanced_testcase {
    /**
     * Ensure SDK i18n payload uses canonical dotted keys.
     *
     * @covers ::get_i18n_strings
     */
    public function test_sdk_i18n_payload_uses_dotted_keys(): void {
        $this->resetAfterTest(true);
        $method = new \ReflectionMethod(\quizaccess_ethiclens\api_client::class, 'get_i18n_strings');
        $method->setAccessible(true);

        $sdkstrings = $method->invoke(null, 'sdk');

        $this->assertIsArray($sdkstrings);
        $this->assertArrayHasKey('sdk.preflight.step1.title', $sdkstrings);
        $this->assertArrayHasKey('sdk.overlay.chat.send', $sdkstrings);

        foreach ($sdkstrings as $key => $value) {
            $this->assertStringStartsWith('sdk.', $key);
            $this->assertStringNotContainsString('_', $key);
            $this->assertNotSame('', trim((string) $value));
        }
    }

    /**
     * Ensure Spanish ships all SDK strings from English and none are empty.
     *
     * @coversNothing
     */
    public function test_spanish_language_covers_all_sdk_strings(): void {
        $this->resetAfterTest(true);
        $this->skip_if_spanish_lang_missing();

        $enstrings = $this->load_component_lang_file('en');
        $esstrings = $this->load_component_lang_file('es');

        $ensdkkeys = $this->extract_sdk_keys($enstrings);
        $essdkkeys = $this->extract_sdk_keys($esstrings);

        $this->assertNotEmpty($ensdkkeys);
        $missingines = array_values(array_diff($ensdkkeys, $essdkkeys));
        $this->assertSame([], $missingines, 'Missing sdk_* keys in es lang file: ' . implode(', ', $missingines));

        foreach ($ensdkkeys as $key) {
            $this->assertArrayHasKey($key, $esstrings);
            $this->assertNotSame('', trim((string) $esstrings[$key]), "Empty es translation for {$key}");
        }
    }

    /**
     * Ensure Spanish ships all mobile strings from English and none are empty.
     *
     * @coversNothing
     */
    public function test_spanish_language_covers_all_mobile_strings(): void {
        $this->resetAfterTest(true);
        $this->skip_if_spanish_lang_missing();

        $enstrings = $this->load_component_lang_file('en');
        $esstrings = $this->load_component_lang_file('es');

        $enkeys = $this->extract_prefix_keys($enstrings, 'mobile_');
        $eskeys = $this->extract_prefix_keys($esstrings, 'mobile_');

        $this->assertNotEmpty($enkeys);
        $missingines = array_values(array_diff($enkeys, $eskeys));
        $this->assertSame([], $missingines, 'Missing mobile_* keys in es lang file: ' . implode(', ', $missingines));

        foreach ($enkeys as $key) {
            $this->assertArrayHasKey($key, $esstrings);
            $this->assertNotSame('', trim((string) $esstrings[$key]), "Empty es translation for {$key}");
        }
    }

    /**
     * Ensure Spanish ships all proctor strings from English and none are empty.
     *
     * @coversNothing
     */
    public function test_spanish_language_covers_all_proctor_strings(): void {
        $this->resetAfterTest(true);
        $this->skip_if_spanish_lang_missing();

        $enstrings = $this->load_component_lang_file('en');
        $esstrings = $this->load_component_lang_file('es');

        $enkeys = $this->extract_prefix_keys($enstrings, 'proctor_');
        $eskeys = $this->extract_prefix_keys($esstrings, 'proctor_');

        $this->assertNotEmpty($enkeys);
        $missingines = array_values(array_diff($enkeys, $eskeys));
        $this->assertSame([], $missingines, 'Missing proctor_* keys in es lang file: ' . implode(', ', $missingines));

        foreach ($enkeys as $key) {
            $this->assertArrayHasKey($key, $esstrings);
            $this->assertNotSame('', trim((string) $esstrings[$key]), "Empty es translation for {$key}");
        }
    }

    /**
     * Ensure Spanish ships all plugin strings from English and none are empty.
     *
     * @coversNothing
     */
    public function test_spanish_language_covers_all_plugin_strings(): void {
        $this->resetAfterTest(true);
        $this->skip_if_spanish_lang_missing();

        $enstrings = $this->load_component_lang_file('en');
        $esstrings = $this->load_component_lang_file('es');

        $enkeys = $this->extract_all_keys($enstrings);
        $eskeys = $this->extract_all_keys($esstrings);

        $this->assertNotEmpty($enkeys);
        $missingines = array_values(array_diff($enkeys, $eskeys));
        $this->assertSame([], $missingines, 'Missing keys in es lang file: ' . implode(', ', $missingines));

        foreach ($enkeys as $key) {
            $this->assertArrayHasKey($key, $esstrings);
            $this->assertNotSame('', trim((string) $esstrings[$key]), "Empty es translation for {$key}");

            $enplaceholders = $this->extract_placeholders((string) $enstrings[$key]);
            $esplaceholders = $this->extract_placeholders((string) $esstrings[$key]);
            $this->assertSame(
                $enplaceholders,
                $esplaceholders,
                "Placeholder mismatch for {$key}. Expected: "
                    . implode(', ', $enplaceholders)
                    . ' | Actual: '
                    . implode(', ', $esplaceholders)
            );
        }
    }

    /**
     * Skip Spanish coverage when validating the public English-only export.
     *
     * @return void
     */
    private function skip_if_spanish_lang_missing(): void {
        if (!is_readable(__DIR__ . '/../lang/es/quizaccess_ethiclens.php')) {
            $this->markTestSkipped('lang/es is private-only and excluded from the public artifact.');
        }
    }

    /**
     * Load component language strings from lang/<lang>/quizaccess_ethiclens.php.
     *
     * @param string $lang
     * @return array<string, string>
     */
    private function load_component_lang_file(string $lang): array {
        global $CFG;

        $filepath = $CFG->dirroot . '/mod/quiz/accessrule/ethiclens/lang/'
            . $lang . '/quizaccess_ethiclens.php';

        $string = [];
        include($filepath);

        return $string;
    }

    /**
     * Return sdk_* keys sorted alphabetically.
     *
     * @param array<string, string> $strings
     * @return array<int, string>
     */
    private function extract_sdk_keys(array $strings): array {
        $keys = [];
        foreach ($strings as $key => $value) {
            if (strpos($key, 'sdk_') === 0) {
                $keys[] = $key;
            }
        }
        sort($keys);
        return $keys;
    }

    /**
     * Return keys with given prefix sorted alphabetically.
     *
     * @param array<string, string> $strings
     * @param string $prefix
     * @return array<int, string>
     */
    private function extract_prefix_keys(array $strings, string $prefix): array {
        $keys = [];
        foreach ($strings as $key => $value) {
            if (strpos($key, $prefix) === 0) {
                $keys[] = $key;
            }
        }
        sort($keys);
        return $keys;
    }

    /**
     * Return all language keys sorted alphabetically.
     *
     * @param array<string, string> $strings
     * @return array<int, string>
     */
    private function extract_all_keys(array $strings): array {
        $keys = array_keys($strings);
        sort($keys);
        return $keys;
    }

    /**
     * Extract placeholders used in translation strings.
     *
     * Supported formats:
     * - Moodle placeholders: {$a}, {$a->field}
     * - SDK template placeholders: {{name}}
     *
     * @param string $value
     * @return array<int, string>
     */
    private function extract_placeholders(string $value): array {
        $matches = [];

        preg_match_all('/\{\$a(?:->[a-zA-Z0-9_]+)?\}/', $value, $moodlematches);
        if (!empty($moodlematches[0])) {
            $matches = array_merge($matches, $moodlematches[0]);
        }

        preg_match_all('/\{\{[a-zA-Z0-9_]+\}\}/', $value, $sdkmatches);
        if (!empty($sdkmatches[0])) {
            $matches = array_merge($matches, $sdkmatches[0]);
        }

        $matches = array_values(array_unique($matches));
        sort($matches);

        return $matches;
    }
}
