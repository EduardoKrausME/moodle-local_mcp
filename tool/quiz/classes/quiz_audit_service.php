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
 * Read-only quiz audit snapshot used by pedagogical validation.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

use local_mcp\security\authenticated_identity;

/**
 * Collect a bounded, non-identifying snapshot of quiz configuration and structure.
 *
 * This service deliberately does not read question bodies, answer keys, or student records.
 */
final class quiz_audit_service {
    /**
     * Build the facts consumed by declarative quiz audit rules.
     *
     * @param int $cmid Quiz course-module ID.
     * @param authenticated_identity $identity Authenticated MCP identity.
     * @return array Read-only quiz snapshot.
     */
    public static function snapshot(int $cmid, authenticated_identity $identity): array {
        global $CFG, $DB;

        [$quiz, $cm, , $course] = quiz_service::target(
            $cmid, $identity, "mod/quiz:manage");

        require_once($CFG->dirroot . "/mod/quiz/locallib.php");

        $slots = $DB->get_records("quiz_slots", ["quizid" => $quiz->id],
            "slot ASC", "id,slot,page,maxmark");
        $attemptcount = $DB->count_records_select("quiz_attempts",
            "quiz = :quizid AND preview = 0", ["quizid" => (int)$quiz->id]);
        $overridecount = $DB->count_records("quiz_overrides", ["quiz" => $quiz->id]);

        $facts = [
            "quiz.question_count" => count($slots),
            "quiz.sumgrades" => self::number($quiz, "sumgrades"),
            "quiz.grade" => self::number($quiz, "grade"),
            "quiz.attempts" => self::integer($quiz, "attempts"),
            "quiz.timelimit" => self::integer($quiz, "timelimit"),
            "quiz.timeopen" => self::integer($quiz, "timeopen"),
            "quiz.timeclose" => self::integer($quiz, "timeclose"),
            "quiz.questionsperpage" => self::integer($quiz, "questionsperpage"),
            "quiz.shuffleanswers" => self::boolean($quiz, "shuffleanswers"),
            "quiz.attemptonlast" => self::boolean($quiz, "attemptonlast"),
            "quiz.preferredbehaviour" => self::string($quiz, "preferredbehaviour"),
            "quiz.grademethod" => self::integer($quiz, "grademethod"),
            "quiz.navmethod" => self::string($quiz, "navmethod"),
            "quiz.overduehandling" => self::string($quiz, "overduehandling"),
            "quiz.has_attempts" => $attemptcount > 0,
            "quiz.has_overrides" => $overridecount > 0,
            "quiz.has_password" => !empty($quiz->password),
            "quiz.has_subnet_restriction" => !empty($quiz->subnet),
            "quiz.review_feedback_after_close" => self::review_enabled(
                $quiz, ["specificfeedback", "generalfeedback", "overallfeedback"], "after_close"),
            "quiz.review_answers_after_close" => self::review_enabled(
                $quiz, ["correctness", "rightanswer"], "after_close"),
            "quiz.review_answers_while_open" => self::review_enabled(
                $quiz, ["correctness", "rightanswer"], "later_while_open"),
            "quiz.review_feedback_while_open" => self::review_enabled(
                $quiz, ["specificfeedback", "generalfeedback", "overallfeedback"], "later_while_open"),
            "quiz.review_feedback_immediately_after" => self::review_enabled(
                $quiz, ["specificfeedback", "generalfeedback", "overallfeedback"], "immediately_after"),
        ];

        $facts["quiz.visible"] = (bool)$cm->visible;
        $facts["quiz.completion"] = (int)$cm->completion;
        $facts["quiz.visibleoncoursepage"] = (bool)$cm->visibleoncoursepage;
        $facts["quiz.sectionvisible"] = (bool)$cm->get_section_info()->visible;
        $facts["quiz.completion_requireview"] = (bool)$cm->completionview;
        $facts["quiz.completion_requiregrade"] = $cm->completiongradeitemnumber !== null;
        $facts["quiz.gradebook_item_count"] = $DB->count_records("grade_items", [
            "courseid" => $course->id, "itemtype" => "mod", "itemmodule" => "quiz", "iteminstance" => $quiz->id,
        ]);
        $feedback = $DB->get_records("quiz_feedback", ["quizid" => $quiz->id], "id ASC");
        $facts["quiz.overallfeedback_count"] = count($feedback);
        $facts["quiz.has_overallfeedback"] = false;
        foreach ($feedback as $entry) {
            if (trim($entry->feedbacktext) !== "") {
                $facts["quiz.has_overallfeedback"] = true;
            }
        }
        $sections = $DB->get_records("quiz_sections", ["quizid" => $quiz->id], "firstslot ASC");
        $facts["quiz.shufflequestions"] = count($sections) > 0;
        foreach ($sections as $section) {
            $facts["quiz.shufflequestions"] = $facts["quiz.shufflequestions"] && (bool)$section->shufflequestions;
        }
        $facts["quiz.all_questions_version_pinned"] = null;
        $facts["quiz.all_questions_ready"] = null;
        $facts["quiz.all_multichoice_shuffleanswers"] = null;
        if ($DB->get_manager()->table_exists("question_references")) {
            $facts["quiz.all_questions_version_pinned"] = count($slots) > 0;
            $facts["quiz.all_questions_ready"] = count($slots) > 0;
            $multichoice = [];
            foreach ($slots as $slot) {
                $reference = $DB->get_record("question_references", [
                    "usingcontextid" => \context_module::instance($cm->id)->id,
                    "component" => "mod_quiz", "questionarea" => "slot", "itemid" => $slot->id,
                ], "id,questionbankentryid,version");
                if (!$reference || $reference->version === null) {
                    $facts["quiz.all_questions_version_pinned"] = false;
                }
                if (!$reference) {
                    $facts["quiz.all_questions_ready"] = false;
                    continue;
                }
                $select = "questionbankentryid = :entry";
                $params = ["entry" => $reference->questionbankentryid];
                if ($reference->version !== null) {
                    $select .= " AND version = :version";
                    $params["version"] = $reference->version;
                } else {
                    $select .= " AND status <> :draft";
                    $params["draft"] = "draft";
                }
                $versions = $DB->get_records_select("question_versions", $select, $params,
                    "version DESC", "id,questionid,status", 0, 1);
                $version = reset($versions);
                if (!$version || $version->status !== "ready") {
                    $facts["quiz.all_questions_ready"] = false;
                    continue;
                }
                $qtype = $DB->get_field("question", "qtype", ["id" => $version->questionid]);
                if (!$qtype) {
                    $facts["quiz.all_questions_ready"] = false;
                } else if ($qtype === "multichoice") {
                    $option = $DB->get_field("qtype_multichoice_options", "shuffleanswers",
                        ["questionid" => $version->questionid]);
                    $multichoice[] = (bool)$option;
                }
            }
            if ($multichoice) {
                $facts["quiz.all_multichoice_shuffleanswers"] = !in_array(false, $multichoice, true);
            }
        }
        foreach (["during", "immediately_after", "later_while_open", "after_close"] as $period) {
            foreach (["attempt", "correctness", "maxmarks", "marks", "specificfeedback", "generalfeedback",
                    "rightanswer", "overallfeedback"] as $field) {
                $facts["quiz.review_" . $field . "_" . $period] = self::review_enabled($quiz, [$field], $period);
            }
        }

        $facts["quiz.review_question_feedback_available"] = false;
        foreach (["immediately_after", "later_while_open", "after_close"] as $period) {
            if ($period === "after_close" && !$quiz->timeclose) {
                continue;
            }
            if ($facts["quiz.review_attempt_" . $period] &&
                    ($facts["quiz.review_specificfeedback_" . $period] || $facts["quiz.review_generalfeedback_" . $period])) {
                $facts["quiz.review_question_feedback_available"] = true;
            }
        }
        ksort($facts);
        $hashpayload = [
            "cmid" => (int)$cm->id,
            "quizid" => (int)$quiz->id,
            "courseid" => (int)$course->id,
            "facts" => $facts,
            "layout_sha256" => quiz_service::layout_hash((int)$quiz->id),
        ];
        $encoded = json_encode($hashpayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            "cmid" => (int)$cm->id,
            "quizid" => (int)$quiz->id,
            "courseid" => (int)$course->id,
            "captured_at" => time(),
            "state_sha256" => hash("sha256", $encoded),
            "facts" => $facts,
            "read_only" => true,
            "layout_sha256" => $hashpayload["layout_sha256"],
            "sources" => [
                "quiz.*" => "quiz",
                "quiz.question_count" => "quiz_slots",
                "quiz.has_attempts" => "quiz_attempts (preview = 0)",
                "quiz.has_overrides" => "quiz_overrides",
                "quiz.review_*" => "quiz review bitmasks",
                "quiz.visible" => "course_modules",
                "quiz.completion" => "course_modules",
                "quiz.shufflequestions" => "quiz_sections",
                "quiz.gradebook_item_count" => "grade_items",
                "quiz.overallfeedback_count" => "quiz_feedback",
                "quiz.has_overallfeedback" => "quiz_feedback",
                "quiz.all_questions_version_pinned" => "question_references",
                "quiz.all_questions_ready" => "question_versions",
                "quiz.all_multichoice_shuffleanswers" => "qtype_multichoice_options",
            ],
        ];
    }

