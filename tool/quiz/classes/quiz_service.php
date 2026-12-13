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
 * Quiz access, configuration and question structure services.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

use context_module;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp\security\untrusted_content;

/**
 * Resolve authorized quizzes and delegate structure edits to Moodle APIs.
 */
final class quiz_service {
    /**
     * Serialize MCP mutations of a quiz or creation target.
     *
     * Native UI changes do not acquire this MCP lock; optimistic hashes still protect
     * changes already visible at validation time.
     *
     * @param string $key Stable quiz or creation target.
     * @param callable $operation Mutation to perform under the lock.
     * @return array
     */
    public static function with_lock(string $key, callable $operation): array {
        $factory = \core\lock\lock_config::get_lock_factory("local_mcp");
        $lock = $factory->get_lock("quiz_" . $key, 5);
        if (!$lock) {
            throw new api_exception("quiz_layout_changed", 409, get_string("quizbusy", "mcptool_quiz"));
        }
        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array Quiz record, course module, context, course.
     */
    public static function target(int $cmid, authenticated_identity $identity, string $capability): array {
        global $DB;
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, "quiz");
        $context = context_module::instance($cm->id);
        if (!has_capability($capability, $context, $identity->userid) ||
                !get_fast_modinfo($course, $identity->userid)->get_cm($cm->id)->uservisible) {
            throw new api_exception("permission_denied", 403);
        }
        return [$DB->get_record("quiz", ["id" => $cm->instance], "*", MUST_EXIST), $cm, $context, $course];
    }

    /**
     * Restrict a particular student attempt by enrolment and separate groups.
     *
     * @return array Quiz, course module, attempt.
     */
    public static function attempt(int $cmid, int $attemptid,
            authenticated_identity $identity, string $capability): array {
        global $DB, $CFG;
        [$quiz, $cm, $context] = self::target($cmid, $identity, $capability);
        $attempt = $DB->get_record("quiz_attempts", ["id" => $attemptid,
            "quiz" => $quiz->id, "preview" => 0], "*", MUST_EXIST);
        if (!is_enrolled($context, (int)$attempt->userid, "", true)) {
            throw new api_exception("student_not_enrolled", 403);
        }
        require_once($CFG->libdir . "/grouplib.php");
        if (groups_get_activity_groupmode($cm) === SEPARATEGROUPS &&
                !has_capability("moodle/site:accessallgroups", $context, $identity->userid)) {
            $allowed = groups_get_activity_allowed_groups($cm, $identity->userid);
            $cansee = false;
            foreach (array_keys($allowed) as $groupid) {
                if (groups_is_member((int)$groupid, (int)$attempt->userid)) {
                    $cansee = true;
                    break;
                }
            }
            if (!$cansee) {
                throw new api_exception("permission_denied", 403);
            }
        }
        return [$quiz, $cm, $attempt];
    }

    /**
     * @return array Slot positions, page breaks and question metadata (no answer keys).
     */
    public static function slots(array $a, authenticated_identity $identity): array {
        global $CFG, $DB;
        [$quiz, $cm] = self::target((int)$a["cmid"], $identity, "mod/quiz:manage");
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $structure = quiz_compat::structure((int)$quiz->id);
        $items = [];
        foreach ($structure->get_slots() as $slot) {
            $items[] = ["slotid" => (int)$slot->id, "slot" => (int)$slot->slot,
                "page" => (int)$slot->page, "maxmark" => (float)$slot->maxmark,
                "questionid" => isset($slot->questionid) ? (int)$slot->questionid : null,
                "name" => isset($slot->name) ? untrusted_content::text($slot->name) : null];
        }
        $sections = [];
        foreach ($DB->get_records("quiz_sections", ["quizid" => $quiz->id], "firstslot ASC") as $section) {
            $sections[] = ["quizsectionid" => (int)$section->id, "firstslot" => (int)$section->firstslot,
                "shufflequestions" => (bool)$section->shufflequestions];
        }
        return ["cmid" => (int)$cm->id, "quizid" => (int)$quiz->id,
            "editable" => $structure->can_be_edited(), "slots" => $items, "sections" => $sections,
            "layout_sha256" => self::layout_hash($quiz->id)];
    }

