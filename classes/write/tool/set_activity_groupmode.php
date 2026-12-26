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
 * Set activity group mode tool.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\write\tool;

use context;
use local_mcp\write\preview_labels;
use context_module;
use local_mcp\course\activity_settings_service;
use local_mcp\security\authenticated_identity;

/**
 * Set no groups, separate groups or visible groups using Moodle core.
 */
final class set_activity_groupmode extends base_tool {
    /**
     * Method get_name.
     *
     * @return string Return value.
     */
    public function get_name(): string {
        return "set_activity_groupmode";
    }

    /**
     * Method get_title.
     *
     * @return string Return value.
     */
    public function get_title(): string {
        return "Set activity group mode";
    }

    /**
     * Method get_description.
     *
     * @return string Return value.
     */
    public function get_description(): string {
        return "Set no groups, separate groups or visible groups using Moodle core.";
    }

    /**
     * Method get_required_capability.
     *
     * @return string Return value.
     */
    public function get_required_capability(): string {
        return "moodle/course:manageactivities";
    }

    /**
     * Method get_input_schema.
     *
     * @return array Return value.
     */
    public function get_input_schema(): array {
        return $this->object_schema(["cmid" => ["type" => "integer", "minimum" => 1], "groupmode" => ["type" => "integer", "minimum" => 0, "maximum" => 2], "expected_groupmode" => ["type" => "integer", "minimum" => 0, "maximum" => 2]], ["cmid", "groupmode", "expected_groupmode"]);
    }

    /**
     * Method resolve_context.
     *
     * @param array $arguments Parameter arguments.
     * @return context Return value.
     */
    public function resolve_context(array $arguments): context {
        return context_module::instance(
            (int)$arguments["cmid"], MUST_EXIST);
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
        $preview = activity_settings_service::groupmode_preview($arguments, $identity);
        [$course, $cm] = get_course_and_cm_from_cmid($preview['cmid']);
        $modes = [NOGROUPS => 'groupsnone', SEPARATEGROUPS => 'groupsseparate', VISIBLEGROUPS => 'groupsvisible'];
        return $preview + preview_labels::course($course) + [
            'activityname' => preview_labels::label($cm->name, context_module::instance($cm->id)),
            'old_groupmode_name' => get_string($modes[$preview['old_groupmode']]),
            'new_groupmode_name' => get_string($modes[$preview['new_groupmode']]),
        ];
    }

    /**
     * Method execute.
     *
     * @param array $arguments Parameter arguments.
     * @param authenticated_identity $identity Parameter identity.
     * @return array Return value.
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        return activity_settings_service::set_groupmode($arguments, $identity);
    }
}
