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
 * Privacy API implementation for the EthicLens plugin.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

namespace quizaccess_ethiclens\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;

/**
 * Privacy provider for quizaccess_ethiclens.
 *
 * The plugin does not store personal data in its own database tables. It
 * registers the Moodle site with EthicLens (site identifier, URL, name and
 * versions) and transfers identifiers, names, media, chat and proctoring data
 * to the external EthicLens service, so those flows are declared as an
 * external location. EthicLens applies a zero-PII storage policy for names:
 * they are processed just-in-time and are not persisted in its database.
 *
 * Because no local personal data is stored, the request provider methods are
 * empty. They still have to be implemented so the core privacy registry treats
 * the component as compliant while it declares an external location.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Describe the personal data sent to the external EthicLens service.
     *
     * @param collection $collection The metadata collection.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_external_location_link(
            'ethiclens',
            [
                'audio' => 'privacy:metadata:ethiclens:audio',
                'chat' => 'privacy:metadata:ethiclens:chat',
                'diagnostics' => 'privacy:metadata:ethiclens:diagnostics',
                'moodle_version' => 'privacy:metadata:ethiclens:moodle_version',
                'plugin_version' => 'privacy:metadata:ethiclens:plugin_version',
                'proctoringevents' => 'privacy:metadata:ethiclens:proctoringevents',
                'profilephoto' => 'privacy:metadata:ethiclens:profilephoto',
                'run_key' => 'privacy:metadata:ethiclens:run_key',
                'screen' => 'privacy:metadata:ethiclens:screen',
                'site_identifier' => 'privacy:metadata:ethiclens:site_identifier',
                'site_name' => 'privacy:metadata:ethiclens:site_name',
                'studentidnumber' => 'privacy:metadata:ethiclens:studentidnumber',
                'studentname' => 'privacy:metadata:ethiclens:studentname',
                'studentusername' => 'privacy:metadata:ethiclens:studentusername',
                'teacherid' => 'privacy:metadata:ethiclens:teacherid',
                'teachername' => 'privacy:metadata:ethiclens:teachername',
                'timezone' => 'privacy:metadata:ethiclens:timezone',
                'userid' => 'privacy:metadata:ethiclens:userid',
                'video' => 'privacy:metadata:ethiclens:video',
                'wwwroot' => 'privacy:metadata:ethiclens:wwwroot',
            ],
            'privacy:metadata:ethiclens'
        );

        return $collection;
    }

    /**
     * Get the list of contexts that contain user information for a user.
     *
     * The plugin stores no local user data; everything external is declared
     * through the metadata provider.
     *
     * @param int $userid The user to search.
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        return new contextlist();
    }

    /**
     * Get the list of users who have data within a context.
     *
     * @param userlist $userlist The userlist to populate.
     */
    public static function get_users_in_context(userlist $userlist) {
    }

    /**
     * Export all user data for the specified user in the specified contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     */
    public static function export_user_data(approved_contextlist $contextlist) {
    }

    /**
     * Delete all data for all users in the specified context.
     *
     * @param \context $context The context to delete data for.
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
    }

    /**
     * Delete all user data for the specified user in the specified contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
    }

    /**
     * Delete multiple users within a single context.
     *
     * @param approved_userlist $userlist The approved users.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
    }
}
