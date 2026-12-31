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
 * Regression tests for quiz structure test.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use mcptool_quiz\quiz_compat;
use mcptool_quiz\quiz_audit_service;
use mcptool_quiz\versioned_question_usage_service;
use mcptool_quiz\quiz_service;

/**
 * Regression tests for quiz MCP operations.
 * @covers \mcptool_quiz\quiz_compat
 * @covers \mcptool_quiz\quiz_service
 * @covers \mcptool_quiz\quiz_audit_service
 * @covers \mcptool_quiz\write\add_question
 * @covers \mcptool_quiz\write\set_question_version
 * @covers \mcptool_quiz\write\set_section_shuffle
 * @covers \mcptool_quiz\versioned_question_usage_service
 */
final class quiz_structure_test extends advanced_testcase {
    /**
     * Pin a bank version and ensure adding the question does not create a grade item.
     */
    public function test_fixed_question_version_in_ungraded_quiz(): void {
        global $DB, $USER;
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
            "version" => $question["version"], "maxmark" => 2.5];
        if (!quiz_compat::supports_fixed_versions()) {
            // Older Moodle has no native immutable reference: verify the explicit rejection.
            try {
                $tool->preview($args, $identity);
                $this->fail("Unsupported fixed question version was accepted.");
            } catch (api_exception $exception) {
                $this->assertSame("invalid_params", $exception->machinecode);
                $this->assertSame(0, $DB->count_records("quiz_slots", ["quizid" => $quiz["instanceid"]]));
            }
            return;
        }
        $preview = $tool->preview($args, $identity);
        $this->assertEquals($question["questionid"], $preview["effective_questionid"]);
        $this->assertSame(2.5, $preview["maxmark"]);
        $this->assertSame(1, $preview["effective_page"]);
        $farpage = $tool->preview($args + ["page" => 999], $identity);
        $this->assertSame(2, $farpage["effective_page"]);
        $this->assertSame(1, preg_match("/^[a-f0-9]{64}$/", $preview["question_sha256"]));
        try {
            $tool->preview(array_merge($args, ["version" => $question["version"] + 1]), $identity);
            $this->fail("An incorrect question version was accepted.");
        } catch (api_exception $exception) {
            $this->assertSame("question_version_conflict", $exception->machinecode);
        }
        $args["expected_question_sha256"] = $preview["question_sha256"];
        $args["expected_layout_sha256"] = $preview["layout_sha256"];
        $DB->set_field("quiz", "questionsperpage", 2, ["id" => $quiz["instanceid"]]);
        try {
            $tool->preview($args, $identity);
            $this->fail("A changed pagination policy did not invalidate the layout.");
        } catch (api_exception $exception) {
            $this->assertSame("quiz_layout_changed", $exception->machinecode);
        }
        $args["expected_layout_sha256"] = quiz_service::layout_hash($quiz["instanceid"]);
        $result = $tool->execute($args, $identity);
        $this->assertSame(1, $result["page"]);
        $this->assertEquals($question["version"], $DB->get_field("question_references", "version", [
            "component" => "mod_quiz", "questionarea" => "slot", "itemid" => $result["slotid"],
        ]));
        $this->assertSame(2.5, $result["maxmark"]);
        $this->assertEquals(2.5, $DB->get_field("quiz_slots", "maxmark", ["id" => $result["slotid"]]));
        $facts = quiz_audit_service::snapshot($quiz["cmid"], $identity)["facts"];
        $this->assertTrue($facts["quiz.all_questions_version_pinned"]);
        $this->assertTrue($facts["quiz.all_questions_ready"]);
        $this->assertTrue($facts["quiz.all_multichoice_shuffleanswers"]);
        $this->assertSame(0, $facts["quiz.gradebook_item_count"]);
        $this->assertGreaterThan(0, $facts["quiz.sumgrades"]);
        $next = \local_mcp\question\bank_service::save([
            "categoryid" => $category["id"], "qtype" => "multichoice",
            "name" => "Revised fixed question", "questiontext" => "<p>Revised?</p>",
            "expectedversion" => $question["version"],
            "answers" => [["text" => "Correct", "fraction" => 1], ["text" => "Incorrect", "fraction" => 0]],
        ], $identity, $question["questionid"]);
        $versions = versioned_question_usage_service::versions([
            "cmid" => $quiz["cmid"], "slotid" => $result["slotid"],
        ], $identity);
        $this->assertSame("fixed", $versions["version_policy"]);
        $this->assertEquals($question["questionid"], $versions["effective_questionid"]);
        $pin = new \mcptool_quiz\write\set_question_version();
        $pinargs = ["cmid" => $quiz["cmid"], "slotid" => $result["slotid"], "version" => $next["version"],
            "expected_layout_sha256" => quiz_service::layout_hash($quiz["instanceid"])];
        $preview = $pin->preview($pinargs, $identity);
        $this->assertEquals($question["version"], $preview["before"]);
        try {
            $pin->preview($pinargs + ["expected_question_sha256" => str_repeat("0", 64)], $identity);
            $this->fail("A stale target question hash was accepted.");
        } catch (api_exception $exception) {
            $this->assertSame("question_version_conflict", $exception->machinecode);
        }
        $pinargs["expected_question_sha256"] = $preview["question_sha256"];
        $this->assertTrue($pin->execute($pinargs, $identity)["changed"]);
        $versions = versioned_question_usage_service::versions([
            "cmid" => $quiz["cmid"], "slotid" => $result["slotid"],
        ], $identity);
        $this->assertEquals($next["questionid"], $versions["effective_questionid"]);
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
     * Sections belonging to another quiz must be rejected.
     */
    public function test_reject_foreign_quiz_section(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $first = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id]);
        $second = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $layout = quiz_service::slots(["cmid" => $first->cmid], $identity);
        $other = quiz_service::slots(["cmid" => $second->cmid], $identity);
        $tool = new \mcptool_quiz\write\set_section_shuffle();
        $this->expectException(\dml_missing_record_exception::class);
        $tool->preview(["cmid" => $first->cmid, "quizsectionid" => $other["sections"][0]["quizsectionid"],
            "shufflequestions" => true, "expected_layout_sha256" => $layout["layout_sha256"]], $identity);
    }

    /**
     * Complete a real student attempt and verify feedback and structural protection.
     */
    public function test_real_attempt_feedback_and_structure_guard(): void {
        global $DB, $USER, $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, "student");
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $category = \local_mcp\question\bank_service::create_category([
            "contextid" => \context_course::instance($course->id)->id, "parentid" => 0, "name" => "Attempt questions",
        ], $identity);
        $question = \local_mcp\question\bank_service::save([
            "categoryid" => $category["id"], "qtype" => "multichoice",
            "name" => "Attempt question", "questiontext" => "<p>Question?</p>",
            "answers" => [["text" => "Correct", "fraction" => 1], ["text" => "Incorrect", "fraction" => 0]],
        ], $identity);
        $quiz = (new \mcptool_quiz\write\create_activity())->execute([
            "courseid" => $course->id, "sectionnum" => 0, "name" => "Attempt quiz", "grade" => 0,
            "overallfeedback" => "<p>Practice feedback</p>",
            "review" => ["immediately_after" => ["attempt" => true, "overallfeedback" => true]],
        ], $identity);
        $tool = new \mcptool_quiz\write\add_question();
        $args = ["cmid" => $quiz["cmid"], "questionid" => $question["questionid"], "maxmark" => 1.5];
        $preview = $tool->preview($args, $identity);
        try {
            $tool->preview($args + ["expected_question_sha256" => str_repeat("0", 64)], $identity);
            $this->fail("An obsolete question hash was accepted.");
        } catch (api_exception $exception) {
            $this->assertSame("question_version_conflict", $exception->machinecode);
        }
        $result = $tool->execute($args + ["expected_question_sha256" => $preview["question_sha256"]], $identity);
        $this->assertSame(0, $result["gradebook_item_count"]);
        $this->assertSame(1.5, $result["maxmark"]);
        $this->assertEquals(1.5, $DB->get_field("quiz_slots", "maxmark", ["id" => $result["slotid"]]));
        try {
            $tool->preview($args, $identity);
            $this->fail("Duplicate question preview was accepted.");
        } catch (api_exception $exception) {
            $this->assertSame("question_already_in_quiz", $exception->machinecode);
            $this->assertSame(1, $DB->count_records("quiz_slots", ["quizid" => $quiz["instanceid"]]));
        }
        $generator = $this->getDataGenerator()->get_plugin_generator("mod_quiz");
        $this->setUser($student);
        $attempt = $generator->create_attempt($quiz["instanceid"], $student->id);
        $generator->submit_responses($attempt->id, [], false, true);
        if (!class_exists(\mod_quiz\quiz_attempt::class)) {
            require_once($CFG->dirroot . "/mod/quiz/attemptlib.php");
        }
        $attemptclass = class_exists(\mod_quiz\quiz_attempt::class) ? \mod_quiz\quiz_attempt::class : \quiz_attempt::class;
        $attemptobj = $attemptclass::create($attempt->id);
        $record = $DB->get_record("quiz", ["id" => $quiz["instanceid"]], "*", MUST_EXIST);
        $this->assertTrue((bool)$attemptobj->get_display_options(true)->overallfeedback);
        $this->assertStringContainsString("Practice feedback",
            $attemptobj->get_overall_feedback(quiz_rescale_grade($attemptobj->get_sum_marks(), $record, false)));
        $this->setAdminUser();
        $regrade = \mcptool_quiz\regrade_service::preview([
            "cmid" => $quiz["cmid"], "attemptid" => (int)$attempt->id,
        ], $identity);
        $this->assertSame("Attempt quiz", $regrade["activityname"]);
        $this->assertSame($course->fullname, $regrade["coursename"]);
        $this->assertSame(fullname($student, true), $regrade["userfullname"]);
        $this->assertSame((int)$attempt->id, $regrade["attemptid"]);
        try {
            quiz_service::update_preview(["cmid" => $quiz["cmid"], "shuffleanswers" => true], $identity);
            $this->fail("An existing attempt did not block a pedagogical update.");
        } catch (api_exception $exception) {
            $this->assertSame("quiz_has_attempts", $exception->machinecode);
        }
        $layout = quiz_service::slots(["cmid" => $quiz["cmid"]], $identity);
        $shuffle = new \mcptool_quiz\write\set_section_shuffle();
        $this->expectException(api_exception::class);
        $shuffle->preview(["cmid" => $quiz["cmid"], "quizsectionid" => $layout["sections"][0]["quizsectionid"],
            "shufflequestions" => true, "expected_layout_sha256" => $layout["layout_sha256"]], $identity);
    }

    /**
     * A latest hidden version must not be silently substituted with an older ready version.
     */
    public function test_dynamic_reference_rejects_latest_hidden_version(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!quiz_compat::supports_fixed_versions()) {
            $this->markTestSkipped("Native question versions are unavailable.");
        }
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $category = \local_mcp\question\bank_service::create_category([
            "contextid" => \context_course::instance($course->id)->id, "parentid" => 0, "name" => "Dynamic versions",
        ], $identity);
        $data = ["categoryid" => $category["id"], "qtype" => "multichoice",
            "name" => "Versioned question", "questiontext" => "<p>Question?</p>",
            "answers" => [["text" => "A", "fraction" => 1], ["text" => "B", "fraction" => 0]]];
        $first = \local_mcp\question\bank_service::save($data, $identity);
        $data["expectedversion"] = $first["version"];
        $data["name"] = "Revised versioned question";
        $second = \local_mcp\question\bank_service::save($data, $identity, $first["questionid"]);
        $DB->set_field("question_versions", "status", "hidden", ["questionid" => $second["questionid"]]);
        $quiz = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id, "grade" => 0]);
        $tool = new \mcptool_quiz\write\add_question();
        $args = ["cmid" => $quiz->cmid, "questionid" => $first["questionid"]];
        try {
            $tool->preview($args, $identity);
            $this->fail("A hidden latest version was accepted.");
        } catch (api_exception $exception) {
            $this->assertSame("question_not_ready", $exception->machinecode);
        }
        $result = $tool->execute($args + ["version" => $first["version"]], $identity);
        $this->assertSame((int)$first["questionid"], $result["effective_questionid"]);
    }
}