    /**
     * Re-read the persisted quiz slot layout for optimistic concurrency checks.
     * An optional slot ID subset verifies the preserved prefix after an append.
     *
     * @param int $quizid Quiz instance.
     * @param array|null $slotids Original slot IDs, or null for the complete layout.
     * @return string
     */
    public static function layout_hash(int $quizid, ?array $slotids = null): string {
        global $DB;
        $versioned = $DB->get_manager()->table_exists("question_references");
        $slots = $DB->get_records("quiz_slots", ["quizid" => $quizid], "slot ASC",
            $versioned ? "id,slot,page,maxmark" : "id,slot,page,maxmark,questionid");
        if ($slotids !== null) {
            $slots = array_intersect_key($slots, array_fill_keys($slotids, true));
        }
        $parts = [];
        foreach ($slots as $slot) {
            $parts[] = [(int)$slot->id, (int)$slot->slot, (int)$slot->page,
                (float)$slot->maxmark, isset($slot->questionid) ? (int)$slot->questionid : null];
        }
        $sections = $DB->get_records("quiz_sections", ["quizid" => $quizid], "firstslot ASC",
            "id,firstslot,shufflequestions");
        $references = [];
        if ($versioned) {
            $cm = get_coursemodule_from_instance("quiz", $quizid, 0, false, MUST_EXIST);
            $context = context_module::instance($cm->id);
            foreach ($slots as $slot) {
                $ref = $DB->get_record("question_references", [
                    "usingcontextid" => $context->id, "component" => "mod_quiz",
                    "questionarea" => "slot", "itemid" => $slot->id,
                ], "id,questionbankentryid,version");
                $references[] = $ref ?: null;
                if ($ref) {
                    $select = "questionbankentryid = :entry";
                    $params = ["entry" => $ref->questionbankentryid];
                    if ($ref->version === null) {
                        $select .= " AND status <> :draft";
                        $params["draft"] = "draft";
                    } else {
                        $select .= " AND version = :version";
                        $params["version"] = $ref->version;
                    }
                    $versions = $DB->get_records_select("question_versions", $select, $params,
                        "version DESC", "id,questionid,version,status", 0, 1);
                    $references[] = array_values($versions);
                }
            }
        }
        // Pagination affects the next appended slot even when all current slots are unchanged.
        $pagination = (int)$DB->get_field("quiz", "questionsperpage", ["id" => $quizid], MUST_EXIST);
        return hash("sha256", json_encode([$parts, array_values($sections), $references, $pagination]));
    }

    /**
     * Reject stale or mismatched slot layout snapshots.
     */
    public static function verify_layout(int $quizid, string $expected): void {
        if (!hash_equals(self::layout_hash($quizid), $expected)) {
            throw new api_exception("quiz_layout_changed", 409);
        }
    }

    /**
     * @return array Current and proposed quiz metadata.
     */
    public static function update_preview(array $a, authenticated_identity $identity): array {
        [$quiz] = self::target((int)$a["cmid"], $identity, "mod/quiz:manage");
        $changes = self::update_changes($quiz, $a);
        $before = [];
        foreach (array_keys($changes) as $field) {
            $before[$field] = in_array($field, ["overallfeedback", "overallfeedback_bands"], true)
                ? quiz_feedback_service::preview((int)$quiz->id)
                : $quiz->$field;
        }
        $items = self::grade_items($quiz);
        $maximum = $changes["grade"] ?? (float)$quiz->grade;
        return ["cmid" => (int)$a["cmid"], "before" => $before, "after" => $changes,
            "gradebook" => ["existing_item_count" => count($items), "maximum_grade" => $maximum,
                "existing_items_retained" => true, "item_expected" => $maximum > 0 || count($items) > 0],
            "settings_sha256" => self::settings_hash($quiz)];
    }

