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
 * Regression test for the resumable upload database migration.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use xmldb_table;

/**
 * Exercise the actual upgrade path from before resumable uploads were introduced.
 *
 * @covers ::xmldb_local_mcp_upgrade
 */
final class upgrade_test extends advanced_testcase {
    /**
     * The upload migration must create the same fields as a clean installation.
     *
     * @return void
     */
    public function test_resumable_upload_upgrade(): void {
        global $DB, $CFG;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        require_once($CFG->libdir . "/upgradelib.php");
        require_once(__DIR__ . "/../db/upgrade.php");

        $dbman = $DB->get_manager();
        $table = new xmldb_table("local_mcp_upload");
        $installedversion = get_config("local_mcp", "version");
        $upgraderunning = get_config(null, "upgraderunning");
        $columns = $DB->get_columns("local_mcp_upload");
        $this->assertCount(15, $columns);
        $this->assertSame(0, $DB->count_records("local_mcp_upload"));

        try {
            $dbman->drop_table($table);
            set_config("version", 2026113000, "local_mcp");
            $this->assertTrue(xmldb_local_mcp_upgrade(2026113000));
            $this->assertTrue($dbman->table_exists($table));
            $this->assertSame(2026120902, (int)get_config("local_mcp", "version"));

            $migrated = $DB->get_columns("local_mcp_upload");
            $this->assertSame(array_keys($columns), array_keys($migrated));
            foreach ($columns as $name => $column) {
                $this->assertSame($column->meta_type, $migrated[$name]->meta_type, $name);
                $this->assertSame($column->not_null, $migrated[$name]->not_null, $name);
            }
        } finally {
            if (!$dbman->table_exists($table)) {
                $dbman->install_one_table_from_xmldb_file(__DIR__ . "/../db/install.xml", "local_mcp_upload");
            }
            set_config("version", $installedversion, "local_mcp");
            if ($upgraderunning === false) {
                unset_config("upgraderunning");
            } else {
                set_config("upgraderunning", $upgraderunning);
            }
        }
    }
}
