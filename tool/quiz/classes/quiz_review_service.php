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
 * Normalize and validate quiz review settings.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

use local_mcp\exception\api_exception;

/**
 * Translate review settings into native quiz form fields and persisted masks.
 */
final class quiz_review_service {
    /** Native form suffixes. */
    private const PERIODS = ["during" => "during", "immediately_after" => "immediately",
        "later_while_open" => "open", "after_close" => "closed"];

    /** Supported options, including maximum marks on newer Moodle versions. */
    private const FIELDS = ["attempt", "correctness", "maxmarks", "marks", "specificfeedback",
        "generalfeedback", "rightanswer", "overallfeedback"];

    /**
     * Return the structured input contract.
     *
     * @return array
     */
    public static function schema(): array {
        $fields = [];
        foreach (self::FIELDS as $field) {
            $fields[$field] = ["type" => "boolean"];
        }
        $periods = [];
        foreach (array_keys(self::PERIODS) as $period) {
            $periods[$period] = ["type" => "object", "properties" => $fields, "additionalProperties" => false];
        }
        return ["type" => "object", "properties" => $periods, "additionalProperties" => false];
    }

    /**
     * Resolve review masks in supported Moodle generations.
     *
     * @param string $period Period identifier.
     * @return int|null
     */
    public static function mask(string $period): ?int {
        $constants = ["during" => "DURING", "immediately_after" => "IMMEDIATELY_AFTER",
            "later_while_open" => "LATER_WHILE_OPEN", "after_close" => "AFTER_CLOSE"];
        foreach (["\\mod_quiz\\question\\display_options", "\\mod_quiz_display_options"] as $class) {
            if (isset($constants[$period]) && defined($class . "::" . $constants[$period])) {
                return (int)constant($class . "::" . $constants[$period]);
            }
        }
        return null;
    }

    /**
     * Normalize a partial or initial review matrix without changing the database.
     *
     * @param array|object $input Requested review values.
     * @param string $behaviour Effective question behaviour.
     * @param object|null $existing Existing quiz record for partial updates.
     * @return array
     */
    public static function normalize($input, string $behaviour, ?object $existing = null): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $columns = $DB->get_columns("quiz");
        // The native quiz form initializes its review checkboxes from the site's quiz configuration.
        // For updates, the stored quiz is the baseline instead, even when site defaults have changed.
        $defaults = $existing ?? get_config("quiz");
        $review = [];
        $input = (array)$input;
        foreach (array_keys(self::PERIODS) as $period) {
            $requested = (array)($input[$period] ?? []);
            $mask = self::mask($period);
            if ($mask === null) {
                throw new api_exception("invalid_params", 400, get_string("quizreviewunsupported", "mcptool_quiz"));
            }
            foreach (self::FIELDS as $field) {
                $property = "review" . $field;
                if (!isset($columns[$property])) {
                    if (array_key_exists($field, $requested)) {
                        throw new api_exception("invalid_params", 400, get_string("quizreviewoptionunsupported", "mcptool_quiz", $field));
                    }
                    continue;
                }
                $review[$period][$field] = array_key_exists($field, $requested) ? (bool)$requested[$field]
                    : (((int)($defaults->$property ?? 0) & $mask) !== 0);
            }
        }
        foreach ($review as $period => $options) {
            $requested = (array)($input[$period] ?? []);
            if (!empty($options["marks"]) && array_key_exists("maxmarks", $options) && !$options["maxmarks"]) {
                if (!empty($requested["marks"]) && !array_key_exists("maxmarks", $requested)) {
                    $review[$period]["maxmarks"] = true;
                } else if (empty($requested["marks"]) && ($existing === null ||
                        (array_key_exists("maxmarks", $requested) && !$requested["maxmarks"]))) {
                    // The native form disables marks when maximum marks are disabled.
                    $review[$period]["marks"] = false;
                } else {
                    throw new api_exception("invalid_params", 400, get_string("quizreviewmarksrequiremax", "mcptool_quiz"));
                }
            }
            if ($period !== "during" && empty($options["attempt"])) {
                foreach (["correctness", "specificfeedback", "generalfeedback", "rightanswer"] as $field) {
                    if (!empty($requested[$field])) {
                        throw new api_exception("invalid_params", 400, get_string("quizreviewrequiresattempt", "mcptool_quiz"));
                    }
                    if ($existing === null || (array_key_exists("attempt", $requested) && !$requested["attempt"])) {
                        $review[$period][$field] = false;
                    }
                }
            }
        }
        $during = (array)($input["during"] ?? []);
        if (array_key_exists("attempt", $during) && !$review["during"]["attempt"]) {
            throw new api_exception("invalid_params", 400, get_string("quizreviewattemptrequired", "mcptool_quiz"));
        }
        $review["during"]["attempt"] = true;
        if (!empty($review["during"]["overallfeedback"])) {
            if ($existing !== null || !empty($during["overallfeedback"])) {
                throw new api_exception("invalid_params", 400, get_string("quizreviewoverallfeedbackduring", "mcptool_quiz"));
            }
            // Overall feedback is always disabled during the attempt in the native form.
            $review["during"]["overallfeedback"] = false;
        }
        if ($behaviour === "deferredfeedback") {
            foreach (["correctness", "marks", "specificfeedback", "generalfeedback", "rightanswer"] as $field) {
                if (!empty($review["during"][$field])) {
                    if ($existing !== null || !empty($during[$field])) {
                        throw new api_exception("invalid_params", 400, get_string("quizreviewdeferredduring", "mcptool_quiz"));
                    }
                    // Inherited checkboxes disabled by the effective question behaviour are not submitted.
                    $review["during"][$field] = false;
                }
            }
        }
        return $review;
    }

    /**
     * Populate the form fields consumed by quiz_process_options.
     *
     * @param object $info Native module form data.
     * @param array $review Normalized matrix.
     */
    public static function apply_to_form(object $info, array $review): void {
        foreach ($review as $period => $options) {
            foreach ($options as $field => $enabled) {
                $property = $field . self::PERIODS[$period];
                $info->$property = (int)$enabled;
            }
        }
    }

    /**
     * Convert a normalized matrix using the native quiz form converter.
     *
     * @param array $review Normalized matrix.
     * @return array
     */
    public static function masks(array $review): array {
        global $CFG;
        require_once($CFG->dirroot . "/mod/quiz/lib.php");
        $form = new \stdClass();
        self::apply_to_form($form, $review);
        $masks = [];
        foreach (array_keys($review["during"]) as $field) {
            $masks["review" . $field] = quiz_review_option_form_to_db($form, $field);
        }
        return $masks;
    }
}
