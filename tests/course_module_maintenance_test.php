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
 * Regression coverage for assignment creation and safe module deletion.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp\write\registry;

/**
 * Exercise the Moodle activity creation and deletion safety contracts.
 */
final class course_module_maintenance_test extends advanced_testcase {
    /**
     * @covers \local_mcp\write\registry
     * @covers \mcptool_assign\write\create_activity
     * @covers \local_mcp\write\tool\delete_course_module
     */
    public function test_tools_are_registered_with_safe_schemas(): void {
        $tools = registry::get_tools();
        $this->assertArrayHasKey("assign_create_activity", $tools);
        $this->assertArrayHasKey("delete_course_module", $tools);
        $this->assertTrue($tools["assign_create_activity"]->requires_confirmation());
        $this->assertTrue($tools["delete_course_module"]->requires_confirmation());
        $this->assertTrue($tools["delete_course_module"]->is_destructive());
        $schema = $tools["delete_course_module"]->get_input_schema();
        foreach (["courseid", "cmid", "expectedsectionnum", "expectedmodname", "expectedname"] as $field) {
            $this->assertContains($field, $schema["required"]);
        }
        $assignschema = $tools["assign_create_activity"]->get_input_schema();
        $this->assertArrayHasKey("file_enabled", $assignschema["properties"]);
        $this->assertArrayHasKey("onlinetext_enabled", $assignschema["properties"]);
        $this->assertArrayHasKey("file_submissions", $assignschema["properties"]);
        $this->assertArrayHasKey("onlinetext", $assignschema["properties"]);
        $this->assertInstanceOf(\mcptool_assign\write\create_activity::class, $tools["assign_create_activity"]);
    }

