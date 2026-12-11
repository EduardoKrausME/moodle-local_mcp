<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tests for versioned quiz validation profiles and the read-only audit engine.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use mcptool_quiz\quiz_validation_profiles;
use mcptool_quiz\quiz_validation_service;

/**
 * Validate profile resolution, declarative rule evaluation, permissions and read-only behaviour.
 *
 * @covers \mcptool_quiz\quiz_audit_service
 * @covers \mcptool_quiz\quiz_validation_profiles
 * @covers \mcptool_quiz\quiz_validation_service
 * @covers \mcptool_quiz\read\quiz_validate
 */
final class quiz_validate_test extends advanced_testcase {
    /**
     * Built-in profiles are versioned and keep policy-specific checks advisory.
     *
     * @return void
     */
    public function test_builtin_profiles_are_versioned_and_declarative(): void {
        $profiles = quiz_validation_profiles::all();
        $this->assertSame(["formative", "summative", "certification"], array_keys($profiles));
        foreach ($profiles as $profile) {
            $this->assertSame("1.0.0", $profile["version"]);
            $this->assertNotEmpty($profile["required"]);
            $this->assertNotEmpty($profile["recommendations"]);
            foreach (["required", "recommendations"] as $group) {
                foreach ($profile[$group] as $rule) {
                    $this->assertArrayHasKey("fact", $rule);
                    $this->assertArrayHasKey("operator", $rule);
                    $this->assertArrayHasKey("value", $rule);
                    $this->assertArrayHasKey("reason", $rule);
                }
            }
        }
        $this->assertSame("mod/quiz:manage", (new \mcptool_quiz\read\quiz_validate())->get_required_capability());
    }

    /**
     * A custom profile must carry its own version and at least one explicit rule.
     *
     * @return void
     */
    public function test_custom_profile_requires_version_and_rules(): void {
        try {
            quiz_validation_profiles::resolve(["profile" => "custom"]);
            $this->fail("A custom profile without a version must be rejected.");
        } catch (api_exception $exception) {
            $this->assertSame("invalid_params", $exception->machinecode);
        }

        try {
            quiz_validation_profiles::resolve([
                "profile" => "custom",
                "profile_version" => "1.0.0",
            ]);
            $this->fail("A custom profile without rules must be rejected.");
        } catch (api_exception $exception) {
            $this->assertSame("invalid_params", $exception->machinecode);
        }
    }

    /**
     * Caller rules are declarative, bounded to allowlisted facts and versioned.
     *
     * @return void
     */
    public function test_custom_profile_accepts_explicit_required_and_recommendation_rules(): void {
        $profile = quiz_validation_profiles::resolve([
            "profile" => "custom",
            "profile_version" => "2.1.0",
            "rules" => [
                "mode" => "replace",
                "required" => [[
                    "id" => "questions_present",
                    "fact" => "quiz.question_count",
                    "operator" => "greater_than",
                    "value" => 0,
                    "reason" => "A question is required by this local policy.",
                ]],
                "recommendations" => [[
                    "id" => "feedback_available",
                    "fact" => "quiz.review_feedback_after_close",
                    "operator" => "equals",
                    "value" => true,
                    "reason" => "Review the feedback configuration.",
                    "recommendation" => "Consider enabling appropriate feedback.",
                ]],
            ],
        ]);

        $this->assertSame("custom", $profile["id"]);
        $this->assertSame("2.1.0", $profile["version"]);
        $this->assertCount(1, $profile["required"]);
        $this->assertCount(1, $profile["recommendations"]);
        $this->assertSame("custom", $profile["source"]);
    }

    /**
     * Built-in profiles can be extended or replaced without imposing extra defaults.
     *
     * @return void
     */
    public function test_builtin_profile_rules_can_be_extended_or_replaced(): void {
        $extended = quiz_validation_profiles::resolve([
            "profile" => "formative",
            "rules" => [
                "mode" => "extend",
                "recommendations" => [[
                    "id" => "custom_time_limit",
                    "fact" => "quiz.timelimit",
                    "operator" => "greater_than",
                    "value" => 0,
                    "reason" => "Review the local time-limit policy.",
                ]],
            ],
        ]);
        $this->assertCount(1, $extended["required"]);
        $this->assertCount(3, $extended["recommendations"]);

        $replaced = quiz_validation_profiles::resolve([
            "profile" => "formative",
            "rules" => [
                "mode" => "replace",
                "recommendations" => [[
                    "id" => "custom_time_limit",
                    "fact" => "quiz.timelimit",
                    "operator" => "greater_than",
                    "value" => 0,
                    "reason" => "Review the local time-limit policy.",
                ]],
            ],
        ]);
        $this->assertCount(0, $replaced["required"]);
        $this->assertCount(1, $replaced["recommendations"]);
    }

