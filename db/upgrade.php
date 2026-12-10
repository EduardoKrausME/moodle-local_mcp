<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Database upgrades for audience-bound MCP access tokens.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the MCP plugin schema.
 *
 * @param int $oldversion Previously installed plugin version.
 * @return bool
 */
function xmldb_local_mcp_upgrade(int $oldversion): bool {
    global $DB;

    if ($oldversion < 2026101104) {
        // Manual-token authentication is no longer supported. Remove its legacy
        // credentials from existing installations after upgrading to OAuth-only.
        $dbman = $DB->get_manager();
        $table = new xmldb_table('local_mcp_manual_token');
        if ($dbman->table_exists($table)) {
            $dbman->drop_table($table);
        }

        upgrade_plugin_savepoint(true, 2026101104, 'local', 'mcp');
    }

    if ($oldversion < 2026102600) {
        // Existing installations need the RFC 8707 resource column added to all OAuth tables.
        $dbman = $DB->get_manager();
        foreach (['local_mcp_auth_code', 'local_mcp_access_token', 'local_mcp_refresh_token'] as $tablename) {
            $table = new xmldb_table($tablename);
            $field = new xmldb_field('resource', XMLDB_TYPE_TEXT, null, null, null, null, null, 'scopes');
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Legacy credentials have no trustworthy audience. Never infer one from the client or request.
        $DB->set_field_select('local_mcp_auth_code', 'used', 1, 'resource IS NULL AND used = 0', []);
        $now = time();
        foreach (['local_mcp_access_token', 'local_mcp_refresh_token'] as $tablename) {
            $DB->set_field_select($tablename, 'revokedat', $now, 'resource IS NULL AND revokedat IS NULL', []);
        }

        upgrade_plugin_savepoint(true, 2026102600, 'local', 'mcp');
    }

    if ($oldversion < 2026113000) {
        \local_mcp\diagnostics::migrate_legacy_settings();
        upgrade_plugin_savepoint(true, 2026113000, 'local', 'mcp');
    }

    if ($oldversion < 2026120902) {
        $dbman = $DB->get_manager();
        $table = new xmldb_table('local_mcp_upload');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('publicid', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('binding', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('purpose', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('filename', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null);
        $table->add_field('filesize', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('sha256', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null);
        $table->add_field('chunkbytes', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('state', XMLDB_TYPE_CHAR, '24', null, XMLDB_NOTNULL, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('expiresat', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('result', XMLDB_TYPE_TEXT, null, null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('publicid_uix', XMLDB_INDEX_UNIQUE, ['publicid']);
        $table->add_index('user_ix', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        $table->add_index('expiry_ix', XMLDB_INDEX_NOTUNIQUE, ['expiresat']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026120902, 'local', 'mcp');
    }

    return true;
}
