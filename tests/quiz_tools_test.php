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
 * Regression and permission tests for quiz MCP tools.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use mcptool_quiz\provider;
use mcptool_quiz\quiz_service;

/**
 * @covers \mcptool_quiz\provider
 * @covers \mcptool_quiz\write\create_activity
 * @covers \local_mcp\write\tool\activity_create_base
 * @covers \mcptool_quiz\quiz_service
 * @covers \mcptool_quiz\quiz_audit_service
 * @covers \mcptool_quiz\quiz_review_service
 * @covers \mcptool_quiz\quiz_compat
 * @covers \mcptool_quiz\quiz_feedback_service
 * @covers \mcptool_quiz\write\set_section_shuffle
 * @covers \mcptool_quiz\write\set_question_version
 * @covers \mcptool_quiz\write\add_question
 * @covers \mcptool_quiz\attempt_service
 * @covers \mcptool_quiz\regrade_service
 * @covers \mcptool_quiz\question_usage_service
 */
final class quiz_tools_test extends advanced_testcase {
    /**
     * Method test_registration_and_write_confirmation.
     *
     * @return void Return value.
     */
    public function test_registration_and_write_confirmation(): void {
        $p = new provider();
        $read = $p->get_read_tools();
        $write = $p->get_write_tools();
        $this->assertCount(8, $read);
        $this->assertCount(9, $write);
        $names = [];
        foreach (array_merge($read, $write) as $tool) {
            $names[] = $tool->get_name();
            $this->assertSame("object", $tool->get_input_schema()["type"]);
        }
        $this->assertSameSize(array_unique($names), $names);
        $this->assertContains('quiz_get_proctoring_status', $names);
        $this->assertContains('quiz_validate', $names);
        $this->assertContains('bulk_quiz_add_questions', array_map(static function($tool): string {
            return $tool->get_name();
        }, $write));
        foreach ($write as $tool) {
            $this->assertTrue($tool->requires_confirmation());
        }
        $regrade = new \mcptool_quiz\write\regrade_attempt();
        $this->assertContains("expected_timemodified", $regrade->get_input_schema()["required"]);
        $this->assertContains("expected_sumgrades", $regrade->get_input_schema()["required"]);
    }

    /**
     * The optional status check must work without the Proctoring plugin.
     */
    public function test_proctoring_status_without_optional_plugin(): void {
        if (get_config('local_kopere_proctoring', 'version') !== false) {
            $this->markTestSkipped('This test covers the installation without Kopere Proctoring.');
        }
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $identity = new authenticated_identity($USER->id, 'test', ['mcp:read']);
        $tool = new \mcptool_quiz\read\get_proctoring_status();

        $result = $tool->execute(['cmid' => $module->cmid], $identity);
        $this->assertFalse($result['installed']);
        $this->assertFalse($result['available']);
        $this->assertSame('not_installed', $result['status']);
        $this->assertSame($module->cmid, $result['cmid']);
        $this->assertSame(
            \mcptool_quiz\read\get_proctoring_status::MARKETPLACE_URL,
            $result['marketplace_url']
        );
        $this->assertArrayNotHasKey('policies', $result);
    }

    /**
     * Only users who may read quiz reports can obtain proctoring settings.
     */
    public function test_student_cannot_read_proctoring_settings(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $tool = new \mcptool_quiz\read\get_proctoring_status();
        $identity = new authenticated_identity($student->id, 'test', ['mcp:read']);

        $this->assertSame('mod/quiz:viewreports', $tool->get_required_capability());
        $this->expectException(api_exception::class);
        $tool->execute(['cmid' => $module->cmid], $identity);
    }

