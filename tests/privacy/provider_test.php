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

namespace quizaccess_ethiclens\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\external_location;
use core_privacy\tests\provider_testcase;

/**
 * Unit tests for the EthicLens privacy provider.
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversDefaultClass \quizaccess_ethiclens\privacy\provider
 */
final class provider_test extends provider_testcase {
    /**
     * The component is registered as privacy-compliant.
     *
     * @coversNothing
     */
    public function test_component_is_privacy_compliant(): void {
        $manager = new \core_privacy\manager();
        $this->assertTrue($manager->component_is_compliant('quizaccess_ethiclens'));
    }

    /**
     * The plugin declares the external EthicLens location and its data fields.
     *
     * @covers ::get_metadata
     */
    public function test_get_metadata_declares_external_location(): void {
        $collection = provider::get_metadata(new collection('quizaccess_ethiclens'));
        $metadata = $collection->get_collection();

        $this->assertCount(1, $metadata);
        $this->assertInstanceOf(external_location::class, $metadata[0]);

        $location = $metadata[0];
        $this->assertSame('ethiclens', $location->get_name());
        $this->assertSame('privacy:metadata:ethiclens', $location->get_summary());

        $fields = $location->get_privacy_fields();
        $expected = [
            'audio',
            'chat',
            'diagnostics',
            'moodle_version',
            'plugin_version',
            'proctoringevents',
            'profilephoto',
            'run_key',
            'screen',
            'site_identifier',
            'site_name',
            'studentidnumber',
            'studentname',
            'studentusername',
            'teacherid',
            'teachername',
            'timezone',
            'userid',
            'video',
            'wwwroot',
        ];

        $this->assertSame($expected, array_keys($fields));
        foreach ($fields as $field => $langkey) {
            $this->assertNotSame('', trim(get_string($langkey, 'quizaccess_ethiclens')), $field);
        }
    }
}
