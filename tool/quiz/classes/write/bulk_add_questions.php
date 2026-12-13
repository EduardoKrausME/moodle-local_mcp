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
 * Confirmed atomic attachment of existing questions to multiple quizzes.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz\write;

use context;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp\security\input_guard;
use local_mcp\write\tool\base_tool;
use mcptool_quiz\bulk_question_service;

/** One confirmation for an ordered, bounded batch of native quiz attachments. */
final class bulk_add_questions extends base_tool {
    /** @return string */
    public function get_name(): string {
        return 'bulk_quiz_add_questions';
    }

    /** @return string */
    public function get_title(): string {
        return 'Quiz: add bank questions in bulk';
    }

    /** @return string */
    public function get_description(): string {
        return 'Append up to 100 existing bank questions across quizzes and courses atomically, with one confirmation. '
            . 'Rejects duplicates, stale layouts, unavailable versions and quizzes with student attempts. '
            . 'Existing slots are never moved; omit version to use the native latest policy where supported.';
    }

    /** @return string */
    public function get_required_capability(): string {
        return 'mod/quiz:manage';
    }

    /** @return array */
    public function get_input_schema(): array {
        $hash = ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'];
        $id = ['type' => 'integer', 'minimum' => 1];
        $question = $this->object_schema([
            'questionid' => $id,
            'expected_bankentryid' => $id,
            'expected_question_sha256' => $hash,
            'page' => ['type' => 'integer', 'minimum' => 0],
            'maxmark' => ['type' => 'number', 'minimum' => 0, 'maximum' => 99999.9999999],
            'version' => $id,
        ], ['questionid']);
        $quiz = $this->object_schema([
            'cmid' => $id,
            'expected_layout_sha256' => $hash,
            'questions' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => $question],
        ], ['cmid', 'questions']);
        return $this->object_schema([
            'quizzes' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => $quiz],
            'expected_plan_sha256' => $hash,
        ], ['quizzes']);
    }

    /**
     * The primary context binds the token; the service authorizes every target.
     *
     * @param array $a Arguments.
     * @return context
     */
    public function resolve_context(array $a): context {
        if (empty($a['quizzes'][0]['cmid'])) {
            throw new api_exception('invalid_params', 400);
        }
        return input_guard::module((int)$a['quizzes'][0]['cmid'], 'quiz');
    }

    /** @return bool */
    public function supports_dry_run(): bool {
        return true;
    }

    /**
     * @param array $a Arguments.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function preview(array $a, authenticated_identity $identity): array {
        return bulk_question_service::plan($a, $identity);
    }

    /**
     * @param array $a Arguments.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function execute(array $a, authenticated_identity $identity): array {
        return bulk_question_service::execute($a, $identity);
    }
}