    /**
     * Fetch only gradebook items associated with this quiz.
     *
     * @param object $quiz Native quiz record.
     * @return array
     */
    private static function grade_items(object $quiz): array {
        global $DB;
        return $DB->get_records("grade_items", ["courseid" => $quiz->course, "itemtype" => "mod",
            "itemmodule" => "quiz", "iteminstance" => $quiz->id], "id ASC");
    }

    /**
     * Reject synchronization with a locked grade item.
     *
     * @param array $items Target items.
     */
    private static function require_unlocked_items(array $items): void {
        foreach ($items as $item) {
            if (!empty($item->locked) || (!empty($item->locktime) && $item->locktime <= time())) {
                throw new api_exception("invalid_params", 409, get_string("quizgradeitemlocked", "mcptool_quiz"));
            }
        }
    }

    /**
     * Distinguish native empty aggregation rows from actual assessments.
     *
     * @param int $itemid Grade item ID.
     * @return bool Whether grade data or individual grading settings exist.
     */
    private static function has_grade_records(int $itemid): bool {
        global $DB;
        // The gradebook creates empty rows during aggregation, even for quizzes with no attempts.
        // Zero is a real grade, and feedback or individual settings also require preservation.
        $assessment = "rawgrade IS NOT NULL OR finalgrade IS NOT NULL OR feedback IS NOT NULL
            OR information IS NOT NULL OR overridden <> 0 OR excluded <> 0 OR locked <> 0
            OR locktime <> 0 OR exported <> 0 OR hidden <> 0 OR rawscaleid IS NOT NULL
            OR usermodified IS NOT NULL";
        if ($DB->record_exists_select("grade_grades",
                "itemid = :itemid AND ($assessment OR timecreated IS NOT NULL OR timemodified IS NOT NULL)",
                ["itemid" => $itemid])) {
            return true;
        }
        // Historical timestamps alone are normal, but previously recorded assessments still matter.
        return $DB->record_exists_select("grade_grades_history", "itemid = :itemid AND ($assessment)",
            ["itemid" => $itemid]);
    }

    /**
     * Protect existing assessments before a maximum-grade change.
     *
     * @param object $quiz Native quiz record.
     * @param float $grade New maximum.
     * @param array $a Requested changes.
     */
    private static function validate_grade_change(object $quiz, float $grade, array $a): void {
        global $DB;
        if (quiz_has_attempts($quiz->id) || $DB->record_exists("quiz_grades", ["quiz" => $quiz->id])) {
            throw new api_exception("quiz_has_attempts", 409);
        }
        $items = self::grade_items($quiz);
        self::require_unlocked_items($items);
        foreach ($items as $item) {
            if ((int)$item->itemnumber !== 0 || !empty($item->calculation) ||
                    (float)$item->gradepass > $grade || self::has_grade_records((int)$item->id)) {
                throw new api_exception("invalid_params", 409, get_string("quizgradehistory", "mcptool_quiz"));
            }
        }
        $cm = get_coursemodule_from_instance("quiz", $quiz->id, $quiz->course, false, MUST_EXIST);
        if ($grade === 0.0 && (int)$cm->completion === 2 && $cm->completiongradeitemnumber !== null) {
            throw new api_exception("invalid_params", 409, get_string("quizgradecompletion", "mcptool_quiz"));
        }
        if ($DB->record_exists("quiz_feedback", ["quizid" => $quiz->id]) &&
                !array_key_exists("overallfeedback", $a) && !array_key_exists("overallfeedback_bands", $a)) {
            throw new api_exception("invalid_params", 409, get_string("quizgradefeedback", "mcptool_quiz"));
        }
    }

    /**
     * Validate the native maximum grade precision for both creation and update.
     *
     * @param float $grade Requested maximum.
     * @return float
     */
    public static function normalize_grade(float $grade): float {
        if (!is_finite($grade) || $grade < 0 || $grade > 99999.99999 || abs(round($grade, 5) - $grade) > 1e-10) {
            throw new api_exception("invalid_params", 400, get_string("quizgradeinvalid", "mcptool_quiz"));
        }
        return round($grade, 5);
    }

