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
 * Versioned declarative pedagogical validation profiles.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

use local_mcp\exception\api_exception;

/**
 * Resolve built-in and caller-defined validation profiles.
 *
 * Built-in requirements are limited to structural readiness. Pedagogical policies are
 * recommendations unless an institution explicitly supplies a required custom rule.
 */
final class quiz_validation_profiles {
    /** Current version of the bundled profile definitions. */
    public const VERSION = "1.0.0";

    /** Facts that custom rules may inspect. No arbitrary paths or PHP expressions are accepted. */
    private const FACTS = [
        "quiz.question_count",
        "quiz.sumgrades",
        "quiz.grade",
        "quiz.attempts",
        "quiz.timelimit",
        "quiz.timeopen",
        "quiz.timeclose",
        "quiz.questionsperpage",
        "quiz.shuffleanswers",
        "quiz.attemptonlast",
        "quiz.preferredbehaviour",
        "quiz.grademethod",
        "quiz.navmethod",
        "quiz.overduehandling",
        "quiz.has_attempts",
        "quiz.has_overrides",
        "quiz.has_password",
        "quiz.has_subnet_restriction",
        "quiz.review_feedback_after_close",
        "quiz.review_answers_after_close",
        "quiz.review_answers_while_open",
        "quiz.review_feedback_while_open",
        "quiz.review_feedback_immediately_after",
        "quiz.visible",
        "quiz.completion",
        "quiz.visibleoncoursepage",
        "quiz.sectionvisible",
        "quiz.completion_requireview",
        "quiz.completion_requiregrade",
        "quiz.review_question_feedback_available",
        "quiz.gradebook_item_count",
        "quiz.overallfeedback_count",
        "quiz.has_overallfeedback",
        "quiz.shufflequestions",
        "quiz.all_questions_version_pinned",
        "quiz.all_questions_ready",
        "quiz.all_multichoice_shuffleanswers",
        "quiz.review_attempt_during",
        "quiz.review_correctness_during",
        "quiz.review_maxmarks_during",
        "quiz.review_marks_during",
        "quiz.review_specificfeedback_during",
        "quiz.review_generalfeedback_during",
        "quiz.review_rightanswer_during",
        "quiz.review_overallfeedback_during",
        "quiz.review_attempt_immediately_after",
        "quiz.review_correctness_immediately_after",
        "quiz.review_maxmarks_immediately_after",
        "quiz.review_marks_immediately_after",
        "quiz.review_specificfeedback_immediately_after",
        "quiz.review_generalfeedback_immediately_after",
        "quiz.review_rightanswer_immediately_after",
        "quiz.review_overallfeedback_immediately_after",
        "quiz.review_attempt_later_while_open",
        "quiz.review_correctness_later_while_open",
        "quiz.review_maxmarks_later_while_open",
        "quiz.review_marks_later_while_open",
        "quiz.review_specificfeedback_later_while_open",
        "quiz.review_generalfeedback_later_while_open",
        "quiz.review_rightanswer_later_while_open",
        "quiz.review_overallfeedback_later_while_open",
        "quiz.review_attempt_after_close",
        "quiz.review_correctness_after_close",
        "quiz.review_maxmarks_after_close",
        "quiz.review_marks_after_close",
        "quiz.review_specificfeedback_after_close",
        "quiz.review_generalfeedback_after_close",
        "quiz.review_rightanswer_after_close",
        "quiz.review_overallfeedback_after_close",
    ];

    /** Supported comparison operators. */
    private const OPERATORS = [
        "equals",
        "not_equals",
        "greater_than",
        "greater_than_or_equal",
        "less_than",
        "less_than_or_equal",
        "in",
        "not_in",
    ];

