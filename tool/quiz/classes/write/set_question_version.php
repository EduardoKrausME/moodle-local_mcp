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
 * Pin a quiz slot to an explicit question bank version.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz\write;

use context;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp\security\input_guard;
use local_mcp\write\tool\base_tool;
use mcptool_quiz\quiz_compat;
use mcptool_quiz\quiz_service;

/**
 * Pin an existing quiz question slot before real attempts.
 */
final class set_question_version extends base_tool {
    /** @return string Tool name. */
    public function get_name(): string {
        return "quiz_set_question_version";
    }

    /** @return string Tool title. */
    public function get_title(): string {
        return "Set quiz question version";
    }

    /** @return string Tool description. */
    public function get_description(): string {
        return "Pin an existing fixed-question slot to a ready version of the same question bank entry.";
    }

    /** @return string Required capability. */
    public function get_required_capability(): string {
        return "mod/quiz:manage";
    }

    /** @return array Input schema. */
    public function get_input_schema(): array {
        return $this->object_schema([
            "cmid" => ["type" => "integer", "minimum" => 1],
            "slotid" => ["type" => "integer", "minimum" => 1],
            "version" => ["type" => "integer", "minimum" => 1],
            "expected_bankentryid" => ["type" => "integer", "minimum" => 1],
            "expected_question_sha256" => ["type" => "string", "pattern" => "^[a-f0-9]{64}$"],
            "expected_layout_sha256" => ["type" => "string", "pattern" => "^[a-f0-9]{64}$"],
        ], ["cmid", "slotid", "version", "expected_layout_sha256"]);
    }

    /**
     * Resolve module context.
     *
     * @param array $arguments Input data.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return input_guard::module((int)$arguments["cmid"], "quiz");
    }

    /** @return bool Dry-run support. */
    public function supports_dry_run(): bool {
        return true;
    }

    /**
     * Verify that the slot, reference and ready bank version belong together.
     *
     * @param array $arguments Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        [$quiz, $cm, $context] = quiz_service::target((int)$arguments["cmid"], $identity, "mod/quiz:manage");
        if (!quiz_compat::supports_fixed_versions()) {
            throw new api_exception("invalid_params", 400, get_string("quizversionunsupported", "mcptool_quiz"));
        }
        if (quiz_has_attempts($quiz->id)) {
            throw new api_exception("quiz_has_attempts", 409);
        }
        quiz_service::verify_layout((int)$quiz->id, $arguments["expected_layout_sha256"]);
        $slot = $DB->get_record("quiz_slots", [
            "id" => (int)$arguments["slotid"], "quizid" => $quiz->id,
        ], "*", MUST_EXIST);
        $reference = $DB->get_record("question_references", [
            "usingcontextid" => $context->id, "component" => "mod_quiz", "questionarea" => "slot",
            "itemid" => $slot->id,
        ], "*", MUST_EXIST);
        $version = $DB->get_record("question_versions", [
            "questionbankentryid" => $reference->questionbankentryid, "version" => (int)$arguments["version"],
            "status" => "ready",
        ], "*", MUST_EXIST);
        $question = \local_mcp\question\bank_service::row((int)$version->questionid);
        quiz_compat::require_question_use($question, $identity);
        $questionhash = quiz_compat::question_hash($question, $question);
        if ((isset($arguments["expected_bankentryid"]) &&
                (int)$arguments["expected_bankentryid"] !== (int)$reference->questionbankentryid) ||
                (isset($arguments["expected_question_sha256"]) &&
                    !hash_equals($questionhash, $arguments["expected_question_sha256"]))) {
            throw new api_exception("question_version_conflict", 409);
        }
        return ["cmid" => (int)$cm->id, "quizid" => (int)$quiz->id, "slotid" => (int)$slot->id,
            "questionbankentryid" => (int)$reference->questionbankentryid,
            "before" => $reference->version === null ? null : (int)$reference->version,
            "after" => (int)$version->version, "questionid" => (int)$version->questionid,
            "question_sha256" => $questionhash, "layout_sha256" => quiz_service::layout_hash((int)$quiz->id)];
    }

    /**
     * Pin the selected slot with the native quiz structure API.
     *
     * @param array $arguments Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        return \mcptool_quiz\quiz_service::with_lock("cm_" . (int)$arguments["cmid"],
            function() use ($arguments, $identity): array {
                return $this->execute_locked($arguments, $identity);
            });
    }

    /**
     * Revalidate and execute under the MCP quiz lock.
     *
     * @param array $arguments Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    private function execute_locked(array $arguments, authenticated_identity $identity): array {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            $preview = $this->preview($arguments, $identity);
            $preview["changed"] = quiz_compat::pin_version($preview["quizid"], $preview["slotid"], $preview["after"]);
            $reference = $DB->get_record("question_references", [
                "usingcontextid" => $this->resolve_context($arguments)->id, "component" => "mod_quiz",
                "questionarea" => "slot", "itemid" => $preview["slotid"],
            ], "*", MUST_EXIST);
            $question = \local_mcp\question\bank_service::row($preview["questionid"]);
            if ((int)$reference->version !== $preview["after"] ||
                    (int)$reference->questionbankentryid !== $preview["questionbankentryid"] ||
                    $question->status !== "ready" ||
                    !hash_equals($preview["question_sha256"], quiz_compat::question_hash($question, $question))) {
                throw new api_exception("question_version_conflict", 409);
            }
            $quiz = $DB->get_record("quiz", ["id" => $preview["quizid"]], "*", MUST_EXIST);
            quiz_delete_previews($quiz);
            $preview["layout_sha256"] = quiz_service::layout_hash($preview["quizid"]);
            $transaction->allow_commit();
            return $preview;
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }
}