    /**
     * Rule evaluation returns pass, warning, fail and not_checked with evidence.
     *
     * @return void
     */
    public function test_rule_evaluation_reports_all_statuses_and_evidence(): void {
        $profile = quiz_validation_profiles::resolve([
            "profile" => "custom",
            "profile_version" => "1.0.0",
            "rules" => [
                "mode" => "replace",
                "required" => [
                    [
                        "id" => "questions_present",
                        "fact" => "quiz.question_count",
                        "operator" => "greater_than",
                        "value" => 0,
                        "reason" => "At least one question is required.",
                    ],
                    [
                        "id" => "positive_grade",
                        "fact" => "quiz.grade",
                        "operator" => "greater_than",
                        "value" => 0,
                        "reason" => "This local policy expects a positive grade.",
                    ],
                ],
                "recommendations" => [
                    [
                        "id" => "finite_attempts",
                        "fact" => "quiz.attempts",
                        "operator" => "greater_than",
                        "value" => 0,
                        "reason" => "Review the attempt policy.",
                    ],
                    [
                        "id" => "feedback_after_close",
                        "fact" => "quiz.review_feedback_after_close",
                        "operator" => "equals",
                        "value" => true,
                        "reason" => "Review feedback availability.",
                    ],
                ],
            ],
        ]);

        $report = quiz_validation_service::evaluate([
            "cmid" => 10,
            "quizid" => 20,
            "captured_at" => 123,
            "state_sha256" => str_repeat("a", 64),
            "facts" => [
                "quiz.question_count" => 4,
                "quiz.grade" => 0.0,
                "quiz.attempts" => 0,
                "quiz.review_feedback_after_close" => null,
            ],
        ], $profile);

        $this->assertSame("fail", $report["status"]);
        $this->assertSame([
            "pass" => 1,
            "warning" => 1,
            "fail" => 1,
            "not_checked" => 1,
        ], $report["summary"]);
        $this->assertSame("quiz.question_count", $report["results"][0]["evidence"]["fact"]);
        $this->assertSame(4, $report["results"][0]["evidence"]["actual"]);
        $this->assertSame("warning", $report["results"][2]["status"]);
        $this->assertSame("not_checked", $report["results"][3]["status"]);
        $this->assertFalse($report["results"][3]["evidence"]["available"]);
        $this->assertTrue($report["read_only"]);
        $this->assertFalse($report["writes_performed"]);
    }

    /**
     * Unsupported facts, duplicate IDs and incompatible operators are rejected.
     *
     * @return void
     */
    public function test_invalid_custom_rules_are_rejected(): void {
        $invalidrules = [
            ["id" => "bad_fact", "fact" => "quiz.password", "operator" => "equals",
                "value" => true, "reason" => "Unsupported fact."],
            ["id" => "bad_numeric", "fact" => "quiz.grade", "operator" => "greater_than",
                "value" => "high", "reason" => "Wrong comparison type."],
        ];
        foreach ($invalidrules as $rule) {
            try {
                quiz_validation_profiles::resolve([
                    "profile" => "custom",
                    "profile_version" => "1.0.0",
                    "rules" => ["required" => [$rule]],
                ]);
                $this->fail("Invalid custom rule should be rejected.");
            } catch (api_exception $exception) {
                $this->assertSame("invalid_params", $exception->machinecode);
            }
        }

        $duplicate = [
            "profile" => "custom",
            "profile_version" => "1.0.0",
            "rules" => [
                "required" => [[
                    "id" => "same_rule",
                    "fact" => "quiz.question_count",
                    "operator" => "greater_than",
                    "value" => 0,
                    "reason" => "First rule.",
                ]],
                "recommendations" => [[
                    "id" => "same_rule",
                    "fact" => "quiz.timelimit",
                    "operator" => "greater_than",
                    "value" => 0,
                    "reason" => "Second rule.",
                ]],
            ],
        ];
        try {
            quiz_validation_profiles::resolve($duplicate);
            $this->fail("Duplicate rule IDs must be rejected.");
        } catch (api_exception $exception) {
            $this->assertSame("invalid_params", $exception->machinecode);
        }
    }

    /**
     * Rule value lists are bounded and cannot contain nested objects or arrays.
     *
     * @return void
     */
    public function test_custom_rule_values_are_bounded_scalars(): void {
        $invalidvalues = [
            [
                "id" => "nested_value",
                "fact" => "quiz.grade",
                "operator" => "equals",
                "value" => ["unexpected"],
                "reason" => "Equality values must be scalar.",
            ],
            [
                "id" => "empty_list",
                "fact" => "quiz.attempts",
                "operator" => "in",
                "value" => [],
                "reason" => "Membership lists cannot be empty.",
            ],
            [
                "id" => "oversized_list",
                "fact" => "quiz.attempts",
                "operator" => "in",
                "value" => array_fill(0, 101, 1),
                "reason" => "Membership lists are bounded.",
            ],
        ];
        foreach ($invalidvalues as $rule) {
            try {
                quiz_validation_profiles::resolve([
                    "profile" => "custom",
                    "profile_version" => "1.0.0",
                    "rules" => ["required" => [$rule]],
                ]);
                $this->fail("Invalid comparison values should be rejected.");
            } catch (api_exception $exception) {
                $this->assertSame("invalid_params", $exception->machinecode);
            }
        }
    }

