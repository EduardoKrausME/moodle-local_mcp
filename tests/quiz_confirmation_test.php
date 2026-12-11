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
 * Regression tests for quiz confirmation test.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;

/**
 * Regression tests for quiz MCP operations.
 * @covers \local_mcp\protocol\mcp_server
 * @covers \local_mcp\security\confirmation_service
 * @covers \mcptool_quiz\write\create_activity
 */
final class quiz_confirmation_test extends advanced_testcase {

    /**
     * Confirmed creation cannot be replayed, and dry-run does not create a quiz.
     */
    public function test_quiz_confirmation_is_bound_and_single_use(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $server = new \local_mcp\protocol\mcp_server("write");
        $call = new \ReflectionMethod(\local_mcp\protocol\mcp_server::class, "call_tool");
        $call->setAccessible(true);
        $args = ["courseid" => (int)$course->id, "sectionnum" => 0, "name" => "Confirmed quiz",
            "grade" => 0, "visible" => false];
        $access = "quiz-test-access";
        $before = $DB->count_records("quiz", ["course" => $course->id]);
        $dry = $call->invoke($server, "quiz_create_activity", $args, ["dry_run" => true], $identity, $access);
        $this->assertTrue($dry["dry_run"]);
        $this->assertSame($before, $DB->count_records("quiz", ["course" => $course->id]));
        $pending = $call->invoke($server, "quiz_create_activity", $args, [], $identity, $access);
        $this->assertTrue($pending["confirmation_required"]);
        $this->assertSame($before, $DB->count_records("quiz", ["course" => $course->id]));
        $confirmed = $args + ["confirmation_token" => $pending["confirmation_token"]];
        $result = $call->invoke($server, "quiz_create_activity", $confirmed, [], $identity, $access);
        $this->assertFalse($result["visible"]);
        $this->assertSame($before + 1, $DB->count_records("quiz", ["course" => $course->id]));
        try {
            $call->invoke($server, "quiz_create_activity", $confirmed, [], $identity, $access);
            $this->fail("A consumed confirmation token was accepted.");
        } catch (api_exception $exception) {
            $this->assertSame("confirmation_expired", $exception->machinecode);
            $this->assertSame("used", $exception->details["reason"]);
            $this->assertSame($before + 1, $DB->count_records("quiz", ["course" => $course->id]));
        }
    }

    /**
     * State changes between preview and confirmation invalidate approval.
     */
    public function test_quiz_confirmation_rejects_stale_state(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $server = new \local_mcp\protocol\mcp_server("write");
        $call = new \ReflectionMethod(\local_mcp\protocol\mcp_server::class, "call_tool");
        $call->setAccessible(true);
        $args = ["courseid" => (int)$course->id, "sectionnum" => 0, "name" => "Stale quiz", "visible" => false];
        $access = "quiz-test-access";
        $pending = $call->invoke($server, "quiz_create_activity", $args, [], $identity, $access);
        $this->getDataGenerator()->create_module("quiz", ["course" => $course->id, "section" => 0]);
        try {
            $call->invoke($server, "quiz_create_activity", $args + ["confirmation_token" => $pending["confirmation_token"]],
                [], $identity, $access);
            $this->fail("An obsolete approval must not create a quiz.");
        } catch (api_exception $exception) {
            $this->assertSame("confirmation_expired", $exception->machinecode);
            $this->assertSame("arguments_mismatch", $exception->details["reason"]);
            $this->assertFalse($DB->record_exists("quiz", ["course" => $course->id, "name" => "Stale quiz"]));
        }
    }
}
