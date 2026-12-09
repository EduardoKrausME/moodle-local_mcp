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
 * Create a native shared question bank on Moodle 5 and newer.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\write\tool;

use context;
use local_mcp\extension\supported_tool_interface;
use context_course;
use context_module;
use core_question\local\bank\question_bank_helper;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp\security\capability_guard;

/**
 * Provision a shared bank explicitly, without importing or migrating questions.
 */
final class create_question_bank extends base_tool implements supported_tool_interface {
    /**
     * @return bool Whether the native shared bank API is available.
     */
    public static function is_supported(): bool {
        return class_exists(question_bank_helper::class) &&
            method_exists(question_bank_helper::class, "create_default_open_instance");
    }

    public function get_name(): string {
        return "create_question_bank";
    }

    public function get_title(): string {
        return "Create shared question bank";
    }

    public function get_description(): string {
        return "Create a native Moodle shared mod_qbank in the course after confirmation. "
            . "Returns its cmid and contextid. Does not move legacy categories or import questions.";
    }

    public function get_required_capability(): string {
        return "moodle/course:manageactivities";
    }

    public function get_input_schema(): array {
        return $this->object_schema([
            "courseid" => ["type" => "integer", "minimum" => 1],
            "name" => ["type" => "string", "minLength" => 1, "maxLength" => 255],
        ], ["courseid", "name"]);
    }

    public function resolve_context(array $arguments): context {
        return context_course::instance((int)$arguments["courseid"], MUST_EXIST);
    }

    public function supports_dry_run(): bool {
        return true;
    }

    /**
     * Validate permissions and prevent duplicate bank names in the same course.
     *
     * @param array $arguments MCP arguments.
     * @param authenticated_identity $identity Connected Moodle user.
     * @return array Preview of the explicitly requested bank.
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        global $CFG, $DB;
        if (!self::is_supported()) {
            throw new api_exception("question_bank_module_unavailable", 400);
        }
        require_once($CFG->dirroot . "/course/lib.php");
        require_once($CFG->dirroot . "/course/modlib.php");
        $ctx = $this->resolve_context($arguments);
        $course = get_course((int)$ctx->instanceid);
        capability_guard::check("moodle/course:manageactivities", $ctx, $identity->userid);
        capability_guard::check("mod/qbank:addinstance", $ctx, $identity->userid);
        if (!$DB->record_exists("modules", ["name" => "qbank", "visible" => 1]) ||
                !course_allowed_module($course, "qbank")) {
            throw new api_exception("question_bank_module_unavailable", 400);
        }
        $name = trim(clean_param((string)$arguments["name"], PARAM_TEXT));
        if ($name === "" || \core_text::strlen($name) > 255) {
            throw new api_exception("invalid_question_bank_name", 400);
        }
        if ($DB->record_exists("qbank", ["course" => $course->id, "name" => $name])) {
            throw new api_exception("duplicate_question_bank", 409, "", [],
                "A question bank with that name already exists in this course. Use list_question_banks.");
        }
        return [
            "operation" => $this->get_name(),
            "courseid" => (int)$course->id,
            "name" => $name,
            "modname" => "qbank",
            "sectionnum" => 0,
            "imports_questions" => false,
            "migrates_categories" => false,
        ];
    }

    /**
     * Revalidate after confirmation and create through the native helper.
     *
     * @param array $arguments Confirmed MCP arguments.
     * @param authenticated_identity $identity Connected Moodle user.
     * @return array Created bank and context.
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $plan = $this->preview($arguments, $identity);
        $factory = \core\lock\lock_config::get_lock_factory("local_mcp");
        $lock = $factory->get_lock("qbank_create_" . $plan["courseid"], 10);
        if (!$lock) {
            throw new api_exception("question_bank_creation_busy", 409);
        }
        try {
            $plan = $this->preview($arguments, $identity);
            $cm = question_bank_helper::create_default_open_instance(
                get_course($plan["courseid"]), $plan["name"], question_bank_helper::TYPE_STANDARD);
            $ctx = context_module::instance((int)$cm->id, MUST_EXIST);
            return $plan + [
                "cmid" => (int)$cm->id,
                "instanceid" => (int)$cm->instance,
                "contextid" => (int)$ctx->id,
            ];
        } finally {
            $lock->release();
        }
    }
}
