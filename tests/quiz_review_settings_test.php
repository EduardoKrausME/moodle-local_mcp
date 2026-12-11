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
 * Regression tests for quiz review settings test.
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
use mcptool_quiz\quiz_service;
use mcptool_quiz\quiz_review_service;

/**
 * Regression tests for quiz MCP operations.
 * @covers \mcptool_quiz\write\create_activity
 * @covers \mcptool_quiz\quiz_review_service
 * @covers \mcptool_quiz\quiz_service
 * @covers \mcptool_quiz\quiz_feedback_service
 * @covers \mcptool_quiz\quiz_audit_service
 */
final class quiz_review_settings_test extends advanced_testcase {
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
     * Persist independent options for all four periods and reject inconsistent configurations.
     */
    public function test_review_matrix_and_dependencies(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $review = [
            "during" => ["attempt" => true],
            "immediately_after" => ["attempt" => true, "generalfeedback" => true, "rightanswer" => false],
            "later_while_open" => ["attempt" => true, "specificfeedback" => true, "correctness" => false],
            "after_close" => ["attempt" => true, "rightanswer" => true, "overallfeedback" => true],
        ];
        $args = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Review matrix", "grade" => 0,
            "timeclose" => time() + 3600, "visible" => false, "review" => $review];
        $result = $tool->execute($args, $identity);
        $facts = quiz_audit_service::snapshot($result["cmid"], $identity)["facts"];
        foreach ($review as $period => $options) {
            foreach ($options as $field => $expected) {
                $this->assertSame($expected, $facts["quiz.review_" . $field . "_" . $period]);
            }
        }
        $invalid = [
            ["during" => ["attempt" => false]],
            ["during" => ["overallfeedback" => true]],
            ["during" => ["correctness" => true]],
            ["immediately_after" => ["attempt" => false, "generalfeedback" => true]],
        ];
        foreach ($invalid as $matrix) {
            try {
                quiz_review_service::normalize($matrix, "deferredfeedback");
                $this->fail("An invalid review matrix was accepted.");
            } catch (api_exception $exception) {
                $this->assertSame("invalid_params", $exception->machinecode);
            }
        }
    }

    /**
     * Overall feedback sanitizes executable markup and supports explicit removal.
     */
    public function test_overall_feedback_sanitization_and_removal(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $args = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Sanitized feedback",
            "grade" => 0, "visible" => false,
            "overallfeedback" => "<script>alert(1)</script><p onclick=\"alert(2)\">Feedback</p>"];
        $result = $tool->execute($args, $identity);
        $text = $DB->get_field("quiz_feedback", "feedbacktext", ["quizid" => $result["instanceid"]]);
        $this->assertStringNotContainsString("<script", strtolower($text));
        $this->assertStringNotContainsString("onclick=", strtolower($text));
        $this->assertStringContainsString("Feedback", $text);
        quiz_service::update(["cmid" => $result["cmid"], "overallfeedback" => ""], $identity);
        $this->assertFalse($DB->record_exists("quiz_feedback", ["quizid" => $result["instanceid"]]));
    }

    /**
     * An earlier settings hash must not authorize a concurrent update.
     */
    public function test_settings_hash_rejects_stale_update(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $args = ["cmid" => $module->cmid, "name" => "Old plan"];
        $preview = quiz_service::update_preview($args, $identity);
        quiz_service::update(["cmid" => $module->cmid, "name" => "Concurrent change"], $identity);
        $args["expected_settings_sha256"] = $preview["settings_sha256"];
        $this->expectException(api_exception::class);
        quiz_service::update_preview($args, $identity);
    }

    /**
     * Native percentage thresholds persist and updates retain the same range semantics.
     */
    public function test_graded_feedback_bands_round_trip(): void {
        global $DB, $CFG, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $bands = [
            ["minimum_percentage" => 80, "text" => "<p>High</p>"],
            ["minimum_percentage" => 50, "text" => "<p>Middle</p>"],
            ["minimum_percentage" => 0, "text" => "<p>Low</p>"],
        ];
        $args = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Graded feedback",
            "grade" => 10, "visible" => false, "overallfeedback_bands" => $bands];
        $preview = $tool->preview($args, $identity);
        $this->assertSame($preview, $tool->preview($args, $identity));
        $this->assertSame(["8.00000", "5.00000"], $preview["settings"]["feedbackboundaries"]);
        $this->assertSame(0, $DB->count_records("quiz", ["course" => $course->id]));
        $result = $tool->execute($args, $identity);
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $quiz = $DB->get_record("quiz", ["id" => $result["instanceid"]], "*", MUST_EXIST);
        $context = \context_module::instance($result["cmid"]);
        $this->assertStringContainsString("High", quiz_feedback_for_grade(8, $quiz, $context));
        $this->assertStringContainsString("Middle", quiz_feedback_for_grade(5, $quiz, $context));
        $this->assertStringContainsString("Low", quiz_feedback_for_grade(4.99, $quiz, $context));
        $bands[0]["minimum_percentage"] = 90;
        $change = ["cmid" => $result["cmid"], "overallfeedback_bands" => $bands];
        $plan = quiz_service::update_preview($change, $identity);
        $this->assertCount(3, $plan["before"]["overallfeedback_bands"]);
        $change["expected_settings_sha256"] = $plan["settings_sha256"];
        quiz_service::update($change, $identity);
        $this->assertStringContainsString("Middle", quiz_feedback_for_grade(8, $quiz, $context));
        $this->assertStringContainsString("High", quiz_feedback_for_grade(9, $quiz, $context));
    }

    /**
     * Reject ambiguous, unordered and unrepresentable grade boundaries before writing.
     */
    public function test_graded_feedback_bands_reject_invalid_plans(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity($USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $base = ["courseid" => $course->id, "sectionnum" => 0, "name" => "Invalid bands", "grade" => 10];
        $valid = [["minimum_percentage" => 50, "text" => "High"], ["minimum_percentage" => 0, "text" => "Low"]];
        $invalid = [
            ["grade" => 0, "overallfeedback_bands" => $valid],
            ["overallfeedback" => "Conflict", "overallfeedback_bands" => $valid],
            ["overallfeedback_bands" => [["minimum_percentage" => 100, "text" => "Invalid"]]],
            ["overallfeedback_bands" => [["minimum_percentage" => 50, "text" => "Missing zero"]]],
            ["overallfeedback_bands" => [$valid[1], $valid[0]]],
            ["grade" => 0.00001, "overallfeedback_bands" => $valid],
        ];
        foreach ($invalid as $args) {
            try {
                $tool->preview($args + $base, $identity);
                $this->fail("Invalid feedback bands were accepted.");
            } catch (api_exception $exception) {
                $this->assertSame("invalid_params", $exception->machinecode);
            }
        }
        $this->assertSame(0, $DB->count_records("quiz", ["course" => $course->id]));
    }
}
