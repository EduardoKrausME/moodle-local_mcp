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
 * Regression tests for quiz creation test.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use mcptool_quiz\quiz_audit_service;

/**
 * Regression tests for quiz MCP operations.
 * @covers \mcptool_quiz\write\create_activity
 * @covers \local_mcp\write\tool\activity_create_base
 * @covers \mcptool_quiz\quiz_audit_service
 */
final class quiz_creation_test extends advanced_testcase {
    /**
     * Creation preview and execution agree on hidden, ungraded quizzes.
     */
    public function test_hidden_ungraded_quiz_creation(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $args = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Hidden formative quiz",
            "visible" => false, "grade" => 0, "shuffleanswers" => true, "shufflequestions" => true];
        $before = $DB->count_records("quiz", ["course" => $course->id]);
        $preview = $tool->preview($args, $identity);
        $this->assertFalse($preview["visible"]);
        $this->assertFalse($preview["gradebook_item_expected"]);
        $this->assertSame($before, $DB->count_records("quiz", ["course" => $course->id]));
        $result = $tool->execute($args, $identity);
        $this->assertFalse($result["visible"]);
        $this->assertSame(0, $result["gradebook_item_count"]);
        $quiz = $DB->get_record("quiz", ["id" => $result["instanceid"]], "*", MUST_EXIST);
        $this->assertEquals(0, $quiz->grade);
        $this->assertEquals($preview["settings"]["decimalpoints"], $quiz->decimalpoints);
        $this->assertEquals($preview["settings"]["questiondecimalpoints"], $quiz->questiondecimalpoints);
        $this->assertEquals(1, $quiz->shuffleanswers);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, "student");
        $this->assertFalse(get_fast_modinfo($course, $student->id)->get_cm($result["cmid"])->uservisible);
        $this->assertEquals(1, $DB->get_field("quiz_sections", "shufflequestions",
            ["quizid" => $quiz->id, "firstslot" => 1]));
        $facts = quiz_audit_service::snapshot($result["cmid"], $identity)["facts"];
        $this->assertFalse($facts["quiz.visible"]);
        $this->assertSame(0, $facts["quiz.gradebook_item_count"]);
        $this->assertTrue($facts["quiz.shufflequestions"]);
    }

    /**
     * Invalid dates are rejected before any quiz is created.
     */
    public function test_create_preview_rejects_invalid_dates(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $this->expectException(api_exception::class);
        $tool->preview(["courseid" => $course->id, "sectionnum" => 0, "name" => "Invalid dates",
            "timeopen" => 200, "timeclose" => 100], $identity);
    }

    /**
     * A confirmed creation plan cannot be reused after the course structure changes.
     */
    public function test_creation_plan_rejects_stale_course_layout(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $args = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Planned quiz", "visible" => false];
        $preview = $tool->preview($args, $identity);
        $args["expected_plan_sha256"] = $preview["plan_sha256"];
        $this->getDataGenerator()->create_module("quiz", ["course" => $course->id, "section" => 0]);
        $this->expectException(api_exception::class);
        $tool->preview($args, $identity);
    }

    /**
     * Optional duplicate protection checks existing quiz names in the target section.
     */
    public function test_creation_preview_prevents_duplicate_name(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $args = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Duplicate quiz",
            "visible" => false, "prevent_duplicate" => true];
        $tool->execute($args, $identity);
        $this->expectException(api_exception::class);
        $tool->preview($args, $identity);
    }

    /**
     * Preview resolves effective defaults deterministically without creating records.
     */
    public function test_creation_preview_resolves_defaults_without_writes(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $args = ["courseid" => $course->id, "sectionnum" => 0, "name" => "  Defaults quiz  "];
        $tables = ["quiz", "course_modules", "course_sections", "grade_items", "files"];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = $DB->count_records($table);
        }
        $preview = $tool->preview($args, $identity);
        $this->assertSame($preview, $tool->preview($args, $identity));
        $this->assertSame("Defaults quiz", $preview["name"]);
        $this->assertTrue($preview["visible"]);
        $this->assertSame(0, $preview["settings"]["shuffleanswers"]);
        $this->assertArrayHasKey("completion", $preview["settings"]);
        foreach ($tables as $table) {
            $this->assertSame($before[$table], $DB->count_records($table), $table);
        }
        $args["expected_plan_sha256"] = $preview["plan_sha256"];
        $result = $tool->execute($args, $identity);
        $this->assertTrue($result["visible"]);
        $quiz = $DB->get_record("quiz", ["id" => $result["instanceid"]], "*", MUST_EXIST);
        $this->assertSame($preview["name"], $quiz->name);
        $this->assertEquals($preview["settings"]["shuffleanswers"], $quiz->shuffleanswers);
        $this->assertEquals($preview["settings"]["grade"], $quiz->grade);
    }

    /**
     * Nonexistent destination sections must not be created by a quiz preview.
     */
    public function test_creation_preview_does_not_create_missing_section(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $before = $DB->count_records("course_sections", ["course" => $course->id]);
        try {
            $tool->preview(["courseid" => $course->id, "sectionnum" => 9999, "name" => "Missing section"], $identity);
            $this->fail("The missing section should be rejected.");
        } catch (api_exception $exception) {
            $this->assertSame($before, $DB->count_records("course_sections", ["course" => $course->id]));
            $this->assertSame(0, $DB->count_records("quiz", ["course" => $course->id]));
        }
    }

    /**
     * Explicit visibility requires the native visibility capability.
     */
    public function test_creation_preview_requires_visibility_capability(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, "editingteacher");
        $roleid = $DB->get_field("role", "id", ["shortname" => "editingteacher"], MUST_EXIST);
        $context = \context_course::instance($course->id);
        assign_capability("moodle/course:activityvisibility", CAP_PROHIBIT, $roleid, $context->id);
        $this->setUser($teacher);
        $identity = new authenticated_identity($teacher->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $args = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Permission test"];
        $this->assertTrue($tool->preview($args, $identity)["visible"]);
        $args["visible"] = false;
        $this->expectException(api_exception::class);
        $tool->preview($args, $identity);
    }

    /**
     * Student visibility, section inheritance and gradebook preservation.
     */
    public function test_hidden_quiz_preserves_gradebook_and_completion(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config("enablecompletion", 1);
        $course = $this->getDataGenerator()->create_course(["enablecompletion" => 1]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, "student");
        $this->getDataGenerator()->create_module("quiz", ["course" => $course->id, "grade" => 10]);
        $before = $DB->get_records("grade_items", ["courseid" => $course->id], "id ASC");
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $result = $tool->execute(["courseid" => $course->id, "sectionnum" => 0, "name" => "Formative",
            "grade" => 0, "completion_disabled" => true, "visible" => false, "attempts" => 0,
            "preferredbehaviour" => "interactive", "shuffleanswers" => false], $identity);
        $facts = quiz_audit_service::snapshot($result["cmid"], $identity)["facts"];
        $this->assertFalse(get_fast_modinfo($course, $student->id)->get_cm($result["cmid"])->uservisible);
        $this->assertSame(0, $facts["quiz.completion"]);
        $this->assertSame(0, $facts["quiz.attempts"]);
        $this->assertFalse($facts["quiz.shuffleanswers"]);
        $this->assertSame("interactive", $facts["quiz.preferredbehaviour"]);
        $this->assertSame(array_keys($before), array_keys($DB->get_records("grade_items", ["courseid" => $course->id], "id ASC")));
        foreach ($before as $item) {
            $this->assertEquals($item->gradetype, $DB->get_field("grade_items", "gradetype", ["id" => $item->id]));
            $this->assertEquals($item->grademax, $DB->get_field("grade_items", "grademax", ["id" => $item->id]));
        }
    }

    /**
     * Omitted visibility follows a hidden section.
     */
    public function test_omitted_visibility_follows_hidden_section(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(["numsections" => 2]);
        course_create_sections_if_missing($course, [1]);
        $DB->set_field("course_sections", "visible", 0, ["course" => $course->id, "section" => 1]);
        rebuild_course_cache($course->id, true);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $args = ["courseid" => $course->id, "sectionnum" => 1, "name" => "Hidden section quiz", "grade" => 0];
        $this->assertFalse($tool->preview($args, $identity)["visible"]);
        $this->assertFalse($tool->execute($args, $identity)["visible"]);
    }

    /**
     * Explicit completion modes match their persisted native rules.
     */
    public function test_explicit_completion_modes(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config("enablecompletion", 1);
        $course = $this->getDataGenerator()->create_course(["enablecompletion" => 1]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $base = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Completion mode", "visible" => false];
        $cases = [
            ["completion" => 0, "grade" => 0],
            ["completion" => 1, "grade" => 0],
            ["completion" => 2, "completion_requireview" => true, "grade" => 0],
            ["completion" => 2, "completion_requiregrade" => true, "grade" => 10],
        ];
        foreach ($cases as $case) {
            $args = $case + $base;
            $plan = $tool->preview($args, $identity);
            $args["expected_plan_sha256"] = $plan["plan_sha256"];
            $result = $tool->execute($args, $identity);
            $cm = $DB->get_record("course_modules", ["id" => $result["cmid"]], "*", MUST_EXIST);
            $this->assertEquals($case["completion"], $cm->completion);
            $this->assertEquals((int)!empty($case["completion_requireview"]), $cm->completionview);
            $this->assertSame(!empty($case["completion_requiregrade"]), $cm->completiongradeitemnumber !== null);
        }
    }

    /**
     * Automatic completion must have explicit rules and grade-based rules need a grade.
     */
    public function test_explicit_completion_rejects_invalid_rules(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config("enablecompletion", 1);
        $course = $this->getDataGenerator()->create_course(["enablecompletion" => 1]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $base = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Invalid completion", "grade" => 0];
        $cases = [
            ["completion" => 2],
            ["completion" => 2, "completion_requiregrade" => true],
            ["completion" => 1, "completion_disabled" => true],
            ["completion" => 1, "completion_requireview" => true],
        ];
        foreach ($cases as $case) {
            try {
                $tool->preview($case + $base, $identity);
                $this->fail("Invalid completion settings were accepted.");
            } catch (api_exception $exception) {
                $this->assertSame("invalid_params", $exception->machinecode);
            }
        }
        $this->assertSame(0, $DB->count_records("quiz", ["course" => $course->id]));
    }

    /**
     * A preview identifies the exact position and creation preserves the surrounding modules.
     */
    public function test_create_quiz_between_existing_activities(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $first = $this->getDataGenerator()->create_module("label", ["course" => $course->id, "section" => 0]);
        $second = $this->getDataGenerator()->create_module("label", ["course" => $course->id, "section" => 0]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $args = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Positioned quiz",
            "visible" => false, "grade" => 0, "aftercmid" => $first->cmid];
        $plan = $tool->preview($args, $identity);
        $this->assertEquals($second->cmid, $plan["position"]["beforecmid"]);
        $this->assertSame($plan, $tool->preview($args, $identity));
        $result = $tool->execute($args + ["expected_plan_sha256" => $plan["plan_sha256"]], $identity);
        $expected = $plan["position"]["sequence"];
        array_splice($expected, $plan["position"]["index"], 0, [$result["cmid"]]);
        $actual = $DB->get_field("course_sections", "sequence", ["id" => $plan["sectionid"]], MUST_EXIST);
        $this->assertSame($expected, array_map("intval", explode(",", $actual)));
        $this->assertFalse($result["visible"]);
        $list = new \local_mcp\read\tool\get_quizzes();
        $rows = $list->execute(["courseid" => $course->id, "includehidden" => true], $identity);
        $this->assertCount(1, $rows["quizzes"]);
        $this->assertFalse($rows["quizzes"][0]["visible"]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, "student");
        $this->setUser($student);
        $studentidentity = new authenticated_identity($student->id, "test", ["mcp:read"]);
        $this->assertSame([], $list->execute(["courseid" => $course->id], $studentidentity)["quizzes"]);
        $this->expectException(api_exception::class);
        $list->execute(["courseid" => $course->id, "includehidden" => true], $studentidentity);
    }

    /**
     * Creation must reject maximum grades that the update contract would reject.
     */
    public function test_creation_rejects_unrepresentable_grades(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $base = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Precision quiz"];
        foreach ([["grade" => 100000], ["grade" => 0.000001],
                ["grade" => 99999, "overallfeedback" => "Feedback"]] as $args) {
            try {
                $tool->preview($args + $base, $identity);
                $this->fail("An unrepresentable grade was accepted.");
            } catch (api_exception $exception) {
                $this->assertSame("invalid_params", $exception->machinecode);
            }
        }
        $this->assertSame(0, $DB->count_records("quiz", ["course" => $course->id]));
    }
}
