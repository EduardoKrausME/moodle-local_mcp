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
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;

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
        $this->assertCount(8, $write);
        $names = [];
        foreach (array_merge($read, $write) as $tool) {
            $names[] = $tool->get_name();
            $this->assertSame("object", $tool->get_input_schema()["type"]);
        }
        $this->assertSameSize(array_unique($names), $names);
        $this->assertContains('quiz_get_proctoring_status', $names);
        $this->assertContains('quiz_validate', $names);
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
     * Explicit review values are persisted and partial updates preserve the other periods.
     */
    public function test_review_settings_round_trip(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $result = $tool->execute(["courseid" => $course->id, "sectionnum" => 0, "name" => "Review quiz",
            "visible" => false, "grade" => 0,
            "review" => ["immediately_after" => ["attempt" => true, "generalfeedback" => true]]], $identity);
        $facts = quiz_audit_service::snapshot($result["cmid"], $identity)["facts"];
        $this->assertTrue($facts["quiz.review_attempt_immediately_after"]);
        $this->assertTrue($facts["quiz.review_generalfeedback_immediately_after"]);
        $this->assertFalse($facts["quiz.review_rightanswer_immediately_after"]);
        $args = ["cmid" => $result["cmid"], "review" => ["immediately_after" => ["generalfeedback" => false]]];
        $preview = quiz_service::update_preview($args, $identity);
        $args["expected_settings_sha256"] = $preview["settings_sha256"];
        quiz_service::update($args, $identity);
        $facts = quiz_audit_service::snapshot($result["cmid"], $identity)["facts"];
        $this->assertTrue($facts["quiz.review_attempt_immediately_after"]);
        $this->assertFalse($facts["quiz.review_generalfeedback_immediately_after"]);
        $this->assertSame(0, $facts["quiz.gradebook_item_count"]);
    }

    /**
     * Pin a bank version and ensure adding the question does not create a grade item.
     */
    public function test_fixed_question_version_in_ungraded_quiz(): void {
        global $DB, $USER;
        if (!quiz_compat::supports_fixed_versions()) {
            $this->markTestSkipped("Native slot version selection is unavailable.");
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $context = \context_course::instance($course->id);
        $category = \local_mcp\question\bank_service::create_category([
            "contextid" => $context->id, "parentid" => 0, "name" => "Fixed quiz versions",
        ], $identity);
        $question = \local_mcp\question\bank_service::save([
            "categoryid" => $category["id"], "qtype" => "multichoice",
            "name" => "Fixed question", "questiontext" => "<p>Question?</p>",
            "answers" => [["text" => "Correct", "fraction" => 1], ["text" => "Incorrect", "fraction" => 0]],
        ], $identity);
        $quiz = (new \mcptool_quiz\write\create_activity())->execute([
            "courseid" => $course->id, "sectionnum" => 0, "name" => "Fixed version quiz",
            "visible" => false, "grade" => 0,
        ], $identity);
        $tool = new \mcptool_quiz\write\add_question();
        $args = ["cmid" => $quiz["cmid"], "questionid" => $question["questionid"],
            "version" => $question["version"]];
        $preview = $tool->preview($args, $identity);
        $args["expected_layout_sha256"] = $preview["layout_sha256"];
        $result = $tool->execute($args, $identity);
        $this->assertEquals($question["version"], $DB->get_field("question_references", "version", [
            "component" => "mod_quiz", "questionarea" => "slot", "itemid" => $result["slotid"],
        ]));
        $facts = quiz_audit_service::snapshot($quiz["cmid"], $identity)["facts"];
        $this->assertTrue($facts["quiz.all_questions_version_pinned"]);
        $this->assertTrue($facts["quiz.all_questions_ready"]);
        $this->assertTrue($facts["quiz.all_multichoice_shuffleanswers"]);
        $this->assertSame(0, $facts["quiz.gradebook_item_count"]);
        $this->assertGreaterThan(0, $facts["quiz.sumgrades"]);
    }

    /**
     * A zero-grade quiz can use a single overall feedback message.
     */
    public function test_zero_grade_overall_feedback(): void {
        global $DB, $CFG, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $args = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Feedback quiz",
            "visible" => false, "grade" => 0, "overallfeedback" => "<p>Initial feedback</p>",
            "review" => ["immediately_after" => ["overallfeedback" => true]]];
        $result = $tool->execute($args, $identity);
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $quiz = $DB->get_record("quiz", ["id" => $result["instanceid"]], "*", MUST_EXIST);
        $context = \context_module::instance($result["cmid"]);
        $this->assertStringContainsString("Initial feedback", quiz_feedback_for_grade(0, $quiz, $context));
        $change = ["cmid" => $result["cmid"], "overallfeedback" => "<p>Updated feedback</p>"];
        $preview = quiz_service::update_preview($change, $identity);
        $change["expected_settings_sha256"] = $preview["settings_sha256"];
        quiz_service::update($change, $identity);
        $this->assertStringContainsString("Updated feedback", quiz_feedback_for_grade(0, $quiz, $context));
        $facts = quiz_audit_service::snapshot($result["cmid"], $identity)["facts"];
        $this->assertTrue($facts["quiz.has_overallfeedback"]);
        $this->assertSame(1, $facts["quiz.overallfeedback_count"]);
        $this->assertTrue($facts["quiz.review_overallfeedback_immediately_after"]);
        $this->assertSame(0, $facts["quiz.gradebook_item_count"]);
    }

    /**
     * A shuffle change invalidates an earlier layout snapshot.
     */
    public function test_section_shuffle_changes_layout_hash(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $layout = quiz_service::slots(["cmid" => $module->cmid], $identity);
        $tool = new \mcptool_quiz\write\set_section_shuffle();
        $args = ["cmid" => $module->cmid, "quizsectionid" => $layout["sections"][0]["quizsectionid"],
            "shufflequestions" => !$layout["sections"][0]["shufflequestions"],
            "expected_layout_sha256" => $layout["layout_sha256"]];
        $preview = $tool->preview($args, $identity);
        $this->assertSame($args["shufflequestions"], $preview["after"]);
        $result = $tool->execute($args, $identity);
        $this->assertNotSame($layout["layout_sha256"], $result["layout_sha256"]);
        $this->expectException(api_exception::class);
        $tool->preview($args, $identity);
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
}
