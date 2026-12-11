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
 * Post-installation script for EthicLens.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

/**
 * Post-installation hook.
 *
 * Called after the plugin is installed and database tables are created.
 * Attempts automatic registration with the EthicLens platform.
 *
 * @return bool True on success
 */
function xmldb_quizaccess_ethiclens_install() {
    global $CFG;

    // Skip API calls during PHPUnit tests.
    if (defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
        return true;
    }

    $iscli = defined('CLI_SCRIPT') && CLI_SCRIPT;
    if ($iscli) {
        $redstart = "\033[31m";
        $redend = "\033[0m";
    } else {
        $redstart = '<span style="color:red;">';
        $redend = '</span>';
    }

    mtrace('EthicLens: Plugin installed successfully.<br>');
    flush();

    // Attempt automatic registration.
    require_once($CFG->dirroot . '/mod/quiz/accessrule/ethiclens/classes/api_client.php');

    $apiurl = \quizaccess_ethiclens\api_client::get_api_url();
    mtrace("EthicLens: Attempting registration with API at {$apiurl}...<br>");
    flush();

    try {
        $result = \quizaccess_ethiclens\api_client::register_instance();

        if ($result['success']) {
            $demominutes = (int) floor(\quizaccess_ethiclens\api_client::get_max_demo_session_duration() / 60);
            mtrace("EthicLens: Registration successful! Demo mode enabled ({$demominutes}-minute sessions).<br>");
            flush();
            mtrace('EthicLens: To unlock full access, link your organization from:<br>');
            flush();
            mtrace('EthicLens: Site Administration > Plugins > Activity modules > Quiz > EthicLens<br>');
            flush();
        } else {
            $error = $result['error'] ?? 'Unknown error';
            if (strpos($error, 'HTTP error 0') !== false) {
                $error = 'Network error: Unable to connect to EthicLens API.'
                    . ' Check your internet connection and Moodle URL blocking settings.';
            } else if (strpos($error, 'Connection error') !== false) {
                $error = 'Connection failed: ' . $error . '. Check EthicLens server status and your network configuration.';
            }
            mtrace($redstart . 'EthicLens: Auto-registration failed: ' . $error . '<br>' . $redend);
            flush();
            mtrace('EthicLens: You can register manually from the plugin settings page.<br>');
            flush();
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
        if (strpos($error, 'HTTP error 0') !== false) {
            $error = 'Network error: Unable to connect to EthicLens API.'
                . ' Check your internet connection and Moodle URL blocking settings.';
        } else if (strpos($error, 'Connection error') !== false) {
            $error = 'Connection failed: ' . $error . '. Check EthicLens server status and your network configuration.';
        }
        mtrace($redstart . 'EthicLens: Auto-registration error: ' . $error . '<br>' . $redend);
        flush();
        mtrace('EthicLens: You can register manually from the plugin settings page.<br>');
        flush();
    }

    return true;
}