    /**
     * Method test_student_cannot_manage_quiz_slots.
     *
     * @return void Return value.
     */
    public function test_student_cannot_manage_quiz_slots(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, "student");
        $this->setUser($student);
        $identity = new authenticated_identity($student->id, "test", ["mcp:read"]);
        $this->expectException(api_exception::class);
        quiz_service::slots(["cmid" => $module->cmid], $identity);
    }

    /**
     * Method test_updating_quiz_does_not_change_unrelated_settings.
     *
     * @return void Return value.
     */
    public function test_updating_quiz_does_not_change_unrelated_settings(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id]);
        $old = $DB->get_record("quiz", ["id" => $module->id], "*", MUST_EXIST);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        quiz_service::update(["cmid" => $module->cmid,
            "name" => "Updated quiz title", "timelimit" => 900], $identity);
        $new = $DB->get_record("quiz", ["id" => $module->id], "*", MUST_EXIST);
        $this->assertSame("Updated quiz title", $new->name);
        $this->assertEquals(900, $new->timelimit);
        $this->assertSame($old->grademethod, $new->grademethod);
        $this->assertSame($old->preferredbehaviour, $new->preferredbehaviour);
    }


    /**
     * Native grade transitions retain the grade item and preserve unrelated teacher grades.
     */
    public function test_native_maximum_grade_update(): void {
        global $DB, $CFG, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->libdir . "/gradelib.php");
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, "student");
        $other = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id, "grade" => 10]);
        grade_update("mod/quiz", $course->id, "mod", "quiz", $other->id, 0,
            ["userid" => $student->id, "rawgrade" => 7]);
        $otheritem = $DB->get_record("grade_items", ["itemmodule" => "quiz", "iteminstance" => $other->id], "*", MUST_EXIST);
        $othergrade = $DB->get_record("grade_grades", ["itemid" => $otheritem->id, "userid" => $student->id], "*", MUST_EXIST);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $creator = new \mcptool_quiz\write\create_activity();
        $quiz = $creator->execute(["courseid" => $course->id, "sectionnum" => 0,
            "name" => "Maximum grade", "grade" => 0, "completion_disabled" => true], $identity);
        $params = ["itemmodule" => "quiz", "iteminstance" => $quiz["instanceid"], "itemtype" => "mod"];
        $args = ["cmid" => $quiz["cmid"], "grade" => 10, "overallfeedback" => ""];
        $preview = quiz_service::update_preview($args, $identity);
        $this->assertFalse($DB->record_exists("grade_items", $params));
        $args["expected_settings_sha256"] = $preview["settings_sha256"];
        quiz_service::update($args, $identity);
        $item = $DB->get_record("grade_items", $params, "*", MUST_EXIST);
        $this->assertEquals(10, $item->grademax);
        grade_regrade_final_grades($course->id);
        $placeholder = $DB->get_record("grade_grades", ["itemid" => $item->id, "userid" => $student->id], "*", MUST_EXIST);
        $this->assertNull($placeholder->rawgrade);
        $this->assertNull($placeholder->finalgrade);
        quiz_service::update(["cmid" => $quiz["cmid"], "grade" => 20], $identity);
        $this->assertEquals(20, $DB->get_field("grade_items", "grademax", ["id" => $item->id]));
        $result = quiz_service::update(["cmid" => $quiz["cmid"], "grade" => 0], $identity);
        $this->assertSame(1, $result["gradebook_item_count"]);
        $this->assertSame(0.0, $result["grade"]);
        $this->assertEquals(GRADE_TYPE_NONE, $DB->get_field("grade_items", "gradetype", ["id" => $item->id]));
        $this->assertEquals($otheritem->grademax, $DB->get_field("grade_items", "grademax", ["id" => $otheritem->id]));
        $this->assertEquals($othergrade->rawgrade, $DB->get_field("grade_grades", "rawgrade", ["id" => $othergrade->id]));
    }

    /**
     * Locked items cannot report a successful grade or name change.
     */
    public function test_locked_grade_item_rejects_update(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id, "grade" => 10]);
        $DB->set_field("grade_items", "locked", time(), ["itemmodule" => "quiz", "iteminstance" => $quiz->id]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        foreach ([["grade" => 20], ["name" => "Forbidden rename"]] as $change) {
            try {
                quiz_service::update($change + ["cmid" => $quiz->cmid], $identity);
                $this->fail("A locked item allowed a change.");
            } catch (api_exception $exception) {
                $this->assertSame("invalid_params", $exception->machinecode);
            }
        }
        $this->assertEquals(10, $DB->get_field("quiz", "grade", ["id" => $quiz->id]));
        $this->assertSame($quiz->name, $DB->get_field("quiz", "name", ["id" => $quiz->id]));
    }

    /**
     * Teacher gradebook entries block maximum grade changes even without a quiz attempt.
     */
    public function test_grade_update_rejects_existing_gradebook_entry(): void {
        global $DB, $CFG, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->libdir . "/gradelib.php");
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, "student");
        $quiz = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id, "grade" => 10]);
        grade_update("mod/quiz", $course->id, "mod", "quiz", $quiz->id, 0,
            ["userid" => $student->id, "rawgrade" => 7]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        try {
            quiz_service::update_preview(["cmid" => $quiz->cmid, "grade" => 0], $identity);
            $this->fail("An existing gradebook entry did not block the update.");
        } catch (api_exception $exception) {
            $this->assertSame("invalid_params", $exception->machinecode);
        }
        $this->assertEquals(10, $DB->get_field("quiz", "grade", ["id" => $quiz->id]));
    }

    /**
     * Empty aggregation rows must not bypass protection for actual grades or teacher settings.
     */
    public function test_grade_update_protects_individual_grade_data(): void {
        global $DB, $CFG, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->libdir . "/gradelib.php");
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, "student");
        $quiz = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id, "grade" => 10]);
        $item = $DB->get_record("grade_items", ["itemmodule" => "quiz", "iteminstance" => $quiz->id], "*", MUST_EXIST);
        $entry = new \grade_grade(["itemid" => $item->id, "userid" => $student->id], false);
        $entry->insert("system");
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $args = ["cmid" => $quiz->cmid, "grade" => 20, "overallfeedback" => ""];
        quiz_service::update_preview($args, $identity);
        $original = $DB->get_record("grade_grades", ["id" => $entry->id], "*", MUST_EXIST);
        $cases = ["rawgrade" => 0, "finalgrade" => 0, "feedback" => "Teacher feedback",
            "information" => "Teacher note", "overridden" => time(), "excluded" => time(),
            "locked" => time(), "locktime" => time() + 3600, "exported" => time(), "hidden" => 1];
        foreach ($cases as $field => $value) {
            $DB->set_field("grade_grades", $field, $value, ["id" => $entry->id]);
            foreach (["update_preview", "update"] as $method) {
                try {
                    quiz_service::$method($args, $identity);
                    $this->fail("Grade data did not block the maximum-grade change: " . $field);
                } catch (api_exception $exception) {
                    $this->assertSame("invalid_params", $exception->machinecode);
                }
            }
            $this->assertEquals(10, $DB->get_field("quiz", "grade", ["id" => $quiz->id]));
            $DB->set_field("grade_grades", $field, $original->$field, ["id" => $entry->id]);
        }
    }

    /**
     * Ordinary settings updates retain the absence of a grade item.
     */
    public function test_ungraded_settings_update(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $creator = new \mcptool_quiz\write\create_activity();
        $quiz = $creator->execute(["courseid" => $course->id, "sectionnum" => 0,
            "name" => "Ungraded", "grade" => 0], $identity);
        $result = quiz_service::update(["cmid" => $quiz["cmid"], "name" => "New name",
            "review" => ["immediately_after" => ["attempt" => true, "generalfeedback" => true]]], $identity);
        $this->assertSame(0, $result["gradebook_item_count"]);
        $this->assertSame(0.0, $result["grade"]);
        $this->assertFalse($DB->record_exists("grade_items", ["itemmodule" => "quiz", "iteminstance" => $quiz["instanceid"]]));
    }

    /**
     * Changing completion after a settings preview invalidates that approval.
     */
    public function test_completion_change_invalidates_settings_hash(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id, "grade" => 0]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $args = ["cmid" => $quiz->cmid, "name" => "New name"];
        $plan = quiz_service::update_preview($args, $identity);
        $DB->set_field("course_modules", "completionexpected", time() + 86400, ["id" => $quiz->cmid]);
        $this->expectException(api_exception::class);
        quiz_service::update($args + ["expected_settings_sha256" => $plan["settings_sha256"]], $identity);
    }
}
