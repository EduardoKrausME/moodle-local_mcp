<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Validate a quiz against a versioned pedagogical profile.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz\read;

use context;
use context_module;
use local_mcp\security\authenticated_identity;
use mcptool_quiz\quiz_audit_service;
use mcptool_quiz\quiz_validation_profiles;
use mcptool_quiz\quiz_validation_service;

/**
 * Read-only pedagogical validation. It never changes quiz settings or attempts.
 */
final class quiz_validate extends \local_mcp\read\tool\base_tool {
    /**
     * Return the stable MCP tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return "quiz_validate";
    }

    /**
     * Return the localized tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return get_string("quiz_validate_title", "mcptool_quiz");
    }

    /**
     * Return the localized tool description.
     *
     * @return string
     */
    public function get_description(): string {
        return get_string("quiz_validate_description", "mcptool_quiz");
    }

    /**
     * Quiz configuration and question structure are teacher-only data.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return "mod/quiz:manage";
    }

    /**
     * Return a strict schema for built-in and custom declarative profiles.
     *
     * @return array
     */
    public function get_input_schema(): array {
        $rule = [
            "type" => "object",
            "properties" => [
                "id" => ["type" => "string", "minLength" => 2, "maxLength" => 64,
                    "pattern" => "^[a-z][a-z0-9_]{1,63}$"],
                "fact" => ["type" => "string", "enum" => quiz_validation_profiles::allowed_facts()],
                "operator" => ["type" => "string", "enum" => quiz_validation_profiles::allowed_operators()],
                "value" => ["type" => ["string", "integer", "number", "boolean", "null", "array"]],
                "reason" => ["type" => "string", "minLength" => 1, "maxLength" => 500],
                "recommendation" => ["type" => "string", "maxLength" => 500],
            ],
            "required" => ["id", "fact", "operator", "value", "reason"],
            "additionalProperties" => false,
        ];

        return $this->object_schema([
            "cmid" => ["type" => "integer", "minimum" => 1],
            "profile" => ["type" => "string",
                "enum" => ["formative", "summative", "certification", "custom"]],
            "profile_version" => ["type" => "string", "pattern" => "^\\d+\\.\\d+\\.\\d+$",
                "maxLength" => 32],
            "rules" => [
                "type" => "object",
                "properties" => [
                    "mode" => ["type" => "string", "enum" => ["extend", "replace"]],
                    "required" => ["type" => "array", "items" => $rule, "maxItems" => 50],
                    "recommendations" => ["type" => "array", "items" => $rule, "maxItems" => 50],
                ],
                "additionalProperties" => false,
            ],
        ], ["cmid", "profile"]);
    }

    /**
     * Resolve the module context for central capability enforcement.
     *
     * @param array $arguments Tool arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return context_module::instance((int)$arguments["cmid"], MUST_EXIST);
    }

    /**
     * Evaluate the requested profile against a fresh read-only audit snapshot.
     *
     * @param array $arguments Tool arguments.
     * @param authenticated_identity $identity Authenticated MCP identity.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $profile = quiz_validation_profiles::resolve($arguments);
        $snapshot = quiz_audit_service::snapshot((int)$arguments["cmid"], $identity);
        return quiz_validation_service::evaluate($snapshot, $profile);
    }
}
