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
 * Test native shared bank provisioning and GIFT context discovery.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use context_course;
use context_module;
use local_mcp\exception\api_exception;
use local_mcp\question\bank_service;
use local_mcp\protocol\mcp_server;
use ReflectionMethod;
use local_mcp\security\authenticated_identity;
use local_mcp\write\registry;
use local_mcp\write\tool\create_question_bank;
use local_mcp\write\tool\import_gift_question_bank;

/**
 * @covers \local_mcp\write\tool\create_question_bank
 * @covers \local_mcp\question\versioned_question_bank
 */
final class create_question_bank_test extends advanced_testcase {
    /**
     * Older Moodle versions expose their course context but not the provisioning tool.
     */
    public function test_discovery_matches_moodle_version(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity((int)get_admin()->id, "test", ["mcp:read", "mcp:write"]);
        $banks = bank_service::banks((int)$course->id, $identity)["banks"];
        $ctx = context_course::instance($course->id);
        $bycontext = array_column($banks, null, "contextid");
        $this->assertArrayHasKey($ctx->id, $bycontext);
        $this->assertArrayNotHasKey("gift_import_supported", $bycontext[$ctx->id]);
        $this->assertTrue(import_gift_question_bank::is_supported());
        $this->assertArrayHasKey("import_gift_question_bank", registry::get_tools());
        $this->assertSame(create_question_bank::is_supported(),
            isset(registry::get_tools()["create_question_bank"]));
    }

    /**
     * Preview is read-only, and the native bank accepts a confirmed GIFT target.
     */
    public function test_native_bank_can_receive_gift_import(): void {
        global $DB;
        $this->resetAfterTest();
        if (!create_question_bank::is_supported()) {
            $this->markTestSkipped("Native shared question banks require Moodle 5+.");
        }
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity((int)get_admin()->id, "test", ["mcp:read", "mcp:write"]);
        $args = ["courseid" => (int)$course->id, "name" => "Shared MCP QA"];
        $tool = registry::get_tools()["create_question_bank"];
        $this->assertTrue($tool->requires_confirmation());
        $this->assertSame("qbank", $tool->preview($args, $identity)["modname"]);
        $this->assertFalse($DB->record_exists("qbank", ["course" => $course->id, "name" => $args["name"]]));
        $server = new mcp_server("write");
        $method = new ReflectionMethod(mcp_server::class, "call_tool");
        $method->setAccessible(true);
        $pending = $method->invoke($server, "create_question_bank", $args, [], $identity, "test-access-token");
        $this->assertSame("confirmation_pending", $pending["status"]);
        $this->assertFalse($DB->record_exists("qbank", ["course" => $course->id, "name" => $args["name"]]));
        $result = $method->invoke($server, "create_question_bank",
            $args + ["confirmation_token" => $pending["confirmation_token"]], [], $identity, "test-access-token");
        $ctx = context_module::instance($result["cmid"]);
        $this->assertSame((int)$ctx->id, $result["contextid"]);
        $banks = array_column(bank_service::banks((int)$course->id, $identity)["banks"], null, "contextid");
        $this->assertArrayNotHasKey("gift_import_supported", $banks[$ctx->id]);
        $this->assertArrayNotHasKey("gift_import_supported", $result);
        $parent = bank_service::create_category([
            "contextid" => (int)$ctx->id, "name" => "Import parent",
        ], $identity);
        $import = ["courseid" => (int)$course->id, "cmid" => (int)$result["cmid"], "parentid" => (int)$parent["id"],
            "name" => "Imported QA", "gift" => "::QA1::Example? {=Yes ~No}"];
        $pendingimport = $method->invoke($server, "import_gift_question_bank", $import,
            [], $identity, "test-access-token");
        $this->assertSame("confirmation_pending", $pendingimport["status"]);
        $this->assertSame(1, $pendingimport["preview"]["question_count"]);
        $this->assertFalse($DB->record_exists("question_categories", [
            "contextid" => $ctx->id, "name" => $import["name"],
        ]));
        $imported = $method->invoke($server, "import_gift_question_bank",
            $import + ["confirmation_token" => $pendingimport["confirmation_token"]],
            [], $identity, "test-access-token");
        $this->assertSame(1, $imported["question_count"]);
        $this->assertSame((int)$parent["id"], $imported["parentid"]);
        $this->assertEquals($ctx->id, $DB->get_field("question_categories", "contextid",
            ["id" => $imported["categoryid"]]));
        try {
            $tool->execute($args, $identity);
            $this->fail("Duplicate bank must not be created.");
        } catch (api_exception $e) {
            $this->assertSame("duplicate_question_bank", $e->machinecode);
        }
        $this->assertEquals(1, $DB->count_records("qbank", ["course" => $course->id, "name" => $args["name"]]));
    }

    /**
     * A student must not create a bank even if the MCP connection has write scope.
     */
    public function test_create_bank_requires_activity_permissions(): void {
        $this->resetAfterTest();
        if (!create_question_bank::is_supported()) {
            $this->markTestSkipped("Native shared question banks require Moodle 5+.");
        }
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, "student");
        $this->setUser($user);
        $identity = new authenticated_identity((int)$user->id, "test", ["mcp:write"]);
        $this->expectException(api_exception::class);
        (new create_question_bank())->preview(["courseid" => (int)$course->id, "name" => "Not allowed"], $identity);
    }
}
