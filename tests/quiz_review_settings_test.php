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
            "review" => ["immediately_after" => ["attempt" => true, "generalfeedback" => true, "rightanswer" => false]],
        ], $identity);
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

    /**
     * Set the same initial site review mask for all fields supported by this Moodle version.
     *
     * @param int $mask Review mask.
     * @return void
     */
    private function set_review_defaults(int $mask): void {
        global $DB;
        $columns = $DB->get_columns("quiz");
        foreach (["attempt", "correctness", "maxmarks", "marks", "specificfeedback",
                "generalfeedback", "rightanswer", "overallfeedback"] as $field) {
            if (isset($columns["review" . $field])) {
                set_config("review" . $field, $mask, "quiz");
            }
        }
    }

    /**
     * Compare the actual quiz review columns with the native mask of the approved plan.
     *
     * @param int $quizid Quiz ID.
     * @param array $review Approved review matrix.
     * @return void
     */
    private function assert_review_persisted(int $quizid, array $review): void {
        global $DB;
        $record = $DB->get_record("quiz", ["id" => $quizid], "*", MUST_EXIST);
        foreach (quiz_review_service::masks($review) as $property => $mask) {
            $this->assertSame($mask, (int)$record->$property, $property);
        }
    }

    /**
     * A teacher's minimal creation request inherits the site review defaults, not zero masks.
     *
     * @return void
     */
    public function test_omitted_review_inherits_defaults_after_confirmation(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $all = quiz_review_service::mask("during") | quiz_review_service::mask("immediately_after") |
            quiz_review_service::mask("later_while_open") | quiz_review_service::mask("after_close");
        $this->set_review_defaults($all);
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $course->id, "editingteacher");
        $this->setUser($teacher);
        $identity = new authenticated_identity((int)$teacher->id, "test", ["mcp:write"]);
        $server = new \local_mcp\protocol\mcp_server("write");
        $call = new \ReflectionMethod(\local_mcp\protocol\mcp_server::class, "call_tool");
        if (PHP_VERSION_ID < 80100) {
            $call->setAccessible(true);
        }
        $args = ["courseid" => (int)$course->id, "sectionnum" => 0, "name" => "Inherited review"];
        $token = "test-review-defaults";
        $pending = $call->invoke($server, "quiz_create_activity", $args, [], $identity, $token);
        $this->assertTrue($pending["confirmation_required"]);
        $this->assertFalse($DB->record_exists("quiz", ["course" => $course->id]));
        $review = $pending["preview"]["settings"]["review"];
        foreach (["immediately_after", "later_while_open", "after_close"] as $period) {
            foreach ($review[$period] as $field => $enabled) {
                $this->assertTrue($enabled, $period . "." . $field);
            }
        }
        $this->assertTrue($review["during"]["attempt"]);
        foreach (["correctness", "marks", "specificfeedback", "generalfeedback", "rightanswer", "overallfeedback"] as $field) {
            $this->assertFalse($review["during"][$field], $field);
        }
        if (isset($review["during"]["maxmarks"])) {
            $this->assertTrue($review["during"]["maxmarks"]);
        }
        $result = $call->invoke($server, "quiz_create_activity",
            $args + ["confirmation_token" => $pending["confirmation_token"]], [], $identity, $token);
        $this->assert_review_persisted($result["instanceid"], $review);
        $quiz = $DB->get_record("quiz", ["id" => $result["instanceid"]], "*", MUST_EXIST);
        $this->assertSame($all, (int)$quiz->reviewattempt);
        $this->assertSame($all & ~quiz_review_service::mask("during"), (int)$quiz->reviewmarks);
    }

    /**
     * Explicit overrides merge with heterogeneous site defaults, including zero masks.
     *
     * @return void
     */
    public function test_partial_review_merges_defaults_and_respects_dependencies(): void {
        global $DB, $CFG, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity((int)$USER->id, "test", ["mcp:write"]);
        $immediate = quiz_review_service::mask("immediately_after");
        $open = quiz_review_service::mask("later_while_open");
        $closed = quiz_review_service::mask("after_close");
        $this->set_review_defaults($immediate | $open | $closed);
        set_config("reviewcorrectness", 0, "quiz");
        set_config("reviewspecificfeedback", $open, "quiz");
        set_config("reviewoverallfeedback", $closed, "quiz");
        $tool = new \mcptool_quiz\write\create_activity();
        $base = ["courseid" => (int)$course->id, "sectionnum" => 0, "name" => "Partial review"];
        $default = $tool->preview($base, $identity)["settings"]["review"];
        $this->assertSame($default, $tool->preview($base + ["review" => []], $identity)["settings"]["review"]);
        $this->assertFalse($default["immediately_after"]["correctness"]);
        $this->assertTrue($default["immediately_after"]["marks"]);
        $this->assertFalse($default["immediately_after"]["specificfeedback"]);
        $this->assertTrue($default["later_while_open"]["specificfeedback"]);
        $this->assertTrue($default["after_close"]["overallfeedback"]);

        $args = $base + ["review" => [
            "immediately_after" => ["attempt" => false],
            "later_while_open" => ["generalfeedback" => false],
            "after_close" => ["rightanswer" => false],
        ]];
        if (isset($DB->get_columns("quiz")["reviewmaxmarks"])) {
            $args["review"]["after_close"]["maxmarks"] = false;
        }
        $preview = $tool->preview($args, $identity);
        $review = $preview["settings"]["review"];
        $this->assertFalse($review["immediately_after"]["attempt"]);
        foreach (["correctness", "specificfeedback", "generalfeedback", "rightanswer"] as $field) {
            $this->assertFalse($review["immediately_after"][$field]);
        }
        $this->assertTrue($review["immediately_after"]["marks"]);
        $this->assertFalse($review["later_while_open"]["generalfeedback"]);
        $this->assertTrue($review["later_while_open"]["specificfeedback"]);
        $this->assertFalse($review["after_close"]["rightanswer"]);
        $this->assertTrue($review["after_close"]["overallfeedback"]);
        if (isset($review["after_close"]["maxmarks"])) {
            $this->assertFalse($review["after_close"]["maxmarks"]);
            $this->assertFalse($review["after_close"]["marks"]);
        }
        $result = $tool->execute($args + ["expected_plan_sha256" => $preview["plan_sha256"]], $identity);
        $this->assert_review_persisted($result["instanceid"], $review);

        // Editing one field later must not replace the stored matrix with changed site defaults.
        $this->set_review_defaults(0);
        quiz_service::update(["cmid" => $result["cmid"],
            "review" => ["later_while_open" => ["specificfeedback" => false]]], $identity);
        $review["later_while_open"]["specificfeedback"] = false;
        $this->assert_review_persisted($result["instanceid"], $review);
    }

    /**
     * A site can deliberately disable all reviews without a fallback enabling them.
     *
     * @return void
     */
    public function test_zero_review_defaults_are_preserved(): void {
        global $CFG, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $this->set_review_defaults(0);
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity((int)$USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\create_activity();
        $args = ["courseid" => (int)$course->id, "sectionnum" => 0, "name" => "Disabled reviews"];
        $preview = $tool->preview($args, $identity);
        $review = $preview["settings"]["review"];
        foreach ($review as $period => $options) {
            foreach ($options as $field => $enabled) {
                $this->assertSame($period === "during" && $field === "attempt", $enabled);
            }
        }
        $result = $tool->execute($args, $identity);
        $this->assert_review_persisted($result["instanceid"], $review);
    }

    /**
     * A changed site review default invalidates a previously approved creation plan.
     *
     * @return void
     */
    public function test_review_default_change_invalidates_confirmation(): void {
        global $DB, $CFG, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $this->set_review_defaults(0);
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity((int)$USER->id, "test", ["mcp:write"]);
        $server = new \local_mcp\protocol\mcp_server("write");
        $call = new \ReflectionMethod(\local_mcp\protocol\mcp_server::class, "call_tool");
        if (PHP_VERSION_ID < 80100) {
            $call->setAccessible(true);
        }
        $args = ["courseid" => (int)$course->id, "sectionnum" => 0, "name" => "Stale review defaults"];
        $token = "test-stale-review-defaults";
        $pending = $call->invoke($server, "quiz_create_activity", $args, [], $identity, $token);
        set_config("reviewattempt", quiz_review_service::mask("immediately_after"), "quiz");
        try {
            $call->invoke($server, "quiz_create_activity",
                $args + ["confirmation_token" => $pending["confirmation_token"]], [], $identity, $token);
            $this->fail("Approval with obsolete review defaults was accepted.");
        } catch (api_exception $exception) {
            $this->assertSame("confirmation_expired", $exception->machinecode);
            $this->assertSame("arguments_mismatch", $exception->details["reason"]);
            $this->assertFalse($DB->record_exists("quiz", ["course" => $course->id]));
        }
    }
}
