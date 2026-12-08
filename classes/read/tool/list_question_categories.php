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
 * Question bank MCP integration.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\read\tool;

use coding_exception;
use context;
use local_mcp\question\bank_service;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;

/**
 * MCP READ: List question categories.
 */
final class list_question_categories extends base_tool {
    /**
     * get_name
     *
     * @return string
     */
    public function get_name(): string {
        return 'list_question_categories';
    }

    /**
     * get_title
     *
     * @return string
     */
    public function get_title(): string {
        return 'List question categories';
    }

    /**
     * get_description
     *
     * @return string
     */
    public function get_description(): string {
        return 'List categories by courseid and optional question bank cmid. '
            . 'For GIFT imports use the same courseid and cmid as the import. '
            . 'Legacy contextid is accepted only for other context types.';
    }

    /**
     * get_required_capability
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'moodle/question:viewmine';
    }

    /**
     * get_input_schema
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'courseid' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course ID (preferred).'],
            'cmid' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Quiz or shared bank course-module ID.'],
            'contextid' => ['type' => 'integer', 'minimum' => 1,
                'description' => 'Legacy context selector only; omit when using courseid and cmid.'],
        ]);
    }

    /**
     * resolve_context
     *
     * @param array $a
     * @return context
     * @throws coding_exception
     */
    public function resolve_context(array $a): context {
        if (isset($a['courseid'])) {
            if (isset($a['contextid'])) {
                throw new api_exception('invalid_question_context', 400);
            }
            return bank_service::resolve_course_bank_context($a);
        }
        if (!isset($a['contextid']) || isset($a['cmid'])) {
            throw new api_exception('invalid_question_context', 400, '', [],
                'Provide courseid and, for a module bank, cmid.');
        }
        return context::instance_by_id((int)$a['contextid'], MUST_EXIST);
    }

    /**
     * execute
     *
     * @param array $a
     * @param authenticated_identity $identity
     * @return array
     */
    public function execute(array $a, authenticated_identity $identity): array {
        $result = bank_service::categories((int)$this->resolve_context($a)->id);
        if (isset($a['courseid'])) {
            foreach ($result['categories'] as &$category) {
                unset($category['contextid']);
            }
            unset($category);
        }
        return $result;
    }
}
