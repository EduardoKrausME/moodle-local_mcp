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
 * Manage a single overall feedback message for a quiz.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

/**
 * Manage single, grade-independent overall feedback without changing question feedback.
 */
final class quiz_feedback_service {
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
        global $DB;
        $existing = $DB->get_records("quiz_feedback", ["quizid" => $quiz->id]);
        $fs = get_file_storage();
        foreach ($existing as $feedback) {
            $fs->delete_area_files($contextid, "mod_quiz", "feedback", $feedback->id);
        }
        $DB->delete_records("quiz_feedback", ["quizid" => $quiz->id]);
        if (trim($text) !== "") {
            $DB->insert_record("quiz_feedback", (object)[
                "quizid" => $quiz->id, "feedbacktext" => $text, "feedbacktextformat" => FORMAT_HTML,
                "mingrade" => 0, "maxgrade" => (float)$quiz->grade + 1,
            ]);
        }
    }
}
