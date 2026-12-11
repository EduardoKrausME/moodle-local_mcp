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
 * Expose a read-only presentation of a staged workflow.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\write\tool;

use context;
use context_course;
use local_mcp\security\authenticated_identity;
use local_mcp\workflow\sequence;

/**
 * Present an existing workflow without advancing or authorizing it.
 *
 * This tool deliberately remains in the WRITE registry to preserve the scope
 * and course capability required by workflow_sequence status.
 */
final class render_workflow extends base_tool {
    /** @return string */
    public function get_name(): string {
        return "render_workflow";
    }

    /** @return string */
    public function get_title(): string {
        return "Show workflow progress";
    }

    /** @return string */
    public function get_description(): string {
        return "Render the optional workflow panel only after obtaining an existing workflow ID from "
            . "workflow_sequence or a tracked WRITE result. Read the authoritative current state for the "
            . "same course and connection; do not pass model-generated state. This does not advance, approve, "
            . "retry or execute any Moodle operation. Use the structured result as a text fallback.";
    }

    /** @return string */
    public function get_required_capability(): string {
        return "moodle/course:update";
    }

    /** @return array */
    public function get_input_schema(): array {
        return $this->object_schema([
            "courseid" => ["type" => "integer", "minimum" => 1],
            "workflow_id" => ["type" => "string", "pattern" => "^[a-f0-9]{24}$"],
        ], ["courseid", "workflow_id"]);
    }

    /** @return context */
    public function resolve_context(array $arguments): context {
        return context_course::instance((int)$arguments["courseid"], MUST_EXIST);
    }

    /** @return bool */
    public function requires_confirmation(): bool {
        return false;
    }

    /** @return array */
    public function execute(array $arguments, authenticated_identity $identity): array {
        return ["workflow" => sequence::status($arguments["workflow_id"], $identity, (int)$arguments["courseid"])];
    }
}
