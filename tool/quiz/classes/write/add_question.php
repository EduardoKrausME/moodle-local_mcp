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

use context;
use local_mcp\security\input_guard;
use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\base_tool;
use mcptool_quiz\question_attachment_service;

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
            "maxmark" => ["type" => "number", "minimum" => 0, "maximum" => 99999.9999999],
            "expected_bankentryid" => ["type" => "integer", "minimum" => 1],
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
     * @return bool Whether a read-only preview is supported.
     */
    public function supports_dry_run(): bool {
        return true;
    }

    /**
     * @param array $a Tool arguments.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function preview(array $a, authenticated_identity $identity): array {
        return (new question_attachment_service())->preview($a, $identity);
    }

    /**
     * @param array $a Tool arguments.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function execute(array $a, authenticated_identity $identity): array {
        return \mcptool_quiz\quiz_service::with_lock("cm_" . (int)$a["cmid"],
            function() use ($a, $identity): array {
                global $DB;
                $transaction = $DB->start_delegated_transaction();
                try {
                    $result = (new question_attachment_service())->execute_locked($a, $identity);
                    $transaction->allow_commit();
                    return $result;
                } catch (\Throwable $exception) {
                    $transaction->rollback($exception);
                }
            });
    }
}