    /**
     * Return all built-in profile definitions.
     *
     * @return array
     */
    public static function all(): array {
        $required = [[
            "id" => "questions_present",
            "fact" => "quiz.question_count",
            "operator" => "greater_than",
            "value" => 0,
            "reason" => get_string("validation_rule_questions_present_reason", "mcptool_quiz"),
            "recommendation" => get_string("validation_rule_questions_present_recommendation", "mcptool_quiz"),
        ]];

        return [
            "formative" => [
                "id" => "formative",
                "version" => self::VERSION,
                "title" => get_string("validation_profile_formative", "mcptool_quiz"),
                "description" => get_string("validation_profile_formative_description", "mcptool_quiz"),
                "source" => "builtin",
                "required" => $required,
                "recommendations" => [
                    [
                        "id" => "feedback_after_close",
                        "fact" => "quiz.review_feedback_after_close",
                        "operator" => "equals",
                        "value" => true,
                        "reason" => get_string("validation_rule_feedback_after_close_reason", "mcptool_quiz"),
                        "recommendation" => get_string("validation_rule_feedback_after_close_recommendation", "mcptool_quiz"),
                    ],
                    [
                        "id" => "practice_attempts",
                        "fact" => "quiz.attempts",
                        "operator" => "not_equals",
                        "value" => 1,
                        "reason" => get_string("validation_rule_practice_attempts_reason", "mcptool_quiz"),
                        "recommendation" => get_string("validation_rule_practice_attempts_recommendation", "mcptool_quiz"),
                    ],
                ],
            ],
            "summative" => [
                "id" => "summative",
                "version" => self::VERSION,
                "title" => get_string("validation_profile_summative", "mcptool_quiz"),
                "description" => get_string("validation_profile_summative_description", "mcptool_quiz"),
                "source" => "builtin",
                "required" => $required,
                "recommendations" => [
                    [
                        "id" => "positive_grade",
                        "fact" => "quiz.grade",
                        "operator" => "greater_than",
                        "value" => 0,
                        "reason" => get_string("validation_rule_positive_grade_reason", "mcptool_quiz"),
                        "recommendation" => get_string("validation_rule_positive_grade_recommendation", "mcptool_quiz"),
                    ],
                    [
                        "id" => "finite_attempts",
                        "fact" => "quiz.attempts",
                        "operator" => "greater_than",
                        "value" => 0,
                        "reason" => get_string("validation_rule_finite_attempts_reason", "mcptool_quiz"),
                        "recommendation" => get_string("validation_rule_finite_attempts_recommendation", "mcptool_quiz"),
                    ],
                ],
            ],
            "certification" => [
                "id" => "certification",
                "version" => self::VERSION,
                "title" => get_string("validation_profile_certification", "mcptool_quiz"),
                "description" => get_string("validation_profile_certification_description", "mcptool_quiz"),
                "source" => "builtin",
                "required" => $required,
                "recommendations" => [
                    [
                        "id" => "positive_grade",
                        "fact" => "quiz.grade",
                        "operator" => "greater_than",
                        "value" => 0,
                        "reason" => get_string("validation_rule_positive_grade_reason", "mcptool_quiz"),
                        "recommendation" => get_string("validation_rule_positive_grade_recommendation", "mcptool_quiz"),
                    ],
                    [
                        "id" => "finite_attempts",
                        "fact" => "quiz.attempts",
                        "operator" => "greater_than",
                        "value" => 0,
                        "reason" => get_string("validation_rule_finite_attempts_reason", "mcptool_quiz"),
                        "recommendation" => get_string("validation_rule_finite_attempts_recommendation", "mcptool_quiz"),
                    ],
                    [
                        "id" => "time_limit",
                        "fact" => "quiz.timelimit",
                        "operator" => "greater_than",
                        "value" => 0,
                        "reason" => get_string("validation_rule_time_limit_reason", "mcptool_quiz"),
                        "recommendation" => get_string("validation_rule_time_limit_recommendation", "mcptool_quiz"),
                    ],
                    [
                        "id" => "answers_hidden_while_open",
                        "fact" => "quiz.review_answers_while_open",
                        "operator" => "equals",
                        "value" => false,
                        "reason" => get_string("validation_rule_answers_hidden_while_open_reason", "mcptool_quiz"),
                        "recommendation" => get_string("validation_rule_answers_hidden_while_open_recommendation", "mcptool_quiz"),
                    ],
                ],
            ],
        ];
    }

    /**
     * Return the fixed allowlist of facts exposed to custom rules.
     *
     * @return array
     */
    public static function allowed_facts(): array {
        return self::FACTS;
    }

    /**
     * Return the fixed allowlist of comparison operators.
     *
     * @return array
     */
    public static function allowed_operators(): array {
        return self::OPERATORS;
    }

