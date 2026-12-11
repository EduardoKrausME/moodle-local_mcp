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
 * Attach an existing question bank question to a quiz.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz\write;

use coding_exception;
use context;
use context_module;
use dml_exception;
use local_mcp\exception\api_exception;
use local_mcp\question\bank_service;
use local_mcp\security\input_guard;
use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\base_tool;
use mcptool_quiz\quiz_compat;

/**
 * Attach a bank question by ID and recalculate quiz totals.
 */
final class add_question extends base_tool {
    /**
     * get_name
     *
     * @return string
     */
    public function get_name(): string {
        return 'quiz_add_question';
    }

    /**
     * get_title
     *
     * @return string
     */
    public function get_title(): string {
        return 'Quiz: add bank question';
    }

    /**
     * get_description
     *
     * @return string
     */
    public function get_description(): string {
        return 'Add an existing ready question from the question bank to a quiz, checking question-use permissions.';
    }

    /**
     * get_required_capability
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'mod/quiz:manage';
    }

    /**
     * get_input_schema
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'questionid' => ['type' => 'integer', 'minimum' => 1],
            'page' => ['type' => 'integer', 'minimum' => 0],
            "version" => ["type" => "integer", "minimum" => 1,
                "description" => "Pin the supplied question ID to this exact bank version."],
            "expected_layout_sha256" => ["type" => "string", "pattern" => "^[a-f0-9]{64}$"],
            "expected_question_sha256" => ["type" => "string", "pattern" => "^[a-f0-9]{64}$"],
        ], ['cmid', 'questionid']);
    }

    /**
     * resolve_context
     *
     * @param array $a
     * @return context
     */
    public function resolve_context(array $a): context {
        return input_guard::module((int)$a["cmid"], "quiz");
    }

