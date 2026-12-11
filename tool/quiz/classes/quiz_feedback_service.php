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
 * Manage overall quiz feedback messages and graded ranges.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

use local_mcp\exception\api_exception;

/**
 * Manage overall feedback without changing question feedback.
 */
final class quiz_feedback_service {
    /**
     * Optional graded feedback bands, separate from the legacy single message.
     *
     * @return array
     */
    public static function bands_schema(): array {
        return ["type" => "array", "minItems" => 1, "maxItems" => 20, "items" => [
            "type" => "object", "additionalProperties" => false,
            "required" => ["minimum_percentage", "text"],
            "properties" => [
                "minimum_percentage" => ["type" => "number", "minimum" => 0, "exclusiveMaximum" => 100],
                "text" => ["type" => "string", "minLength" => 1, "maxLength" => 30000],
            ],
        ], "description" => "Descending grade thresholds in percent, ending at zero; requires a positive grade."];
    }

    /**
     * Resolve percentage thresholds to the native five-decimal grade ranges.
     *
     * @param array $bands Requested feedback bands.
     * @param float $grade Maximum quiz grade.
     * @return array
     */
    public static function normalize_bands(array $bands, float $grade): array {
        $grade = round($grade, 5);
        if (!is_finite($grade) || $grade <= 0 || $grade > 99998.99999 || !$bands || count($bands) > 20) {
            throw new api_exception("invalid_params", 400, get_string("quizfeedbackbandsinvalid", "mcptool_quiz"));
        }
        $upper = $grade + 1;
        $previous = 100;
        $rows = [];
        foreach ($bands as $band) {
            $band = (array)$band;
            $percent = $band["minimum_percentage"] ?? null;
            $text = $band["text"] ?? null;
            if ((!is_int($percent) && !is_float($percent)) || !is_finite((float)$percent) ||
                    $percent < 0 || $percent >= $previous || !is_string($text) || trim($text) === "") {
                throw new api_exception("invalid_params", 400, get_string("quizfeedbackbandsinvalid", "mcptool_quiz"));
            }
            $minimum = round($grade * $percent / 100, 5);
            if (($percent > 0 && ($minimum <= 0 || $minimum >= $grade)) || $minimum >= $upper) {
                throw new api_exception("invalid_params", 400, get_string("quizfeedbackbandsinvalid", "mcptool_quiz"));
            }
            $rows[] = ["mingrade" => $minimum, "maxgrade" => $upper, "text" => clean_text($text, FORMAT_HTML)];
            $upper = $minimum;
            $previous = $percent;
        }
        if ((float)$previous !== 0.0) {
            throw new api_exception("invalid_params", 400, get_string("quizfeedbackbandsinvalid", "mcptool_quiz"));
        }
        return $rows;
    }

    /**
     * Fill native form editor values for graded feedback.
     *
     * @param object $info Native module form data.
     * @param array $rows Validated feedback ranges.
     */
    public static function configure_bands(object $info, array $rows): void {
        global $CFG;
        require_once($CFG->libdir . "/filelib.php");
        $info->feedbacktext = [];
        $info->feedbackboundaries = [];
        foreach ($rows as $row) {
            $itemid = property_exists($info, "coursemodule") ? file_get_unused_draft_itemid() : 0;
            $info->feedbacktext[] = ["text" => $row["text"], "format" => FORMAT_HTML, "itemid" => $itemid];
            if ($row["mingrade"] > 0) {
                $info->feedbackboundaries[] = number_format($row["mingrade"], 5, ".", "");
            }
        }
    }

    /**
     * A single feedback band uses grade plus one as its exclusive upper boundary.
     *
     * @param float $grade Maximum grade.
     */
    public static function validate_single_grade(float $grade): void {
        if ($grade > 99998.99999) {
            throw new api_exception("invalid_params", 400, get_string("quizgradeinvalid", "mcptool_quiz"));
        }
    }

    /**
     * Build the native feedback editor data for a new quiz.
     *
     * @param object $info Module form data.
     * @param string $text Requested HTML.
     */
    public static function configure(object $info, string $text): void {
        global $CFG;
        require_once($CFG->libdir . "/filelib.php");
        $itemid = property_exists($info, "coursemodule") ? file_get_unused_draft_itemid() : 0;
        $info->feedbacktext = [["text" => clean_text($text, FORMAT_HTML), "format" => FORMAT_HTML, "itemid" => $itemid]];
        $info->feedbackboundaries = [];
    }

    /**
     * Return the current overall feedback bands for an authorized settings preview.
     *
     * @param int $quizid Native quiz ID.
     * @return array
     */
    public static function preview(int $quizid): array {
        global $DB;
        $rows = [];
        foreach ($DB->get_records("quiz_feedback", ["quizid" => $quizid], "mingrade DESC, id ASC") as $feedback) {
            $rows[] = ["mingrade" => (float)$feedback->mingrade, "maxgrade" => (float)$feedback->maxgrade,
                "text" => clean_text($feedback->feedbacktext, (int)$feedback->feedbacktextformat)];
        }
        return $rows;
    }

    /**
     * Replace feedback bands explicitly with a single message.
     *
     * The core quiz form uses a single range from zero to grade plus one.
     * This operation is called inside the quiz settings transaction, after authorization
     * and attempt checks. No unrelated access-rule or completion settings are modified.
     *
     * @param object $quiz Native quiz record.
     * @param int $contextid Module context ID.
     * @param string $text Sanitized HTML.
     */
    public static function replace(object $quiz, int $contextid, string $text): void {
        $rows = trim($text) === "" ? [] : [
            ["mingrade" => 0, "maxgrade" => (float)$quiz->grade + 1, "text" => $text],
        ];
        self::replace_bands((int)$quiz->id, $contextid, $rows);
    }

    /**
     * Replace feedback ranges inside the caller's settings transaction.
     *
     * @param int $quizid Quiz instance ID.
     * @param int $contextid Module context ID.
     * @param array $rows Validated and sanitized ranges.
     */
    public static function replace_bands(int $quizid, int $contextid, array $rows): void {
        global $DB;
        $existing = $DB->get_records("quiz_feedback", ["quizid" => $quizid]);
        $fs = get_file_storage();
        foreach ($existing as $feedback) {
            $fs->delete_area_files($contextid, "mod_quiz", "feedback", $feedback->id);
        }
        $DB->delete_records("quiz_feedback", ["quizid" => $quizid]);
        foreach ($rows as $row) {
            $DB->insert_record("quiz_feedback", (object)[
                "quizid" => $quizid, "feedbacktext" => $row["text"], "feedbacktextformat" => FORMAT_HTML,
                "mingrade" => $row["mingrade"], "maxgrade" => $row["maxgrade"],
            ]);
        }
    }
}
