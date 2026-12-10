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
 * Set the shuffle policy of one quiz section.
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
 * Change question order randomization before real attempts exist.
 */
final class set_section_shuffle extends base_tool {
    /** @return string Tool name. */
    public function get_name(): string {
        return "quiz_set_section_shuffle";
    }

    /** @return string Tool title. */
    public function get_title(): string {
        return "Set quiz section shuffle";
    }

    /** @return string Tool description. */
    public function get_description(): string {
        return "Set the shuffle policy of an internal quiz section before real attempts.";
    }

    /** @return string Required capability. */
    public function get_required_capability(): string {
        return "mod/quiz:manage";
    }

    /** @return array Input schema. */
    public function get_input_schema(): array {
        return $this->object_schema([
            "cmid" => ["type" => "integer", "minimum" => 1],
            "quizsectionid" => ["type" => "integer", "minimum" => 1],
            "shufflequestions" => ["type" => "boolean"],
            "expected_layout_sha256" => ["type" => "string", "pattern" => "^[a-f0-9]{64}$"],
        ], ["cmid", "quizsectionid", "shufflequestions", "expected_layout_sha256"]);
    }

    /**
     * Resolve and validate the module context.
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
     * Validate target section and existing layout without writing data.
     *
     * @param array $arguments Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        [$quiz] = quiz_service::target((int)$arguments["cmid"], $identity, "mod/quiz:manage");
        if (quiz_has_attempts($quiz->id)) {
            throw new api_exception("quiz_has_attempts", 409);
        }
        quiz_service::verify_layout((int)$quiz->id, $arguments["expected_layout_sha256"]);
        $section = $DB->get_record("quiz_sections", [
            "id" => (int)$arguments["quizsectionid"], "quizid" => $quiz->id,
        ], "*", MUST_EXIST);
        return ["cmid" => (int)$arguments["cmid"], "quizid" => (int)$quiz->id,
            "quizsectionid" => (int)$section->id, "before" => (bool)$section->shufflequestions,
            "after" => (bool)$arguments["shufflequestions"]];
    }

    /**
     * Revalidate and apply the native section shuffle API.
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
        $preview = $this->preview($arguments, $identity);
        $structure = quiz_compat::structure($preview["quizid"]);
        $structure->set_section_shuffle($preview["quizsectionid"], $preview["after"]);
        $preview["layout_sha256"] = quiz_service::layout_hash($preview["quizid"]);
        return $preview;
    }
}