    /**
     * Capture the settings relevant to a quiz update, including the persisted feedback.
     *
     * @param object $quiz Quiz record.
     * @return string
     */
    private static function settings_hash(object $quiz): string {
        global $DB;
        $feedback = $DB->get_records("quiz_feedback", ["quizid" => $quiz->id], "id ASC");
        $fields = (array)$quiz;
        ksort($fields);
        $items = self::grade_items($quiz);
        $counts = [];
        foreach ($items as $item) {
            $counts[] = $DB->count_records("grade_grades", ["itemid" => $item->id]);
        }
        $cm = get_coursemodule_from_instance("quiz", $quiz->id, $quiz->course, false, MUST_EXIST);
        $completion = $DB->get_record("course_modules", ["id" => $cm->id],
            "id,completion,completionview,completiongradeitemnumber,completionexpected", MUST_EXIST);
        return hash("sha256", json_encode([
            $fields, array_values($feedback), self::layout_hash((int)$quiz->id), array_values($items), $counts,
            $completion,
        ]));
    }

    /**
     * Compute and validate the same effective changes for preview and execution.
     *
     * @param object $quiz Existing quiz.
     * @param array $a Requested changes.
     * @return array
     */
    private static function update_changes(object $quiz, array $a): array {
        global $CFG;
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        if (isset($a["expected_settings_sha256"]) &&
                !hash_equals(self::settings_hash($quiz), $a["expected_settings_sha256"])) {
            throw new api_exception("quiz_layout_changed", 409);
        }
        $changes = [];
        foreach (["name", "intro", "timeopen", "timeclose", "timelimit", "attempts"] as $field) {
            if (array_key_exists($field, $a)) {
                $changes[$field] = $field === "name" ? trim(clean_param($a[$field], PARAM_TEXT))
                    : ($field === "intro" ? clean_text($a[$field], FORMAT_HTML) : (int)$a[$field]);
            }
        }
        if (array_key_exists("grade", $a)) {
            $grade = self::normalize_grade((float)$a["grade"]);
            if ($grade !== (float)$quiz->grade) {
                self::validate_grade_change($quiz, $grade, $a);
            }
            $changes["grade"] = $grade;
        }
        if (array_intersect(["preferredbehaviour", "shuffleanswers", "review", "overallfeedback",
                "overallfeedback_bands"], array_keys($a))) {
            if (quiz_has_attempts($quiz->id)) {
                throw new api_exception("quiz_has_attempts", 409);
            }
            if (array_key_exists("preferredbehaviour", $a)) {
                $changes["preferredbehaviour"] = $a["preferredbehaviour"];
            }
            if (array_key_exists("shuffleanswers", $a)) {
                $changes["shuffleanswers"] = (int)$a["shuffleanswers"];
            }
            if (array_key_exists("overallfeedback_bands", $a)) {
                if (array_key_exists("overallfeedback", $a)) {
                    throw new api_exception("invalid_params", 400, get_string("quizfeedbackconflict", "mcptool_quiz"));
                }
                $changes["overallfeedback_bands"] = quiz_feedback_service::normalize_bands(
                    $a["overallfeedback_bands"], $changes["grade"] ?? (float)$quiz->grade);
            } else if (array_key_exists("overallfeedback", $a)) {
                $changes["overallfeedback"] = clean_text($a["overallfeedback"], FORMAT_HTML);
            }
            if (array_key_exists("review", $a) || array_key_exists("preferredbehaviour", $a)) {
                $review = quiz_review_service::normalize($a["review"] ?? [],
                    $changes["preferredbehaviour"] ?? $quiz->preferredbehaviour, $quiz);
                $changes += quiz_review_service::masks($review);
            }
        }
        if (!$changes) {
            throw new api_exception("no_quiz_changes", 400);
        }
        if (isset($changes["name"]) && ($changes["name"] === "" || \core_text::strlen($changes["name"]) > 255)) {
            throw new api_exception("invalid_params", 400);
        }
        if (isset($changes["overallfeedback"]) && trim($changes["overallfeedback"]) !== "") {
            quiz_feedback_service::validate_single_grade($changes["grade"] ?? (float)$quiz->grade);
        }
        $open = (int)($changes["timeopen"] ?? $quiz->timeopen);
        $close = (int)($changes["timeclose"] ?? $quiz->timeclose);
        if ($open && $close && $close <= $open) {
            throw new api_exception("invalid_quiz_dates", 400);
        }
        if (array_intersect(["reviewmarks", "reviewmaxmarks", "timeclose", "name"], array_keys($changes))) {
            self::require_unlocked_items(self::grade_items($quiz));
        }
        return $changes;
    }

