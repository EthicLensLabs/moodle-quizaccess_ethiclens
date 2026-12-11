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
 * Admin settings for EthicLens.
 *
 * Layout (top to bottom):
 * 1. Management page link (informational row, form controls column)
 * 2. Customer portal link (informational row, form controls column)
 * 3. Privacy and security panel (informational row, form controls column)
 * 4. Default student name format (site-wide default for new quizzes)
 * 5. Default fullscreen requirement (site-wide default for new quizzes)
 * 6. API URL (shown only when forced override differs from default)
 * 7. Frontend URL (shown only when forced override differs from default)
 * 8. Portal URL (shown only when forced override differs from default)
 * 9. Save Changes (rendered by Moodle automatically)
 *
 * The default student name format and fullscreen requirement are real
 * settings, so they are surfaced on the post-install "New settings" screen
 * (admin/upgradesettings.php); the heading only renders on this page. There is
 * no TTL setting: the backend owns the single TTL formula (ADR-0018).
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig && isset($settings)) {
    // Section 1: Management page link (aligned with form controls column).
    $manageurl = new moodle_url('/mod/quiz/accessrule/ethiclens/manage.php');
    $buttonhtml = html_writer::link(
        $manageurl,
        '<i class="fa fa-cog"></i> ' . get_string('settings_configure_button', 'quizaccess_ethiclens'),
        ['class' => 'btn btn-primary']
    );

    // No label: content sits in the form controls column (col-sm-9), so it
    // stays aligned with the settings below.
    $settings->add(new admin_setting_description(
        'quizaccess_ethiclens/managelink',
        '',
        '<div class="mb-4">' .
        '<p class="mb-3">' . get_string('settings_configure_desc', 'quizaccess_ethiclens') . '</p>' .
        $buttonhtml .
        '</div>'
    ));

    // Section 2: Customer portal link (informational, not a setting).
    $portalurl = new moodle_url(\quizaccess_ethiclens\api_client::get_portal_url());
    $portalbutton = html_writer::link(
        $portalurl,
        get_string('portal_button', 'quizaccess_ethiclens'),
        ['class' => 'btn btn-secondary', 'target' => '_blank', 'rel' => 'noopener noreferrer']
    );

    $settings->add(new admin_setting_description(
        'quizaccess_ethiclens/portallink',
        '',
        '<div class="mb-4">' .
        '<h4 class="mb-2">' . get_string('portal_heading', 'quizaccess_ethiclens') . '</h4>' .
        '<p class="mb-3">' . get_string('portal_desc', 'quizaccess_ethiclens') . '</p>' .
        $portalbutton .
        '</div>'
    ));

    // Section 3: Privacy and security panel (informational, not a setting).
    // No label, same controls-column alignment as the management row above;
    // the title is rendered as a lead-in inside the content.
    $settings->add(new admin_setting_description(
        'quizaccess_ethiclens/privacyheading',
        '',
        '<div class="mb-4">' .
        '<h4 class="mb-2">' . get_string('settings_privacy_heading', 'quizaccess_ethiclens') . '</h4>' .
        get_string('settings_privacy_info', 'quizaccess_ethiclens') .
        '</div>'
    ));

    // Section 4: Site-wide default student name format, inherited by new quizzes.
    $settings->add(new admin_setting_configselect(
        'quizaccess_ethiclens/default_pii_format',
        get_string('settings_default_pii_format', 'quizaccess_ethiclens'),
        get_string('settings_default_pii_format_desc', 'quizaccess_ethiclens'),
        \quizaccess_ethiclens\pii_format::DEFAULT,
        \quizaccess_ethiclens\pii_format::options()
    ));

    // Section 5: Site-wide default fullscreen requirement, inherited by new quizzes.
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_ethiclens/default_require_fullscreen',
        get_string('settings_default_require_fullscreen', 'quizaccess_ethiclens'),
        get_string('settings_default_require_fullscreen_desc', 'quizaccess_ethiclens'),
        1
    ));

    $forcedpluginsettings = [];
    if (!empty($CFG->forced_plugin_settings) && is_array($CFG->forced_plugin_settings)) {
        $pluginforcedsettings = $CFG->forced_plugin_settings['quizaccess_ethiclens'] ?? null;
        if (is_array($pluginforcedsettings)) {
            $forcedpluginsettings = $pluginforcedsettings;
        }
    }

    $shouldshowurlsetting = static function (string $key, string $defaulturl) use ($forcedpluginsettings): bool {
        if (!array_key_exists($key, $forcedpluginsettings)) {
            return false;
        }

        $forcedurl = (string) $forcedpluginsettings[$key];
        return rtrim($forcedurl, '/') !== rtrim($defaulturl, '/');
    };

    // Section 6: API URL (shown only for forced non-default overrides).
    if ($shouldshowurlsetting('api_url', \quizaccess_ethiclens\api_client::DEFAULT_API_URL)) {
        $apiurlsetting = new admin_setting_configtext(
            'quizaccess_ethiclens/api_url',
            get_string('settings_api_url', 'quizaccess_ethiclens'),
            get_string('settings_api_url_desc', 'quizaccess_ethiclens'),
            \quizaccess_ethiclens\api_client::DEFAULT_API_URL,
            PARAM_URL
        );
        $settings->add($apiurlsetting);
    }

    // Section 7: Frontend URL (shown only for forced non-default overrides).
    if ($shouldshowurlsetting('frontend_url', \quizaccess_ethiclens\api_client::DEFAULT_FRONTEND_URL)) {
        $frontendurlsetting = new admin_setting_configtext(
            'quizaccess_ethiclens/frontend_url',
            get_string('settings_frontend_url', 'quizaccess_ethiclens'),
            get_string('settings_frontend_url_desc', 'quizaccess_ethiclens'),
            \quizaccess_ethiclens\api_client::DEFAULT_FRONTEND_URL,
            PARAM_URL
        );
        $settings->add($frontendurlsetting);
    }

    // Section 8: Portal URL (shown only for forced non-default overrides).
    if ($shouldshowurlsetting('portal_url', \quizaccess_ethiclens\api_client::DEFAULT_PORTAL_URL)) {
        $portalurlsetting = new admin_setting_configtext(
            'quizaccess_ethiclens/portal_url',
            get_string('settings_portal_url', 'quizaccess_ethiclens'),
            get_string('settings_portal_url_desc', 'quizaccess_ethiclens'),
            \quizaccess_ethiclens\api_client::DEFAULT_PORTAL_URL,
            PARAM_URL
        );
        $settings->add($portalurlsetting);
    }
}
