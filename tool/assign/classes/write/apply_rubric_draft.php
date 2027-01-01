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
 * MCP assignment apply rubric draft tool.
 *
 * @package   mcptool_assign
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_assign\write;

use context;
use context_module;
use local_mcp\security\authenticated_identity;
use local_mcp\write\preview_labels;
use mcptool_assign\service;

/**
 * Save an unreleased rubric draft or explicitly finalize its grade with finalize=true.
 */
final class apply_rubric_draft extends \local_mcp\write\tool\base_tool {
    /**
     * Method get_name.
     *
     * @return string Return value.
     */
    public function get_name(): string {
        return "assign_apply_rubric_draft";
    }

    /**
     * Method get_title.
     *
     * @return string Return value.
     */
    public function get_title(): string {
        return "Save or finalize rubric";
    }

    /**
     * Method get_description.
     *
     * @return string Return value.
     */
    public function get_description(): string {
        return "Save an unreleased rubric filling for teacher review, or set finalize=true to save its grade. "
            . "With marking workflow, the grade stays unreleased.";
    }

    /**
     * Method get_required_capability.
     *
     * @return string Return value.
     */
    public function get_required_capability(): string {
        return "mod/assign:grade";
    }

    /**
     * Method get_input_schema.
     *
     * @return array Return value.
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            "cmid" => ["type" => "integer", "minimum" => 1],
            "userid" => ["type" => "integer", "minimum" => 1],
            "expected_submission_timemodified" => ["type" => "integer", "minimum" => 0],
            "finalize" => [
                "type" => "boolean",
                "description" => "Calculate and save the rubric grade. With marking workflow, keep the grade unreleased.",
            ],
            "criteria" => [
                "type" => "array", "minItems" => 1, "maxItems" => 50,
                "items" => [
                    "type" => "object",
                    "properties" => [
                        "criterionid" => ["type" => "integer", "minimum" => 1],
                        "levelid" => ["type" => "integer", "minimum" => 1],
                        "remark" => ["type" => "string", "maxLength" => 2000],
                    ],
                    "required" => ["criterionid", "levelid"],
                    "additionalProperties" => false,
                ],
            ],
        ], ["cmid", "userid", "expected_submission_timemodified", "criteria"]);
    }

    /**
     * Method resolve_context.
     *
     * @param array $arguments Parameter arguments.
     * @return context Return value.
     */
    public function resolve_context(array $arguments): context {
        return context_module::instance((int)$arguments["cmid"], MUST_EXIST);
    }

    /**
     * Method supports_dry_run.
     *
     * @return bool Return value.
     */
    public function supports_dry_run(): bool {
        return true;
    }

    /**
     * Method preview.
     *
     * @param array $arguments Parameter arguments.
     * @param authenticated_identity $identity Parameter identity.
     * @return array Return value.
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        $assignment = service::student((int)$arguments["cmid"],
            (int)$arguments["userid"], $identity);
        return ["operation" => $this->get_name(), "arguments" => $arguments,
            "requires_confirmation" => true] + service::rubric_preview($arguments, $identity) + preview_labels::assignment(
                $assignment, (int)$arguments["userid"], $identity->userid);
    }

    /**
     * Method execute.
     *
     * @param array $arguments Parameter arguments.
     * @param authenticated_identity $identity Parameter identity.
     * @return array Return value.
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        return service::rubric_draft($arguments, $identity);
    }
}
