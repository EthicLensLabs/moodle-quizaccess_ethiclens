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
 * Plugin upgrade script for EthicLens.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

/**
 * Add or normalize the require_fullscreen column for the current upgrade.
 *
 * A fresh column must start at 0 so existing quizzes keep the previous
 * behaviour. New quizzes opt in through the settings form/save path.
 *
 * @param database_manager $dbman Database manager.
 * @param string $tablename Table to operate on (test hook for a temp table).
 */
function quizaccess_ethiclens_upgrade_require_fullscreen(
    database_manager $dbman,
    string $tablename = 'quizaccess_ethiclens'
): void {
    $table = new xmldb_table($tablename);
    $field = new xmldb_field(
        'require_fullscreen',
        XMLDB_TYPE_INTEGER,
        '1',
        null,
        XMLDB_NOTNULL,
        null,
        '0',
        'practice_mode'
    );

    if (!$dbman->field_exists($table, $field)) {
        $dbman->add_field($table, $field);
    } else {
        // Correct a previous package that created the column with DEFAULT 1.
        // This changes the default only; it never rewrites existing rows.
        $dbman->change_field_default($table, $field);
    }
}

/**
 * Plugin upgrade hook.
 *
 * @param int $oldversion The old version of the plugin
 * @return bool
 */
