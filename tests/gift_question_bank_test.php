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
 * Import a complete GIFT question bank through Moodle's native question APIs.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use context_course;
use context_module;
use context;
use local_mcp\exception\api_exception;
use local_mcp\question\bank_service;
use local_mcp\question\gift_import_service;
use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\import_gift_question_bank;
use local_mcp\protocol\mcp_server;
use ReflectionMethod;

/**
 * Test native GIFT imports, preview safety, and MCP confirmation.
 *
 * @covers \local_mcp\question\gift_import_service
 * @covers \local_mcp\question\gift_format
 * @covers \local_mcp\write\tool\import_gift_question_bank
 */
final class gift_question_bank_test extends advanced_testcase {
    /**
     * @return array User and course context for an authorized import.
     */
    private function setup_import(): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        global $CFG;

        $context = context_course::instance($course->id);
        if ((int)$CFG->version >= 2025041400) {
            // Moodle 5+ question importers only accept module-backed banks.
            $bank = $this->getDataGenerator()->create_module("qbank", ["course" => $course->id]);
            $context = context_module::instance((int)$bank->cmid);
        }
        $identity = new authenticated_identity((int)get_admin()->id, "test", ["mcp:write"]);
        return [$context, $identity];
    }

    /**
     * @param context $ctx Internal context used by the fixture.
     * @return array External course/module selector.
     */
    private function target(context $ctx): array {
        $args = ["courseid" => (int)$ctx->get_course_context()->instanceid];
        if ($ctx->contextlevel === CONTEXT_MODULE) {
            $args["cmid"] = (int)$ctx->instanceid;
        }
        return $args;
    }

    /**
     * @return string A GIFT file containing different question types.
     */
    private function gift(): string {
        return "::Q1::What is 2 + 2? {=4 ~3 ~5}\n\n"
            . "::Q2::The Earth is round. {TRUE}\n\n"
            . "::Q3::What is the capital of France? {=Paris}\n";
    }

    /**
     * Preview must not create any question or category.
     */
    public function test_preview_is_read_only_and_import_creates_all_questions(): void {
        global $DB;

        [$ctx, $identity] = $this->setup_import();
        $args = $this->target($ctx) + ["name" => "GIFT Test Category",
            "idnumber" => "GIFT-TEST-001", "gift" => $this->gift()];
        $tool = new import_gift_question_bank();

        $preview = $tool->preview($args, $identity);
        $this->assertSame(3, $preview["question_count"]);
        $this->assertArrayNotHasKey("contextid", $preview);
        $this->assertSame($args["courseid"], $preview["courseid"]);
        $this->assertSame($args["cmid"] ?? null, $preview["cmid"]);
        $this->assertFalse($DB->record_exists("question_categories",
            ["name" => "GIFT Test Category", "contextid" => $ctx->id]));

        $result = $tool->execute($args, $identity);
        $this->assertSame(3, $result["question_count"]);
        $this->assertArrayNotHasKey("contextid", $result);
        $this->assertSame($args["courseid"], $result["courseid"]);
        $this->assertSame($args["cmid"] ?? null, $result["cmid"]);
        $this->assertCount(3, array_unique($result["question_ids"]));
        $this->assertSame("GIFT-TEST-001", $DB->get_field("question_categories",
            "idnumber", ["id" => $result["categoryid"]]));
        global $CFG;
        if ((int)$CFG->version < 2022041900) {
            $types = $DB->get_records("question",
                ["category" => $result["categoryid"], "parent" => 0], "id ASC", "id, qtype");
        } else {
            $types = $DB->get_records_sql("SELECT q.id, q.qtype
                FROM {question} q
                JOIN {question_versions} v ON v.questionid = q.id
                JOIN {question_bank_entries} e ON e.id = v.questionbankentryid
                WHERE e.questioncategoryid = :categoryid", ["categoryid" => $result["categoryid"]]);
        }
        $this->assertCount(3, $types);
        $this->assertEqualsCanonicalizing(["multichoice", "truefalse", "shortanswer"],
            array_values(array_map(static fn($q) => $q->qtype, $types)));

        // A retry with the same target must not silently duplicate the bank.
        $this->expectException(api_exception::class);
        gift_import_service::inspect($args, $identity);
    }

    /**
     * Reject category directives that could redirect questions outside the approved target.
     */
    public function test_embedded_category_directives_are_rejected_without_writes(): void {
        global $DB;

        [$ctx, $identity] = $this->setup_import();
        $args = $this->target($ctx) + ["name" => "Do Not Create",
            "gift" => "\$CATEGORY: elsewhere\n\n::Q1::A? {=Yes ~No}\n"];
        $this->expectException(api_exception::class);
        try {
            gift_import_service::execute($args, $identity);
        } finally {
            $this->assertFalse($DB->record_exists("question_categories",
                ["name" => "Do Not Create", "contextid" => $ctx->id]));
        }
    }

    /**
     * One GIFT payload is approved once, then imported as a single batch.
     */
    public function test_mcp_requires_confirmation_for_entire_batch(): void {
        if (!import_gift_question_bank::is_supported()) {
            $this->markTestSkipped("The MCP GIFT import tool is not exposed on Moodle 5+.");
        }
        global $DB;

        [$ctx, $identity] = $this->setup_import();
        $args = $this->target($ctx) + ["name" => "Approved Import",
            "gift" => $this->gift()];
        $server = new mcp_server("write");
        $method = new ReflectionMethod(mcp_server::class, "call_tool");
        $method->setAccessible(true);
        $pending = $method->invoke($server, "import_gift_question_bank", $args,
            [], $identity, "test-access-token");
        $this->assertSame("confirmation_pending", $pending["status"]);
        $this->assertSame(3, $pending["preview"]["question_count"]);
        $this->assertFalse($DB->record_exists("question_categories",
            ["name" => "Approved Import", "contextid" => $ctx->id]));
        $confirmed = $method->invoke($server, "import_gift_question_bank",
            $args + ["confirmation_token" => $pending["confirmation_token"]],
            [], $identity, "test-access-token");
        $this->assertSame(3, $confirmed["question_count"]);
        $this->assertTrue($DB->record_exists("question_categories",
            ["id" => $confirmed["categoryid"]]));
    }

    /**
     * Verify input and registry schema before any import.
     */
    public function test_tool_schema_and_empty_gift(): void {
        [$ctx, $identity] = $this->setup_import();
        $tool = new import_gift_question_bank();
        $this->assertSame("moodle/question:add", $tool->get_required_capability());
        $this->assertTrue($tool->supports_dry_run());
        $this->assertTrue($tool->requires_confirmation());
        $this->assertContains("gift", $tool->get_input_schema()["required"]);
        $this->expectException(api_exception::class);
        $tool->preview($this->target($ctx) + ["name" => "Empty",
            "gift" => ""], $identity);
    }
    /**
     * Legacy context IDs must not be accepted by the public MCP importer.
     */
    public function test_mcp_rejects_contextid_argument(): void {
        if (!import_gift_question_bank::is_supported()) {
            $this->markTestSkipped("The MCP GIFT import tool is not exposed on Moodle 5+.");
        }
        global $DB;
        [$ctx, $identity] = $this->setup_import();
        $args = $this->target($ctx) + ["contextid" => (int)$ctx->id,
            "name" => "Unexpected context argument", "gift" => $this->gift()];
        $server = new mcp_server("write");
        $method = new ReflectionMethod(mcp_server::class, "call_tool");
        $method->setAccessible(true);
        try {
            $method->invoke($server, "import_gift_question_bank", $args, [], $identity, "test-access-token");
            $this->fail("The public MCP schema must reject contextid.");
        } catch (api_exception $e) {
            $this->assertFalse($DB->record_exists("question_categories",
                ["name" => "Unexpected context argument", "contextid" => $ctx->id]));
        }
    }

    /**
     * Reuse the selected category without creating any new category.
     */
    public function test_import_into_existing_category_is_atomic_and_preserves_metadata(): void {
        global $CFG, $DB;

        [$ctx, $identity] = $this->setup_import();
        $category = bank_service::create_category([
            "contextid" => $ctx->id,
            "name" => "Existing QA category",
            "idnumber" => "EXISTING-QA-001",
        ], $identity);
        $categoryid = (int)$category["id"];
        $before = $DB->count_records("question_categories", ["contextid" => $ctx->id]);
        $args = $this->target($ctx) + ["categoryid" => $categoryid, "gift" => $this->gift()];
        $tool = new import_gift_question_bank();

        $preview = $tool->preview($args, $identity);
        $this->assertSame("existing", $preview["mode"]);
        $this->assertSame($categoryid, $preview["categoryid"]);
        $this->assertSame(3, $preview["question_count"]);
        $this->assertEquals($before, $DB->count_records("question_categories",
            ["contextid" => $ctx->id]));

        $result = $tool->execute($args, $identity);
        $this->assertSame("existing", $result["mode"]);
        $this->assertSame($categoryid, $result["categoryid"]);
        $this->assertSame(3, $result["question_count"]);
        $this->assertEquals($before, $DB->count_records("question_categories",
            ["contextid" => $ctx->id]));
        $this->assertSame("EXISTING-QA-001", $DB->get_field("question_categories",
            "idnumber", ["id" => $categoryid]));
        if ((int)$CFG->version < 2022041900) {
            $this->assertCount(3, $DB->get_records("question",
                ["category" => $categoryid, "parent" => 0]));
        } else {
            $this->assertCount(3, $DB->get_records("question_bank_entries",
                ["questioncategoryid" => $categoryid]));
        }

        // Check every version, including drafts and hidden questions.
        $this->expectException(api_exception::class);
        gift_import_service::inspect($args, $identity);
    }

    /**
     * An existing category must belong to the explicitly selected bank context.
     */
    public function test_import_rejects_wrong_context_for_existing_category(): void {
        [$ctx, $identity] = $this->setup_import();
        $category = bank_service::create_category([
            "contextid" => $ctx->id,
            "name" => "Context-restricted QA",
        ], $identity);
        $othercourse = $this->getDataGenerator()->create_course();
        $otherctx = context_course::instance($othercourse->id);
        if ($ctx->contextlevel === CONTEXT_MODULE) {
            $otherbank = $this->getDataGenerator()->create_module("qbank", ["course" => $othercourse->id]);
            $otherctx = context_module::instance((int)$otherbank->cmid);
        }
        $args = $this->target($otherctx) + [
            "categoryid" => (int)$category["id"],
            "gift" => $this->gift(),
        ];
        $this->expectException(api_exception::class);
        gift_import_service::inspect($args, $identity);
    }

    /**
     * Metadata for an existing category cannot be rewritten during GIFT import.
     */
    public function test_existing_category_rejects_new_category_parameters(): void {
        [$ctx, $identity] = $this->setup_import();
        $category = bank_service::create_category([
            "contextid" => $ctx->id,
            "name" => "Immutable QA",
        ], $identity);
        $args = $this->target($ctx) + ["categoryid" => (int)$category["id"],
            "name" => "Unexpected replacement name",
            "gift" => $this->gift(),
        ];
        $this->expectException(api_exception::class);
        gift_import_service::inspect($args, $identity);
    }

    /**
     * Duplicate GIFT question names must be rejected before touching the database.
     */
    public function test_duplicate_names_in_gift_are_rejected(): void {
        [$ctx, $identity] = $this->setup_import();
        $args = $this->target($ctx) + ["name" => "No duplicated questions",
            "gift" => "::Same name::First question? {=Yes ~No}\n\n"
                . "::Same name::Second question? {=Yes ~No}\n",
        ];
        $this->expectException(api_exception::class);
        gift_import_service::inspect($args, $identity);
    }

    /**
     * The existing-category path must also pass through MCP confirmation.
     */
    public function test_mcp_confirms_existing_category_import_as_one_batch(): void {
        if (!import_gift_question_bank::is_supported()) {
            $this->markTestSkipped("The MCP GIFT import tool is not exposed on Moodle 5+.");
        }
        global $DB;

        [$ctx, $identity] = $this->setup_import();
        $category = bank_service::create_category([
            "contextid" => $ctx->id,
            "name" => "Confirmed QA",
        ], $identity);
        $args = $this->target($ctx) + ["categoryid" => (int)$category["id"],
            "gift" => $this->gift(),
        ];
        $tool = new import_gift_question_bank();
        $schema = $tool->get_input_schema();
        $this->assertContains("courseid", $schema["required"]);
        $this->assertArrayHasKey("cmid", $schema["properties"]);
        $this->assertArrayNotHasKey("contextid", $schema["properties"]);
        $this->assertContains("gift", $schema["required"]);
        $this->assertNotContains("name", $schema["required"]);
        $this->assertArrayHasKey("categoryid", $schema["properties"]);

        $server = new mcp_server("write");
        $method = new ReflectionMethod(mcp_server::class, "call_tool");
        $method->setAccessible(true);
        $pending = $method->invoke($server, "import_gift_question_bank",
            $args, [], $identity, "test-access-token");
        $this->assertSame("confirmation_pending", $pending["status"]);
        $this->assertSame("existing", $pending["preview"]["mode"]);
        global $CFG;
        if ((int)$CFG->version < 2022041900) {
            $this->assertFalse($DB->record_exists("question", [
                "category" => (int)$category["id"], "parent" => 0,
            ]));
        } else {
            $this->assertFalse($DB->record_exists("question_bank_entries",
                ["questioncategoryid" => (int)$category["id"]]));
        }

        $confirmed = $method->invoke($server, "import_gift_question_bank",
            $args + ["confirmation_token" => $pending["confirmation_token"]],
            [], $identity, "test-access-token");
        $this->assertSame(3, $confirmed["question_count"]);
        $this->assertSame((int)$category["id"], $confirmed["categoryid"]);
    }

    /**
     * Preview must match the native importer's supported contexts.
     */
    public function test_existing_course_category_matches_native_importer(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $ctx = context_course::instance($course->id);
        $identity = new authenticated_identity((int)get_admin()->id, "test", ["mcp:write"]);
        $category = bank_service::create_category([
            "contextid" => $ctx->id,
            "name" => "Legacy course QA",
        ], $identity);
        $args = $this->target($ctx) + ["categoryid" => (int)$category["id"],
            "gift" => $this->gift(),
        ];
        if ((int)$CFG->version >= 2025041400) {
            try {
                gift_import_service::inspect($args, $identity);
                $this->fail("Course context must be rejected before confirmation.");
            } catch (api_exception $e) {
                $this->assertSame("gift_requires_module_context", $e->machinecode);
            }
            $this->assertFalse($DB->record_exists("question_bank_entries",
                ["questioncategoryid" => (int)$category["id"]]));
        } else {
            $result = gift_import_service::inspect($args, $identity);
            $this->assertSame("existing", $result["mode"]);
            $this->assertSame((int)$category["id"], $result["categoryid"]);
        }
    }

    /**
     * New child categories in legacy course contexts cannot be imported on Moodle 5+.
     */
    public function test_new_course_category_matches_native_importer(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $ctx = context_course::instance($course->id);
        $identity = new authenticated_identity((int)get_admin()->id, "test", ["mcp:write"]);
        $parent = bank_service::create_category([
            "contextid" => $ctx->id, "name" => "Legacy parent",
        ], $identity);
        $args = $this->target($ctx) + ["parentid" => (int)$parent["id"],
            "name" => "Child import", "gift" => $this->gift()];
        if ((int)$CFG->version >= 2025041400) {
            try {
                gift_import_service::inspect($args, $identity);
                $this->fail("Course context must be rejected before confirmation.");
            } catch (api_exception $e) {
                $this->assertSame("gift_requires_module_context", $e->machinecode);
            }
        } else {
            $preview = gift_import_service::inspect($args, $identity);
            $this->assertSame("create", $preview["mode"]);
            $this->assertSame(3, $preview["question_count"]);
        }
        $this->assertFalse($DB->record_exists("question_categories",
            ["contextid" => $ctx->id, "name" => "Child import"]));
    }


    /**
     * A course-only import on Moodle 5+ asks for cmid, never contextid.
     */
    public function test_missing_cmid_error_does_not_expose_context_ids(): void {
        global $CFG, $DB;
        if ((int)$CFG->version < 2025041400) {
            $this->markTestSkipped("Native shared question banks require Moodle 5+.");
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $ctx = context_course::instance($course->id);
        $identity = new authenticated_identity((int)get_admin()->id, "test", ["mcp:write"]);
        $args = ["courseid" => (int)$course->id, "name" => "GIFT target", "gift" => $this->gift()];
        $before = $DB->count_records("question_categories", ["contextid" => $ctx->id]);
        $this->getDataGenerator()->create_module("qbank", ["course" => $course->id]);
        try {
            gift_import_service::inspect($args, $identity);
            $this->fail("Moodle 5+ requires a bank cmid.");
        } catch (api_exception $e) {
            $this->assertSame("gift_requires_module_context", $e->machinecode);
            $this->assertStringContainsString("cmid", $e->get_public_message());
            $this->assertStringNotContainsString("contextid", $e->get_public_message());
            $this->assertArrayNotHasKey("supported_contextids", $e->details);
        }
        $this->assertSame($before, $DB->count_records("question_categories", ["contextid" => $ctx->id]));
    }

    /**
     * A CMID must belong to the requested course.
     */
    public function test_rejects_cmid_from_another_course(): void {
        [$ctx, $identity] = $this->setup_import();
        $othercourse = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module("quiz", ["course" => $othercourse->id]);
        $args = ["courseid" => (int)$ctx->get_course_context()->instanceid,
            "cmid" => (int)$quiz->cmid, "name" => "Wrong course", "gift" => $this->gift()];
        $this->expectException(api_exception::class);
        gift_import_service::inspect($args, $identity);
    }

    /**
     * An unrelated activity cannot be used as a question bank.
     */
    public function test_rejects_non_bank_cmid(): void {
        [$ctx, $identity] = $this->setup_import();
        $courseid = (int)$ctx->get_course_context()->instanceid;
        $page = $this->getDataGenerator()->create_module("page", ["course" => $courseid]);
        $this->expectException(api_exception::class);
        gift_import_service::inspect(["courseid" => $courseid, "cmid" => (int)$page->cmid,
            "name" => "Wrong module", "gift" => $this->gift()], $identity);
    }

    /**
     * The resolved module still enforces the connected user's permissions.
     */
    public function test_resolved_cmid_requires_question_add_permission(): void {
        global $DB;
        [$ctx, $identity] = $this->setup_import();
        $courseid = (int)$ctx->get_course_context()->instanceid;
        $quiz = $this->getDataGenerator()->create_module("quiz", ["course" => $courseid]);
        $bankctx = context_module::instance((int)$quiz->cmid);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $courseid, "editingteacher");
        $roleid = $DB->get_field("role", "id", ["shortname" => "editingteacher"], MUST_EXIST);
        assign_capability("moodle/question:add", CAP_PROHIBIT, $roleid, $bankctx->id);
        $this->setUser($user);
        $identity = new authenticated_identity((int)$user->id, "test", ["mcp:write"]);
        try {
            gift_import_service::inspect(["courseid" => $courseid, "cmid" => (int)$quiz->cmid,
                "name" => "Not allowed", "gift" => $this->gift()], $identity);
            $this->fail("Permission must be checked against the resolved bank.");
        } catch (api_exception $e) {
            $this->assertSame("permission_denied", $e->machinecode);
        }
    }

    /**
     * Category discovery works with the same course/module selector.
     */
    public function test_list_categories_by_course_and_cmid(): void {
        [$ctx, $identity] = $this->setup_import();
        $category = bank_service::create_category([
            "contextid" => $ctx->id, "name" => "Discoverable category",
        ], $identity);
        $tool = new \local_mcp\read\tool\list_question_categories();
        $args = $this->target($ctx);
        $this->assertSame((int)$ctx->id, (int)$tool->resolve_context($args)->id);
        $categories = array_column($tool->execute($args, $identity)["categories"], null, "id");
        $this->assertArrayHasKey((int)$category["id"], $categories);
        $this->assertArrayNotHasKey("contextid", $categories[(int)$category["id"]]);
    }
}
