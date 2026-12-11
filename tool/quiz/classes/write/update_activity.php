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
 * Update quiz settings MCP tool.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz\write;

use context;
use context_module;
use local_mcp\security\authenticated_identity;
use mcptool_quiz\quiz_service;

/**
 * Update quiz settings, including review and behaviour before real attempts, preserving unrelated settings.
 */
final class update_activity extends \local_mcp\write\tool\base_tool {
    /**
     * Method get_name.
     *
     * @return string Return value.
     */
    public function get_name(): string {
        return "quiz_update_activity";
    }

    /**
     * Method get_title.
     *
     * @return string Return value.
     */
    public function get_title(): string {
        return "Update quiz settings";
    }

    /**
     * Method get_description.
     *
     * @return string Return value.
     */
    public function get_description(): string {
        return "Update quiz settings without altering unrelated settings; grade changes require no historical grades.";
    }

    /**
     * Method get_required_capability.
     *
     * @return string Return value.
     */
    public function get_required_capability(): string {
        return "mod/quiz:manage";
    }

    /**
     * Method get_input_schema.
     *
     * @return array Return value.
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            "cmid" => ["type" => "integer", "minimum" => 1],
            "name" => ["type" => "string", "minLength" => 1, "maxLength" => 255],
            "intro" => ["type" => "string", "maxLength" => 30000],
            "timeopen" => ["type" => "integer", "minimum" => 0],
            "timeclose" => ["type" => "integer", "minimum" => 0],
            "timelimit" => ["type" => "integer", "minimum" => 0],
            "attempts" => ["type" => "integer", "minimum" => 0],
            "grade" => ["type" => "number", "minimum" => 0, "maximum" => 99999.99999],
            "preferredbehaviour" => ["type" => "string", "enum" => ["deferredfeedback", "immediatefeedback", "interactive"]],
            "shuffleanswers" => ["type" => "boolean"],
            "overallfeedback" => ["type" => "string", "maxLength" => 30000,
                "description" => "Explicitly replace all overall feedback bands with one text; empty text removes them."],
            "overallfeedback_bands" => \mcptool_quiz\quiz_feedback_service::bands_schema(),
            "review" => \mcptool_quiz\quiz_review_service::schema(),
            "expected_settings_sha256" => ["type" => "string", "pattern" => "^[a-f0-9]{64}$"],
        ], ["cmid"]);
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
        return \mcptool_quiz\quiz_service::update_preview($arguments, $identity);
    }

    /**
     * Method execute.
     *
     * @param array $arguments Parameter arguments.
     * @param authenticated_identity $identity Parameter identity.
     * @return array Return value.
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        return quiz_service::update($arguments, $identity);
    }
}