function xmldb_quizaccess_ethiclens_upgrade($oldversion) {
    global $CFG, $DB;

    // Skip API calls during PHPUnit tests.
    $isphpunit = defined('PHPUNIT_TEST') && PHPUNIT_TEST;

    $dbman = $DB->get_manager();

    // For upgrades to v0.4.0+, attempt registration if not already registered.
    if ($oldversion < 2026012500) {
        if (!$isphpunit) {
            require_once($CFG->dirroot . '/mod/quiz/accessrule/ethiclens/classes/api_client.php');

            if (!\quizaccess_ethiclens\api_client::is_registered()) {
                $apiurl = \quizaccess_ethiclens\api_client::get_api_url();
                mtrace("EthicLens: Attempting registration with API at {$apiurl}...");

                try {
                    $result = \quizaccess_ethiclens\api_client::register_instance();

                    if ($result['success']) {
                        mtrace('EthicLens: Registration successful! Demo mode enabled.');
                    } else {
                        mtrace('EthicLens: Auto-registration failed: ' . ($result['error'] ?? 'Unknown error'));
                        mtrace('EthicLens: You can register manually from the plugin settings page.');
                    }
                } catch (Exception $e) {
                    mtrace('EthicLens: Auto-registration error: ' . $e->getMessage());
                }
            } else {
                mtrace('EthicLens: Already registered, skipping auto-registration.');
            }
        }

        upgrade_plugin_savepoint(true, 2026012500, 'quizaccess', 'ethiclens');
    }

    // Version 0.5.0: Add fullscreen column (removed in v0.5.1).
    if ($oldversion < 2026021500) {
        $table = new xmldb_table('quizaccess_ethiclens');
        $field = new xmldb_field('fullscreen', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'enabled');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026021500, 'quizaccess', 'ethiclens');
    }

    // Version 0.5.1: Remove fullscreen column (feature removed).
    if ($oldversion < 2026021601) {
        $table = new xmldb_table('quizaccess_ethiclens');
        $field = new xmldb_field('fullscreen');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026021601, 'quizaccess', 'ethiclens');
    }

    // Version 0.5.5: Add require_fullscreen column.
    if ($oldversion < 2026021605) {
        $table = new xmldb_table('quizaccess_ethiclens');
        $field = new xmldb_field('require_fullscreen', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'enabled');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026021605, 'quizaccess', 'ethiclens');
    }

    // Version 0.6.1: Add pii_format column.
    if ($oldversion < 2026022400) {
        $table = new xmldb_table('quizaccess_ethiclens');
        $field = new xmldb_field('pii_format', XMLDB_TYPE_CHAR, '50', null, XMLDB_NOTNULL, null, 'fullname', 'require_fullscreen');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026022400, 'quizaccess', 'ethiclens');
    }

    // Version 0.7.0: executions table (ADR-0016 run_key authority).
    if ($oldversion < 2026091400) {
        $table = new xmldb_table('quizaccess_ethiclens_exec');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('run_key', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'active');
        $table->add_field('active_quizid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('quizid', XMLDB_KEY_FOREIGN, ['quizid'], 'quiz', ['id']);
        $table->add_key('run_key', XMLDB_KEY_UNIQUE, ['quizid', 'run_key']);
        $table->add_key('active_quizid', XMLDB_KEY_UNIQUE, ['active_quizid']);

        $table->add_index('quizid_status', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'status']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026091400, 'quizaccess', 'ethiclens');
    }

    // Version 0.7.2: Add practice_mode column (per-quiz non-billable sessions).
    if ($oldversion < 2026091600) {
        $table = new xmldb_table('quizaccess_ethiclens');
        $field = new xmldb_field(
            'practice_mode',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'pii_format'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026091600, 'quizaccess', 'ethiclens');
    }

    // Version 0.7.4: shorten the execution table name to satisfy the
    // 28-character table-name limit enforced by Moodle 4.2.
    if ($oldversion < 2026091800) {
        $target = new xmldb_table('quizaccess_ethiclens_exec');

        if (!$dbman->table_exists($target)) {
            foreach (['quizaccess_ethiclens_execution', 'quizaccess_proctoractive_execution'] as $legacyname) {
                $legacy = new xmldb_table($legacyname);
                if ($dbman->table_exists($legacy)) {
                    $dbman->rename_table($legacy, 'quizaccess_ethiclens_exec');
                    break;
                }
            }
        }

        upgrade_plugin_savepoint(true, 2026091800, 'quizaccess', 'ethiclens');
    }

    // Version 0.7.5: Remove the unused require_fullscreen column.
    if ($oldversion < 2026092000) {
        $table = new xmldb_table('quizaccess_ethiclens');
        $field = new xmldb_field('require_fullscreen');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026092000, 'quizaccess', 'ethiclens');
    }

    // Version 0.9.0: unified session TTL (ADR-0018). The plugin no longer owns
    // any TTL setting (caps/margins live in the backend), so drop the orphaned
    // config row from existing instances.
    if ($oldversion < 2026092100) {
        unset_config('default_session_duration', 'quizaccess_ethiclens');

        upgrade_plugin_savepoint(true, 2026092100, 'quizaccess', 'ethiclens');
    }

    // Version 0.9.5: reconciliation fields for the session list (ADR-0023 §7).
    // The backend owns the run lifecycle; these columns let the plugin mirror
    // backend status without N+1 calls. They are populated during lazy sync,
    // never in the student start hot path.
    //
    // Follow-up (ADR-0023 §7): `session_id`/`closed_at` currently have no
    // reader/writer in the plugin. The consumer is the lazy reconciliation
    // against the backend batch run-status endpoint, still pending. See the
    // plugin CLAUDE.md "Known gaps / follow-ups". The schema is kept per the
    // accepted ADR (do not postpone the migration).
    if ($oldversion < 2026092500) {
        $table = new xmldb_table('quizaccess_ethiclens_exec');

        $sessionid = new xmldb_field(
            'session_id',
            XMLDB_TYPE_CHAR,
            '36',
            null,
            null,
            null,
            null,
            'timemodified'
        );
        if (!$dbman->field_exists($table, $sessionid)) {
            $dbman->add_field($table, $sessionid);
        }

        $closedat = new xmldb_field(
            'closed_at',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            null,
            null,
            null,
            'session_id'
        );
        if (!$dbman->field_exists($table, $closedat)) {
            $dbman->add_field($table, $closedat);
        }

        upgrade_plugin_savepoint(true, 2026092500, 'quizaccess', 'ethiclens');
    }

    // Version 0.10.0: per-quiz fullscreen gate (ADR-0030). The column is
    // disabled for existing quizzes; only a newly created quiz starts with
    // the gate enabled (see add_settings_form_fields/save_settings). The old
    // require_fullscreen column was inert and removed in 0.7.5.
    if ($oldversion < 2026102800) {
        quizaccess_ethiclens_upgrade_require_fullscreen($dbman);

        upgrade_plugin_savepoint(true, 2026102800, 'quizaccess', 'ethiclens');
    }

    // Version 0.10.1: correct the column default for installations that
    // already ran 2026102800. This changes the default only; rows already
    // stored as 1 stay 1 for the operator to review.
    if ($oldversion < 2026110300) {
        quizaccess_ethiclens_upgrade_require_fullscreen($dbman);
        upgrade_plugin_savepoint(true, 2026110300, 'quizaccess', 'ethiclens');
    }

    // Version 0.12.0: drop the unused organization_slug config. It was
    // write-only (never read by the plugin) and the platform no longer
    // includes it in the status response.
    if ($oldversion < 2026111303) {
        unset_config('organization_slug', 'quizaccess_ethiclens');

        upgrade_plugin_savepoint(true, 2026111303, 'quizaccess', 'ethiclens');
    }

    mtrace('EthicLens: Upgrade complete.');

    return true;
}
