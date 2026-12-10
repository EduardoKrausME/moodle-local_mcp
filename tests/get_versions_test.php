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
 * Version discovery tests.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\read\tool\get_versions;
use local_mcp\security\authenticated_identity;
use local_mcp\exception\api_exception;

/**
 * Version discovery tests.
 *
 * @covers \local_mcp\read\tool\get_versions
 * @covers \local_mcp\read\registry
 */
final class get_versions_test extends advanced_testcase {
    /**
     * Confirm registration and returned installed version metadata.
     *
     * @return void
     */
    public function test_admin_can_read_versions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $tool = new get_versions();
        $identity = new authenticated_identity((int)get_admin()->id, "test", ["mcp:read"]);
        $result = $tool->execute([], $identity);
        $this->assertArrayHasKey("get_versions", read\registry::get_tools());
        $this->assertArrayNotHasKey("get_versions", write\registry::get_tools());
        $this->assertSame((string)get_config("core", "version"), $result["moodle"]["installed_version"]);
        $this->assertSame((string)get_config("local_mcp", "version"), $result["local_mcp"]["installed_version"]);
        $this->assertNotEmpty($result["moodle"]["release"]);
        $this->assertNotEmpty($result["local_mcp"]["release"]);
        $this->assertFalse($result["local_mcp"]["upgrade_pending"]);
    }

    /**
     * Do not disclose version metadata to ordinary users.
     *
     * @return void
     */
    public function test_student_cannot_read_versions(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $identity = new authenticated_identity((int)$user->id, "test", ["mcp:read"]);
        $this->expectException(api_exception::class);
        (new get_versions())->execute([], $identity);
    }
}