    /**
     * Resolve and validate one versioned profile, including optional rule overrides.
     *
     * @param array $arguments Tool arguments.
     * @return array Canonical profile.
     */
    public static function resolve(array $arguments): array {
        $id = (string)($arguments["profile"] ?? "");
        $requestedversion = (string)($arguments["profile_version"] ?? "");
        $builtin = self::all();

        if ($id === "custom") {
            if ($requestedversion === "" || !preg_match("/^\d+\.\d+\.\d+$/", $requestedversion)) {
                throw new api_exception("invalid_params", 400,
                    "A custom profile requires a semantic profile_version such as 1.0.0.");
            }
            $profile = [
                "id" => "custom",
                "version" => $requestedversion,
                "title" => get_string("validation_profile_custom", "mcptool_quiz"),
                "description" => get_string("validation_profile_custom_description", "mcptool_quiz"),
                "source" => "custom",
                "required" => [],
                "recommendations" => [],
            ];
        } else {
            if (!isset($builtin[$id])) {
                throw new api_exception("invalid_params", 400, "Unknown quiz validation profile.");
            }
            $profile = $builtin[$id];
            // Keep the original default and allow opt-in to the corrected formative recommendation.
            if ($id === "formative" && $requestedversion === "1.1.0") {
                $profile["version"] = "1.1.0";
                $profile["recommendations"][0] = [
                    "id" => "question_feedback_available",
                    "fact" => "quiz.review_question_feedback_available",
                    "operator" => "equals",
                    "value" => true,
                    "reason" => get_string("validation_rule_question_feedback_available_reason", "mcptool_quiz"),
                    "recommendation" => get_string("validation_rule_question_feedback_available_recommendation", "mcptool_quiz"),
                ];
            }
            if ($requestedversion !== "" && $requestedversion !== $profile["version"]) {
                throw new api_exception("invalid_params", 400,
                    "The requested built-in profile version is not available.",
                    ["profile" => $id, "requested_version" => $requestedversion,
                        "supported_version" => $profile["version"]]);
            }
        }

        if (isset($arguments["rules"])) {
            $configuration = self::as_array($arguments["rules"]);
            $mode = (string)($configuration["mode"] ?? "extend");
            if (!in_array($mode, ["extend", "replace"], true)) {
                throw new api_exception("invalid_params", 400, "Unsupported validation rules mode.");
            }
            if ($mode === "replace") {
                $profile["required"] = [];
                $profile["recommendations"] = [];
            }
            foreach (["required", "recommendations"] as $group) {
                if (!isset($configuration[$group])) {
                    continue;
                }
                if (!is_array($configuration[$group])) {
                    throw new api_exception("invalid_params", 400, "Validation rule groups must be arrays.");
                }
                foreach ($configuration[$group] as $rule) {
                    $profile[$group][] = self::validate_rule(self::as_array($rule));
                }
            }
        }

        if ($id === "custom" && !$profile["required"] && !$profile["recommendations"]) {
            throw new api_exception("invalid_params", 400,
                "A custom profile must define at least one required rule or recommendation.");
        }

        $seen = [];
        foreach (["required", "recommendations"] as $group) {
            foreach ($profile[$group] as $rule) {
                if (isset($seen[$rule["id"]])) {
                    throw new api_exception("invalid_params", 400,
                        "Validation rule IDs must be unique across both groups.");
                }
                $seen[$rule["id"]] = true;
            }
        }

        return $profile;
    }

    /**
     * Validate one declarative rule without evaluating arbitrary expressions.
     *
     * @param array $rule Rule definition.
     * @return array Canonical rule.
     */
    private static function validate_rule(array $rule): array {
        $id = (string)($rule["id"] ?? "");
        $fact = (string)($rule["fact"] ?? "");
        $operator = (string)($rule["operator"] ?? "");
        if (!preg_match("/^[a-z][a-z0-9_]{1,63}$/", $id)) {
            throw new api_exception("invalid_params", 400, "Validation rule IDs must be stable lowercase identifiers.");
        }
        if (!in_array($fact, self::FACTS, true)) {
            throw new api_exception("invalid_params", 400, "The validation rule references an unsupported fact.");
        }
        if (!in_array($operator, self::OPERATORS, true)) {
            throw new api_exception("invalid_params", 400, "The validation rule uses an unsupported operator.");
        }
        if (!array_key_exists("value", $rule)) {
            throw new api_exception("invalid_params", 400, "Each validation rule requires a comparison value.");
        }
        $value = $rule["value"];
        if (in_array($operator, ["greater_than", "greater_than_or_equal",
                "less_than", "less_than_or_equal"], true) &&
                (!is_int($value) && !is_float($value) || is_bool($value))) {
            throw new api_exception("invalid_params", 400, "Numeric comparison operators require a numeric value.");
        }
        if (in_array($operator, ["in", "not_in"], true)) {
            if (!is_array($value) || array_values($value) !== $value ||
                    !$value || count($value) > 100) {
                throw new api_exception("invalid_params", 400,
                    "The in and not_in operators require a non-empty JSON array of up to 100 values.");
            }
            foreach ($value as $candidate) {
                if (!is_scalar($candidate) && $candidate !== null) {
                    throw new api_exception("invalid_params", 400,
                        "The in and not_in operators accept only scalar values.");
                }
            }
        } else if (!is_scalar($value) && $value !== null) {
            throw new api_exception("invalid_params", 400,
                "Equality rules accept only scalar or null comparison values.");
        }
        $reason = trim((string)($rule["reason"] ?? ""));
        if ($reason === "" || strlen($reason) > 500) {
            throw new api_exception("invalid_params", 400, "Each rule requires a reason of up to 500 characters.");
        }
        $canonical = [
            "id" => $id,
            "fact" => $fact,
            "operator" => $operator,
            "value" => $value,
            "reason" => $reason,
        ];
        if (isset($rule["recommendation"])) {
            $recommendation = trim((string)$rule["recommendation"]);
            if (strlen($recommendation) > 500) {
                throw new api_exception("invalid_params", 400, "Rule recommendations may contain up to 500 characters.");
            }
            $canonical["recommendation"] = $recommendation;
        }
        return $canonical;
    }

    /**
     * Normalize JSON objects supplied by MCP clients.
     *
     * @param mixed $value JSON object or array.
     * @return array
     */
    private static function as_array($value): array {
        if (is_array($value)) {
            return $value;
        }
        if ($value instanceof \stdClass) {
            return (array)$value;
        }
        return [];
    }
}