    /**
     * An unsupported built-in profile version must not silently use a newer definition.
     *
     * @return void
     */
    public function test_unsupported_builtin_profile_version_is_rejected(): void {
        $this->expectException(api_exception::class);
        quiz_validation_profiles::resolve([
            "profile" => "formative",
            "profile_version" => "9.9.9",
        ]);
    }

    /**
     * The public tool is read-only and does not create attempts or change quiz settings.
     *
     * @return void
     */
    public function test_validate_is_read_only_and_reports_empty_quiz(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id]);
        $identity = new authenticated_identity($USER->id, "test", ["mcp:read"]);

        $beforequiz = $DB->get_record("quiz", ["id" => $module->id], "*", MUST_EXIST);
        $beforecm = $DB->get_record("course_modules", ["id" => $module->cmid],
            "id,visible,visibleoncoursepage,availability", MUST_EXIST);
        $beforeattempts = $DB->count_records("quiz_attempts", ["quiz" => $module->id]);
        $beforeoverrides = $DB->count_records("quiz_overrides", ["quiz" => $module->id]);
        $tool = new \mcptool_quiz\read\quiz_validate();
        $report = $tool->execute([
            "cmid" => $module->cmid,
            "profile" => "formative",
        ], $identity);

        $afterquiz = $DB->get_record("quiz", ["id" => $module->id], "*", MUST_EXIST);
        $aftercm = $DB->get_record("course_modules", ["id" => $module->cmid],
            "id,visible,visibleoncoursepage,availability", MUST_EXIST);
        $afterattempts = $DB->count_records("quiz_attempts", ["quiz" => $module->id]);
        $afteroverrides = $DB->count_records("quiz_overrides", ["quiz" => $module->id]);

        $this->assertEquals($beforequiz, $afterquiz);
        $this->assertEquals($beforecm, $aftercm);
        $this->assertSame($beforeattempts, $afterattempts);
        $this->assertSame($beforeoverrides, $afteroverrides);
        $this->assertSame("fail", $report["status"]);
        $this->assertSame(0, $report["snapshot"]["question_count"]);
        $this->assertTrue($report["read_only"]);
        $this->assertFalse($report["writes_performed"]);
    }

    /**
     * Students cannot inspect teacher-only quiz configuration through validation.
     *
     * @return void
     */
    public function test_student_cannot_validate_quiz(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, "student");
        $this->setUser($student);
        $identity = new authenticated_identity($student->id, "test", ["mcp:read"]);
        $tool = new \mcptool_quiz\read\quiz_validate();

        $this->expectException(api_exception::class);
        $tool->execute(["cmid" => $module->cmid, "profile" => "formative"], $identity);
    }

    /**
     * The new formative revision is opt-in and does not replace the old profile.
     */
    public function test_formative_feedback_profile_version(): void {
        $original = quiz_validation_profiles::resolve(["profile" => "formative"]);
        $updated = quiz_validation_profiles::resolve(["profile" => "formative", "profile_version" => "1.1.0"]);
        $this->assertSame("1.0.0", $original["version"]);
        $this->assertSame("1.1.0", $updated["version"]);
        $this->assertSame("quiz.review_question_feedback_available", $updated["recommendations"][0]["fact"]);
        $this->assertSame($original["required"], $updated["required"]);
    }

    /**
     * Required unknown facts must not be masked by an advisory warning.
     */
    public function test_unchecked_required_rule_has_priority_over_warning(): void {
        $profile = quiz_validation_profiles::resolve([
            "profile" => "custom", "profile_version" => "1.0.0",
            "rules" => [
                "required" => [["id" => "required_pinned", "fact" => "quiz.all_questions_version_pinned",
                    "operator" => "equals", "value" => true, "reason" => "Require fixed versions."]],
                "recommendations" => [["id" => "practice", "fact" => "quiz.attempts",
                    "operator" => "equals", "value" => 0, "reason" => "Allow practice."]],
            ],
        ]);
        $snapshot = ["cmid" => 1, "quizid" => 1, "captured_at" => 1, "state_sha256" => str_repeat("0", 64),
            "facts" => ["quiz.all_questions_version_pinned" => null, "quiz.attempts" => 1]];
        $report = \mcptool_quiz\quiz_validation_service::evaluate($snapshot, $profile);
        $this->assertSame("not_checked", $report["status"]);
        $this->assertSame(1, $report["summary"]["not_checked"]);
        $this->assertSame(1, $report["summary"]["warning"]);
        $this->assertSame($report["profile"]["rules_sha256"],
            \mcptool_quiz\quiz_validation_service::evaluate($snapshot, $profile)["profile"]["rules_sha256"]);
    }
}