    /**
     * @covers \local_mcp\write\tool\delete_course_module
     */
    public function test_deletion_refuses_mismatched_name_or_course(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module("page",
            ["course" => $course->id, "name" => "Keep this original"]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = registry::get_tools()["delete_course_module"];
        $args = [
            "courseid" => $course->id,
            "cmid" => $page->cmid,
            "expectedsectionnum" => 0,
            "expectedmodname" => "page",
            "expectedname" => "Wrong name",
        ];
        $this->expectException(api_exception::class);
        $tool->preview($args, $identity);
    }
    /**
     * @covers \local_mcp\write\tool\delete_course_module
     */
    public function test_deletion_removes_only_the_verified_module(): void {
        global $CFG, $DB, $USER;
        $this->resetAfterTest();
        if ((int)$CFG->branch <= 400) {
            // Isolate deletion from the legacy backup XML writer on recent PCRE builds.
            set_config('coursebinenable', 0, 'tool_recyclebin');
        }
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $selected = $this->getDataGenerator()->create_module("page",
            ["course" => $course->id, "name" => "Delete selected page"]);
        $preserved = $this->getDataGenerator()->create_module("page",
            ["course" => $course->id, "name" => "Preserve neighbouring page"]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = registry::get_tools()["delete_course_module"];
        $args = [
            "courseid" => $course->id,
            "cmid" => $selected->cmid,
            "expectedsectionnum" => 0,
            "expectedmodname" => "page",
            "expectedname" => "Delete selected page",
        ];
        $preview = $tool->preview($args, $identity);
        $this->assertSame((int)$selected->cmid, $preview["cmid"]);
        $this->assertTrue($DB->record_exists("course_modules", ["id" => $selected->cmid]));
        $result = $tool->execute($args, $identity);
        $this->assertTrue($result["deleted"]);
        $this->assertFalse($DB->record_exists("course_modules", ["id" => $selected->cmid]));
        $this->assertTrue($DB->record_exists("course_modules", ["id" => $preserved->cmid]));
    }

    /**
     * @covers \mcptool_assign\write\create_activity
     */
    public function test_assignment_requires_at_least_one_submission_type(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = registry::get_tools()["assign_create_activity"];
        $args = [
            "courseid" => $course->id,
            "sectionnum" => 0,
            "name" => "Invalid assignment",
            "file_enabled" => false,
            "onlinetext_enabled" => false,
        ];
        $this->expectException(api_exception::class);
        $tool->preview($args, $identity);
    }

    /**
     * @covers \mcptool_assign\write\create_activity::preview
     */
    public function test_assignment_creation_rejects_duplicate_names_in_one_section(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module("assign",
            ["course" => $course->id, "name" => "Existing assignment"]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = registry::get_tools()["assign_create_activity"];
        $this->expectException(api_exception::class);
        $tool->preview(["courseid" => $course->id, "sectionnum" => 0,
            "name" => "Existing assignment"], $identity);
    }

    /**
     * Exercise actual creation through add_moduleinfo, including the zero-valued
     * grade and file size options and the duplicate check after creation.
     *
     * @covers \mcptool_assign\write\create_activity
     * @covers \local_mcp\write\tool\activity_create_base
     */
    public function test_assignment_creates_file_only_activity_without_grade(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(["numsections" => 2]);
        $existing = $this->getDataGenerator()->create_module("page", [
            "course" => $course->id,
            "section" => 1,
            "name" => "Existing workshop",
        ]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = registry::get_tools()["assign_create_activity"];
        $args = [
            "courseid" => $course->id,
            "sectionnum" => 1,
            "name" => "Portfolio submission",
            "intro" => "<p>Submit the completed plan.</p>",
            "showdescription" => true,
            "allowsubmissionsfromdate" => 0,
            "duedate" => 0,
            "cutoffdate" => 0,
            "gradingduedate" => 0,
            "grade" => 0,
            "file_submissions" => true,
            "maxfiles" => 1,
            "maxbytes" => 0,
            "onlinetext" => false,
            "submissiondrafts" => true,
        ];
        $preview = $tool->preview($args, $identity);
        $this->assertTrue($preview["file_enabled"]);
        $this->assertFalse($preview["onlinetext_enabled"]);
        $this->assertSame(0.0, $preview["grade"]);
        $this->assertEquals(0, $DB->count_records("assign", ["course" => $course->id]));

        $result = $tool->execute($args, $identity);
        $this->assertEquals($course->id, $result["courseid"]);
        $this->assertSame("assign", $result["module"]);
        $cm = get_coursemodule_from_id("assign", $result["cmid"], $course->id, false, MUST_EXIST);
        $this->assertEquals($result["instanceid"], $cm->instance);
        $this->assertEquals(1, $cm->showdescription);
        $this->assertEquals(1, $DB->get_field("course_sections", "section", ["id" => $cm->section], MUST_EXIST));
        $assignment = $DB->get_record("assign", ["id" => $cm->instance], "*", MUST_EXIST);
        $this->assertEquals(0, $assignment->grade);
        $this->assertEquals(0, $assignment->duedate);
        $this->assertEquals(1, $assignment->submissiondrafts);
        $this->assertEquals(1, $assignment->maxattempts);
        $expectedmethod = defined("ASSIGN_ATTEMPT_REOPEN_METHOD_NONE")
            ? constant("ASSIGN_ATTEMPT_REOPEN_METHOD_NONE") : ASSIGN_ATTEMPT_REOPEN_METHOD_MANUAL;
        $this->assertSame($expectedmethod, $assignment->attemptreopenmethod);
        $this->assertStringContainsString("Submit the completed plan.", $assignment->intro);

        $fileconfig = [
            "assignment" => $cm->instance,
            "subtype" => "assignsubmission",
            "plugin" => "file",
        ];
        $this->assertEquals(1, $DB->get_field("assign_plugin_config", "value",
            $fileconfig + ["name" => "enabled"], MUST_EXIST));
        $this->assertEquals(1, $DB->get_field("assign_plugin_config", "value",
            $fileconfig + ["name" => "maxfilesubmissions"], MUST_EXIST));
        $this->assertEquals(0, $DB->get_field("assign_plugin_config", "value",
            $fileconfig + ["name" => "maxsubmissionsizebytes"], MUST_EXIST));
        $this->assertEquals(0, $DB->get_field("assign_plugin_config", "value", [
            "assignment" => $cm->instance,
            "subtype" => "assignsubmission",
            "plugin" => "onlinetext",
            "name" => "enabled",
        ], MUST_EXIST));

        try {
            $tool->execute($args, $identity);
            $this->fail("A duplicate assignment must not be created.");
        } catch (api_exception $e) {
            $this->assertEquals(1, $DB->count_records("assign", ["course" => $course->id]));
            $this->assertTrue($DB->record_exists("course_modules", ["id" => $existing->cmid]));
        }
    }

}