    /**
     * Update selected settings, preserving unrelated quiz and module configuration.
     *
     * @param array $a Requested changes.
     * @param authenticated_identity $identity Acting user.
     * @return array Updated fields.
     */
    public static function update(array $a, authenticated_identity $identity): array {
        return self::with_lock("cm_" . (int)$a["cmid"], function() use ($a, $identity): array {
            return self::update_locked($a, $identity);
        });
    }

    /**
     * Apply the validated operation under the MCP quiz lock.
     *
     * @param array $a Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    private static function update_locked(array $a, authenticated_identity $identity): array {
        global $DB, $CFG;
        [$quiz, $cm, $context] = self::target((int)$a["cmid"], $identity, "mod/quiz:manage");
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        require_once($CFG->dirroot . "/mod/quiz/lib.php");
        $changes = self::update_changes($quiz, $a);
        $changed = array_keys($changes);
        $record = (object)(["id" => $quiz->id, "timemodified" => time()] + $changes);
        unset($record->overallfeedback, $record->overallfeedback_bands, $record->grade);
        $beforeitems = self::grade_items($quiz);
        $gradechanged = isset($changes["grade"]) && $changes["grade"] !== (float)$quiz->grade;
        if (array_key_exists("intro", $changes)) {
            $record->introformat = FORMAT_HTML;
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->update_record("quiz", $record);
            if ($gradechanged) {
                // Avoid rescaling feedback ranges that were explicitly selected for replacement.
                if (array_key_exists("overallfeedback", $changes) || array_key_exists("overallfeedback_bands", $changes)) {
                    quiz_feedback_service::replace_bands((int)$quiz->id, (int)$context->id, []);
                }
                quiz_compat::set_maximum_grade((int)$quiz->id, $changes["grade"]);
            }
            $updated = $DB->get_record("quiz", ["id" => $quiz->id], "*", MUST_EXIST);
            if (array_key_exists("overallfeedback_bands", $changes)) {
                quiz_feedback_service::replace_bands((int)$updated->id, (int)$context->id, $changes["overallfeedback_bands"]);
            } else if (array_key_exists("overallfeedback", $changes)) {
                quiz_feedback_service::replace($updated, $context->id, $changes["overallfeedback"]);
            }
            quiz_update_events($updated);
            if (array_intersect($changed, ["timeopen", "timeclose", "timelimit"])) {
                quiz_update_open_attempts(["quizid" => $quiz->id]);
            }
            if (array_intersect($changed, ["reviewmarks", "reviewmaxmarks", "timeclose", "name"]) &&
                    quiz_grade_item_update($updated) !== GRADE_UPDATE_OK) {
                throw new api_exception("invalid_params", 409, get_string("quizgradeupdatefailed", "mcptool_quiz"));
            }
            $items = self::grade_items($updated);
            if ((float)$updated->grade !== ($changes["grade"] ?? (float)$quiz->grade) ||
                    array_diff_key($beforeitems, $items) ||
                    ((float)$updated->grade === 0.0 && !$beforeitems && $items)) {
                throw new api_exception("invalid_params", 409, get_string("quizgradeupdatefailed", "mcptool_quiz"));
            }
            if ($gradechanged) {
                require_once($CFG->libdir . "/gradelib.php");
                $primary = array_filter($items, function($item) {
                    return (int)$item->itemnumber === 0;
                });
                if ((float)$updated->grade > 0 && count($primary) !== 1) {
                    throw new api_exception("invalid_params", 409, get_string("quizgradeupdatefailed", "mcptool_quiz"));
                }
                foreach ($primary as $item) {
                    $type = (float)$updated->grade > 0 ? GRADE_TYPE_VALUE : GRADE_TYPE_NONE;
                    if ((int)$item->gradetype !== $type ||
                            ($type === GRADE_TYPE_VALUE && (float)$item->grademax !== (float)$updated->grade)) {
                        throw new api_exception("invalid_params", 409, get_string("quizgradeupdatefailed", "mcptool_quiz"));
                    }
                }
            }
            quiz_delete_previews($updated);
            rebuild_course_cache($cm->course, true);
            \core\event\course_module_updated::create_from_cm($cm)->trigger();
            $result = ["updated" => true, "cmid" => (int)$cm->id, "fields" => $changed,
                "grade" => (float)$updated->grade, "gradebook_item_count" => count($items),
                "settings_sha256" => self::settings_hash($updated)];
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }

    /**
     * @return array Question removed via the quiz structure API.
     */
    public static function remove(array $a, authenticated_identity $identity): array {
        return self::with_lock("cm_" . (int)$a["cmid"], function() use ($a, $identity): array {
            return self::remove_locked($a, $identity);
        });
    }

