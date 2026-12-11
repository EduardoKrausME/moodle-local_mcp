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
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;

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
}