    /**
     * Resolve a Moodle review-period bitmask across supported Moodle generations.
     *
     * @param string $period Review period.
     * @return int|null Native mask or null when unavailable.
     */
    private static function review_mask(string $period): ?int {
        return quiz_review_service::mask($period);
    }

    /**
     * Check whether any selected review field is enabled for a given period.
     *
     * @param object $quiz Quiz record.
     * @param array $fields Review field suffixes.
     * @param string $period Review period.
     * @return bool|null True/false when the version exposes the setting; otherwise null.
     */
    private static function review_enabled($quiz, array $fields, string $period): ?bool {
        $mask = self::review_mask($period);
        if ($mask === null) {
            return null;
        }

        $available = false;
        foreach ($fields as $field) {
            $property = "review" . $field;
            if (!property_exists($quiz, $property)) {
                continue;
            }
            $available = true;
            if (((int)$quiz->{$property} & $mask) === $mask) {
                return true;
            }
        }
        return $available ? false : null;
    }

    /**
     * Read a nullable integer without PHP coercion of missing fields.
     *
     * @param object $record Moodle record.
     * @param string $field Field name.
     * @return int|null
     */
    private static function integer($record, string $field): ?int {
        return property_exists($record, $field) ? (int)$record->{$field} : null;
    }

    /**
     * Read a nullable numeric field.
     *
     * @param object $record Moodle record.
     * @param string $field Field name.
     * @return float|null
     */
    private static function number($record, string $field): ?float {
        return property_exists($record, $field) ? (float)$record->{$field} : null;
    }

    /**
     * Read a nullable boolean field.
     *
     * @param object $record Moodle record.
     * @param string $field Field name.
     * @return bool|null
     */
    private static function boolean($record, string $field): ?bool {
        return property_exists($record, $field) ? !empty($record->{$field}) : null;
    }

    /**
     * Read a nullable string field.
     *
     * @param object $record Moodle record.
     * @param string $field Field name.
     * @return string|null
     */
    private static function string($record, string $field): ?string {
        return property_exists($record, $field) ? (string)$record->{$field} : null;
    }
}
