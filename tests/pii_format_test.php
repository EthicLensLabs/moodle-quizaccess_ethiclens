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
 * Unit tests for the shared PII format catalogue and site default resolver.
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversDefaultClass \quizaccess_ethiclens\pii_format
 */
final class pii_format_test extends \advanced_testcase {
    /**
     * Every declared type is exposed as a non-empty labelled option.
     *
     * @covers ::options
     */
    public function test_options_returns_all_types(): void {
        $options = pii_format::options();

        $this->assertCount(count(pii_format::TYPES), $options);
        foreach (pii_format::TYPES as $type) {
            $this->assertArrayHasKey($type, $options);
            $this->assertNotSame('', trim($options[$type]));
        }
    }

    /**
     * An unset site default resolves to the safe fallback.
     *
     * @covers ::site_default
     */
    public function test_site_default_falls_back_when_unset(): void {
        $this->resetAfterTest(true);
        unset_config('default_pii_format', 'quizaccess_ethiclens');

        $this->assertSame(pii_format::DEFAULT, pii_format::site_default());
    }

    /**
     * A configured valid value is returned as-is.
     *
     * @covers ::site_default
     */
    public function test_site_default_returns_configured_value(): void {
        $this->resetAfterTest(true);
        set_config('default_pii_format', 'anonymous', 'quizaccess_ethiclens');

        $this->assertSame('anonymous', pii_format::site_default());
    }

    /**
     * An unknown stored value is ignored in favour of the safe fallback.
     *
     * @covers ::site_default
     */
    public function test_site_default_falls_back_on_invalid_value(): void {
        $this->resetAfterTest(true);
        set_config('default_pii_format', 'not_a_type', 'quizaccess_ethiclens');

        $this->assertSame(pii_format::DEFAULT, pii_format::site_default());
    }
}