    /**
     * Verify that the quiz can be changed and the question is ready and usable.
     *
     * @param array $a Tool arguments.
     * @return array Course module, quiz record and question ID.
     */
    private function validate_target(array $a, authenticated_identity $identity): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $context = $this->resolve_context($a);
        $cm = get_coursemodule_from_id("quiz", (int)$context->instanceid, 0, false, MUST_EXIST);
        $quiz = input_guard::record("quiz", (int)$cm->instance, "quiz_not_found");
        if (!has_capability("mod/quiz:manage", $context, $identity->userid)) {
            throw new api_exception("permission_denied", 403);
        }
        $quiz->cmid = $cm->id;
        if (quiz_has_attempts($quiz->id)) {
            throw new api_exception("quiz_has_attempts", 409);
        }
        $questionid = (int)$a["questionid"];
        input_guard::record("question", $questionid, "question_not_found");
        $question = bank_service::row($questionid);
        if ($question->status !== "ready") {
            throw new api_exception("question_not_ready", 400);
        }
        quiz_require_question_use($questionid);
        if ($this->already_attached((int)$quiz->id, $question)) {
            throw new api_exception("question_already_in_quiz", 409);
        }
        if (isset($a["version"])) {
            if (!quiz_compat::supports_fixed_versions()) {
                throw new api_exception("invalid_params", 400, get_string("quizversionunsupported", "mcptool_quiz"));
            }
            if ((int)$question->version !== (int)$a["version"]) {
                throw new api_exception("question_version_conflict", 409);
            }
        }
        if (isset($a["expected_layout_sha256"])) {
            \mcptool_quiz\quiz_service::verify_layout((int)$quiz->id, $a["expected_layout_sha256"]);
        }
        $effective = $question;
        if (!isset($a["version"]) && $DB->get_manager()->table_exists("question_versions")) {
            $versions = $DB->get_records("question_versions", [
                "questionbankentryid" => $question->questionbankentryid, "status" => "ready",
            ], "version DESC", "id,questionid", 0, 1);
            $version = reset($versions);
            if ($version) {
                $effective = bank_service::row((int)$version->questionid);
                quiz_require_question_use((int)$effective->id);
            }
        }
        $questionhash = $this->question_hash($question, $effective);
        if (isset($a["expected_question_sha256"]) && !hash_equals($questionhash, $a["expected_question_sha256"])) {
            throw new api_exception("question_version_conflict", 409);
        }
        return [$cm, $quiz, $questionid, $effective, $questionhash];
    }

    /**
     * Apply the same duplicate rule as native quiz_add_quiz_question in preview.
     *
     * @param int $quizid Native quiz ID.
     * @param object $question Question bank record.
     * @return bool
     */
    private function already_attached(int $quizid, object $question): bool {
        global $DB;
        if (!$DB->get_manager()->table_exists("question_references")) {
            return $DB->record_exists("quiz_slots", ["quizid" => $quizid, "questionid" => $question->id]);
        }
        return $DB->record_exists_sql(
            "SELECT s.id FROM {quiz_slots} s
               JOIN {question_references} r ON r.itemid = s.id
              WHERE s.quizid = :quizid AND r.component = :component
                AND r.questionarea = :area AND r.questionbankentryid = :entryid",
            ["quizid" => $quizid, "component" => "mod_quiz", "area" => "slot",
                "entryid" => $question->questionbankentryid]);
    }

    /**
     * Hash selected and effective question records and answer state without exposing answer keys.
     *
     * @param object $requested Selected question.
     * @param object $effective Effective question version.
     * @return string
     */
    private function question_hash(object $requested, object $effective): string {
        global $DB;
        $records = [];
        foreach ([$requested, $effective] as $question) {
            $row = (array)$question;
            ksort($row);
            $answers = $DB->get_records("question_answers", ["question" => $question->id], "id ASC");
            $options = $question->qtype === "multichoice"
                ? $DB->get_record("qtype_multichoice_options", ["questionid" => $question->id]) : null;
            $records[] = [$row, array_values($answers), $options];
        }
        return hash("sha256", json_encode($records, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Validate real question bank and quiz state before issuing a confirmation token.
     *
     * @param array $a Tool arguments.
     * @param authenticated_identity $identity Authenticated user.
     * @return array
     */
    public function supports_dry_run(): bool {
        return true;
    }

    /**
     * Preview the selected question and version policy.
     *
     * @param array $a Tool arguments.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function preview(array $a, authenticated_identity $identity): array {
        [$cm, $quiz, $questionid, $effective, $questionhash] = $this->validate_target($a, $identity);
        return ["operation" => $this->get_name(), "cmid" => (int)$cm->id,
            "quizid" => (int)$quiz->id, "questionid" => $questionid,
            "page" => (int)($a["page"] ?? 0), "pinned_version" => $a["version"] ?? null,
            "effective_questionid" => (int)$effective->id, "effective_version" => (int)$effective->version,
            "question_sha256" => $questionhash,
            "layout_sha256" => \mcptool_quiz\quiz_service::layout_hash((int)$quiz->id)];
    }

    /**
     * Add a validated bank question and recalculate quiz grades.
     *
     * @param array $a Tool arguments.
     * @param authenticated_identity $identity Authenticated user.
     * @return array
     */
    public function execute(array $a, authenticated_identity $identity): array {
        return \mcptool_quiz\quiz_service::with_lock("cm_" . (int)$a["cmid"],
            function() use ($a, $identity): array {
                return $this->execute_locked($a, $identity);
            });
    }

    /**
     * Revalidate and execute under the MCP quiz lock.
     *
     * @param array $a Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    private function execute_locked(array $a, authenticated_identity $identity): array {

        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            [$cm, $quiz, $questionid] = $this->validate_target($a, $identity);
            $gradeparams = ["courseid" => $cm->course, "itemtype" => "mod",
                "itemmodule" => "quiz", "iteminstance" => $quiz->id];
            $beforegradeitems = $DB->count_records("grade_items", $gradeparams);
            $before = $DB->get_fieldset_select("quiz_slots", "id", "quizid = ?", [$quiz->id]);
            $added = quiz_add_quiz_question($questionid, $quiz, (int)($a["page"] ?? 0));
            if ($added === false) {
                throw new api_exception("question_already_in_quiz", 409);
            }
            $after = $DB->get_fieldset_select("quiz_slots", "id", "quizid = ?", [$quiz->id]);
            $newslots = array_values(array_diff($after, $before));
            if (count($newslots) !== 1) {
                throw new api_exception("quiz_layout_changed", 409);
            }
            $slotid = (int)$newslots[0];
            if (isset($a["version"])) {
                $question = bank_service::row($questionid);
                $reference = $DB->get_record("question_references", [
                    "usingcontextid" => $this->resolve_context($a)->id, "component" => "mod_quiz",
                    "questionarea" => "slot", "itemid" => $slotid,
                ], "*", MUST_EXIST);
                if ((int)$reference->questionbankentryid !== (int)$question->questionbankentryid) {
                    throw new api_exception("quiz_layout_changed", 409);
                }
                quiz_compat::pin_version((int)$quiz->id, $slotid, (int)$a["version"]);
            }
            quiz_compat::recompute_sumgrades((int)$quiz->id);
            $gradeitems = $DB->count_records("grade_items", $gradeparams);
            if ((float)$quiz->grade === 0.0 && $beforegradeitems === 0 && $gradeitems !== 0) {
                throw new api_exception("invalid_params", 409, get_string("quizunexpectedgradeitem", "mcptool_quiz"));
            }
            $transaction->allow_commit();
            return ["cmid" => (int)$cm->id, "quizid" => (int)$quiz->id,
                "questionid" => $questionid, "slotid" => $slotid,
                "pinned_version" => $a["version"] ?? null, "added" => true,
                "gradebook_item_count" => $gradeitems];
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }
}
