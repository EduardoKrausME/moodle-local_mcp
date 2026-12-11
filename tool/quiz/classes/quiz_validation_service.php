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
 * Evaluate declarative quiz validation rules against a read-only audit snapshot.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

/**
 * Pure rule evaluator. It never accesses Moodle records or changes Moodle state.
 */
final class quiz_validation_service {
    /** Available result states. */
    private const STATUSES = ["pass", "warning", "fail", "not_checked"];

    /**
     * Evaluate a resolved profile against a quiz audit snapshot.
     *
     * @param array $snapshot Read-only audit snapshot.
     * @param array $profile Resolved versioned profile.
     * @return array Validation report.
     */
    public static function evaluate(array $snapshot, array $profile): array {
        $facts = (array)($snapshot["facts"] ?? []);
        $results = [];
        $summary = array_fill_keys(self::STATUSES, 0);
        $requiredunchecked = false;

        foreach (["required", "recommendations"] as $group) {
            foreach ($profile[$group] as $rule) {
                $hasfact = array_key_exists($rule["fact"], $facts);
                $actual = $hasfact ? $facts[$rule["fact"]] : null;
                $matches = $hasfact && $actual !== null
                    ? self::compare($actual, $rule["operator"], $rule["value"]) : null;

                if ($matches === null) {
                    $status = "not_checked";
                } else if ($matches) {
                    $status = "pass";
                } else {
                    $status = $group === "required" ? "fail" : "warning";
                }

                $summary[$status]++;
                if ($group === "required" && $status === "not_checked") {
                    $requiredunchecked = true;
                }
                $result = [
                    "id" => $rule["id"],
                    "category" => $group,
                    "status" => $status,
                    "reason" => $rule["reason"],
                    "justification" => get_string("validation_result_" . $status, "mcptool_quiz"),
                    "evidence" => [
                        "fact" => $rule["fact"],
                        "source" => self::source_for_fact($rule["fact"]),
                        "operator" => $rule["operator"],
                        "expected" => $rule["value"],
                        "actual" => $actual,
                        "available" => $hasfact && $actual !== null,
                    ],
                ];
                if (isset($rule["recommendation"]) && $rule["recommendation"] !== "") {
                    $result["recommendation"] = $rule["recommendation"];
                }
                $results[] = $result;
            }
        }

        $status = "pass";
        if ($summary["fail"] > 0) {
            $status = "fail";
        } else if ($requiredunchecked) {
            $status = "not_checked";
        } else if ($summary["warning"] > 0) {
            $status = "warning";
        } else if ($summary["not_checked"] > 0) {
            $status = "not_checked";
        }

        // Bind the report to the actual declarative rule set, not only its version label.
        $profilehash = \local_mcp\security\confirmation_service::args_hash([
            "id" => $profile["id"], "version" => $profile["version"],
            "required" => $profile["required"], "recommendations" => $profile["recommendations"],
        ]);
        return [
            "tool" => "quiz_validate",
            "cmid" => (int)$snapshot["cmid"],
            "quizid" => (int)$snapshot["quizid"],
            "profile" => [
                "id" => $profile["id"],
                "version" => $profile["version"],
                "title" => $profile["title"],
                "description" => $profile["description"],
                "source" => $profile["source"],
                "rules_sha256" => $profilehash,
            ],
            "status" => $status,
            "summary" => $summary,
            "results" => $results,
            "snapshot" => [
                "state_sha256" => $snapshot["state_sha256"],
                "captured_at" => (int)$snapshot["captured_at"],
                "question_count" => (int)($facts["quiz.question_count"] ?? 0),
            ],
            "read_only" => true,
            "writes_performed" => false,
        ];
    }

    /**
     * Compare values without PHP's loose type juggling.
     *
     * @param mixed $actual Observed fact.
     * @param string $operator Comparison operator.
     * @param mixed $expected Rule value.
     * @return bool|null Null means that the values cannot be safely compared.
     */
    private static function compare($actual, string $operator, $expected): ?bool {
        if (in_array($operator, ["greater_than", "greater_than_or_equal",
                "less_than", "less_than_or_equal"], true)) {
            if ((!is_int($actual) && !is_float($actual)) || is_bool($actual) ||
                    (!is_int($expected) && !is_float($expected)) || is_bool($expected)) {
                return null;
            }
            switch ($operator) {
                case "greater_than":
                    return $actual > $expected;
                case "greater_than_or_equal":
                    return $actual >= $expected;
                case "less_than":
                    return $actual < $expected;
                case "less_than_or_equal":
                    return $actual <= $expected;
            }
        }

        if ($operator === "equals") {
            return self::same_value($actual, $expected);
        }
        if ($operator === "not_equals") {
            return !self::same_value($actual, $expected);
        }
        if (in_array($operator, ["in", "not_in"], true)) {
            if (!is_array($expected) || array_values($expected) !== $expected) {
                return null;
            }
            $found = false;
            foreach ($expected as $candidate) {
                if (self::same_value($actual, $candidate)) {
                    $found = true;
                    break;
                }
            }
            return $operator === "in" ? $found : !$found;
        }
        return null;
    }

    /**
     * Compare scalar values while allowing integer/float equivalence only.
     *
     * @param mixed $left First value.
     * @param mixed $right Second value.
     * @return bool
     */
    private static function same_value($left, $right): bool {
        if ((is_int($left) || is_float($left)) && !is_bool($left) &&
                (is_int($right) || is_float($right)) && !is_bool($right)) {
            return (float)$left === (float)$right;
        }
        return $left === $right;
    }

    /**
     * Identify the native source of one audited fact.
     *
     * @param string $fact Fact identifier.
     * @return string
     */
    private static function source_for_fact(string $fact): string {
        if ($fact === "quiz.question_count") {
            return "quiz_slots";
        }
        if ($fact === "quiz.has_attempts") {
            return "quiz_attempts";
        }
        if ($fact === "quiz.has_overrides") {
            return "quiz_overrides";
        }
        if (strpos($fact, "quiz.review_") === 0) {
            return "quiz review option bitmasks";
        }
        $sources = [
            "quiz.visible" => "course_modules",
            "quiz.completion" => "course_modules",
            "quiz.visibleoncoursepage" => "course_modules",
            "quiz.sectionvisible" => "course_sections",
            "quiz.completion_requireview" => "course_modules",
            "quiz.completion_requiregrade" => "course_modules",
            "quiz.shufflequestions" => "quiz_sections",
            "quiz.gradebook_item_count" => "grade_items",
            "quiz.overallfeedback_count" => "quiz_feedback",
            "quiz.has_overallfeedback" => "quiz_feedback",
            "quiz.all_questions_version_pinned" => "question_references",
            "quiz.all_questions_ready" => "question_versions",
            "quiz.all_multichoice_shuffleanswers" => "qtype_multichoice_options",
        ];
        return $sources[$fact] ?? "quiz";
    }
}
