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
 * registry_test.php
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\read\tool_interface;
use local_mcp\security\authenticated_identity;
use local_mcp\write\registry;

/**
 * Class registry_test.
 *
 * @covers \local_mcp\read\registry
 * @covers \local_mcp\write\registry
 * @covers \local_mcp\security\authenticated_identity
 */
final class registry_test extends advanced_testcase {
    /**
     * Method test_read_and_write_registries_are_structurally_separate.
     *
     * @return void Return value.
     */
    public function test_read_and_write_registries_are_structurally_separate(): void {
        $read = read\registry::get_tools();
        $write = registry::get_tools();

        $this->assertNotEmpty($read);
        $this->assertNotEmpty($write);
        // Additional activity subplugins extend the registries dynamically.
        $this->assertGreaterThanOrEqual(20, count($read));
        $this->assertGreaterThanOrEqual(14, count($write));
        $this->assertArrayHasKey('list_categories', $read);
        $this->assertArrayHasKey('create_category', $write);
        $this->assertArrayHasKey('update_category', $write);
        $this->assertArrayHasKey('get_calendar_events', $read);
        $this->assertArrayHasKey('grade_submission', $write);
        $this->assertArrayHasKey('purge_css_cache', $write);
        $this->assertArrayHasKey('copy_activity_images', $write);
        $this->assertSame('mod/mcp:manage', $write['copy_activity_images']->get_required_capability());
        $this->assertArrayHasKey('purge_all_caches', $write);
        $this->assertArrayHasKey('move_activity', $write);
        $this->assertArrayHasKey('hide_activity', $write);
        $this->assertArrayHasKey('show_activity', $write);
        $this->assertEmpty(array_intersect(array_keys($read), array_keys($write)));

        foreach ($read as $tool) {
            $this->assertInstanceOf(tool_interface::class, $tool);
            $this->assertNotInstanceOf(write\tool_interface::class, $tool);
        }
        foreach ($write as $tool) {
            $this->assertInstanceOf(write\tool_interface::class, $tool);
            $this->assertNotInstanceOf(tool_interface::class, $tool);
        }
    }

    /**
     * Resumable upload tools retain their public names and register in the correct registry.
     *
     * @covers \local_mcp\extension\tool_provider_loader
     * @return void
     */
    public function test_resumable_upload_tools_are_registered(): void {
        $expected = [
            [
                read\registry::get_tools(),
                read\tool_interface::class,
                [
                    "mcp_upload_status" => read\tool\mcp_upload_status::class,
                    "mcp_upload_list" => read\tool\mcp_upload_list::class,
                ],
            ],
            [
                registry::get_tools(),
                write\tool_interface::class,
                [
                    "mcp_upload_init" => write\tool\mcp_upload_init::class,
                    "mcp_upload_chunk" => write\tool\mcp_upload_chunk::class,
                    "mcp_upload_finalize" => write\tool\mcp_upload_finalize::class,
                    "mcp_upload_abort" => write\tool\mcp_upload_abort::class,
                ],
            ],
        ];

        foreach ($expected as [$registry, $interface, $classes]) {
            $conflicts = [];
            $tools = \local_mcp\extension\tool_provider_loader::collect_builtins(
                array_values($classes), $interface, $conflicts);
            $this->assertSame([], $conflicts);
            $this->assertSame(array_keys($classes), array_keys($tools));
            foreach ($classes as $name => $class) {
                $this->assertArrayHasKey($name, $registry);
                $this->assertInstanceOf($class, $registry[$name]);
                $this->assertSame($name, $registry[$name]->get_name());
            }
        }
    }

    /**
     * The new mod_mcp write tool is auto-discovered when the updated activity is installed.
     */
    public function test_mod_mcp_question_selection_tool_is_discovered_if_installed(): void {
        if (!class_exists('\\mod_mcp\\mcp\\write\\configure_questions')) {
            $this->markTestSkipped('Updated mod_mcp is not installed on this Moodle instance.');
        }
        $write = registry::get_tools();
        $this->assertArrayHasKey('mcp_configure_questions', $write);
        $this->assertSame('mod/mcp:manage',
            $write['mcp_configure_questions']->get_required_capability());
    }

    /**
     * Method test_expected_scopes_are_independent.
     *
     * @return void Return value.
     */
    public function test_expected_scopes_are_independent(): void {
        $read = new authenticated_identity(2, 'test', ['mcp:read']);
        $write = new authenticated_identity(2, 'test', ['mcp:write']);
        $this->assertTrue($read->has_scope('mcp:read'));
        $this->assertFalse($read->has_scope('mcp:write'));
        $this->assertTrue($write->has_scope('mcp:write'));
        $this->assertFalse($write->has_scope('mcp:read'));
    }
}
