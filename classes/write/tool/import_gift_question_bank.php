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
 * Import a complete GIFT question bank through Moodle's native question APIs.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\write\tool;

use context;
use local_mcp\extension\supported_tool_interface;
use local_mcp\question\gift_import_service;
use local_mcp\security\authenticated_identity;

/**
 * MCP WRITE: import a GIFT bank into a new or an existing question category.
 */
final class import_gift_question_bank extends base_tool implements supported_tool_interface {
    /**
     * @return bool Whether the native GIFT importer is available on this installation.
     */
    public static function is_supported(): bool {
        global $CFG;
        return is_readable($CFG->dirroot . "/question/format.php") &&
            is_readable($CFG->dirroot . "/question/format/gift/format.php");
    }

    /**
     * @return string MCP tool identifier.
     */
    public function get_name(): string {
        return "import_gift_question_bank";
    }

    /**
     * @return string Localized tool name.
     */
    public function get_title(): string {
        return get_string("importgiftquestionbank", "local_mcp");
    }

    /**
     * @return string Localized tool description.
     */
    public function get_description(): string {
        return get_string("importgiftquestionbank_desc", "local_mcp");
    }

    /**
     * @return string Minimum capability for the selected question bank.
     */
    public function get_required_capability(): string {
        return "moodle/question:add";
    }

    /**
     * @return array Strict MCP JSON Schema.
     */
    public function get_input_schema(): array {
        global $CFG;
        $required = ["courseid", "gift"];
        if ((int)$CFG->version >= 2025041400) {
            $required[] = "cmid";
        }
        return $this->object_schema([
            "courseid" => ["type" => "integer", "minimum" => 1,
                "description" => "ID of the course containing the destination question bank."],
            "cmid" => ["type" => "integer", "minimum" => 1,
                "description" => "Course module ID (cmid) of a quiz or shared question bank from list_question_banks. "
                    . "Required on Moodle 5.0 and later; omit only for a legacy course-level bank."],
            "categoryid" => ["type" => "integer", "minimum" => 1,
                "description" => "Existing destination category ID. When set, omit name, parentid, info and idnumber."],
            "name" => ["type" => "string", "minLength" => 1,
                "description" => "New category name, required only when categoryid is omitted."],
            "parentid" => ["type" => "integer", "minimum" => 0,
                "description" => "Parent category in the same context; 0 for root."],
            "info" => ["type" => "string", "description" => "Category description as HTML."],
            "idnumber" => ["type" => "string", "description" => "Unique category identifier in this context."],
            "gift" => ["type" => "string", "minLength" => 1, "maxLength" => 2097152,
                "description" => "Entire UTF-8 GIFT file as plain text, up to 2 MiB and 500 questions. "
                    . "Use blank lines between questions. Embedded category directives are not supported."],
        ], $required);
    }

    /**
     * @param array $arguments MCP arguments.
     * @return context Selected Moodle question-bank context.
     */
    public function resolve_context(array $arguments): context {
        return gift_import_service::resolve_context($arguments);
    }

    /**
     * @return bool Allow an uncommitted validation-only preview.
     */
    public function supports_dry_run(): bool {
        return true;
    }

    /**
     * @param array $arguments MCP arguments.
     * @param authenticated_identity $identity Connected user.
     * @return array Content-free import preview.
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        return ["operation" => $this->get_name()] +
            gift_import_service::inspect($arguments, $identity);
    }

    /**
     * @param array $arguments MCP arguments.
     * @param authenticated_identity $identity Connected user.
     * @return array IDs created by Moodle's native importer.
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        return gift_import_service::execute($arguments, $identity);
    }
}