    /**
     * Apply the validated operation under the MCP quiz lock.
     *
     * @param array $a Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    private static function remove_locked(array $a, authenticated_identity $identity): array {
        global $DB, $CFG;
        [$quiz] = self::target((int)$a["cmid"], $identity, "mod/quiz:manage");
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $structure = quiz_compat::structure((int)$quiz->id);
        $structure->check_can_be_edited();
        self::verify_layout((int)$quiz->id, (string)$a["expected_layout_sha256"]);
        $slotid = (int)$a["slotid"];
        $slot = $DB->get_record("quiz_slots", ["id" => $slotid, "quizid" => $quiz->id], "*", MUST_EXIST);
        $structure->remove_slot((int)$slot->slot);
        quiz_compat::recompute_sumgrades((int)$quiz->id);
        return ["removed" => true, "cmid" => (int)$a["cmid"], "slotid" => $slotid];
    }

    /**
     * @return array Move one slot relative to another within a validated page.
     */
    public static function reorder(array $a, authenticated_identity $identity): array {
        return self::with_lock("cm_" . (int)$a["cmid"], function() use ($a, $identity): array {
            return self::reorder_locked($a, $identity);
        });
    }

    /**
     * Apply the validated operation under the MCP quiz lock.
     *
     * @param array $a Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    private static function reorder_locked(array $a, authenticated_identity $identity): array {
        global $DB, $CFG;
        [$quiz] = self::target((int)$a["cmid"], $identity, "mod/quiz:manage");
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $structure = quiz_compat::structure((int)$quiz->id);
        $structure->check_can_be_edited();
        self::verify_layout((int)$quiz->id, (string)$a["expected_layout_sha256"]);
        $slotid = (int)$a["slotid"];
        $after = (int)($a["after_slotid"] ?? 0);
        $DB->get_record("quiz_slots", ["id" => $slotid, "quizid" => $quiz->id], "*", MUST_EXIST);
        if ($after) {
            $DB->get_record("quiz_slots", ["id" => $after, "quizid" => $quiz->id], "*", MUST_EXIST);
        }
        $structure->move_slot($slotid, $after, (int)$a["page"]);
        return ["moved" => true, "cmid" => (int)$a["cmid"], "slotid" => $slotid,
            "after_slotid" => $after, "page" => (int)$a["page"]];
    }
}
