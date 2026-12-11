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
 * get_quizzes.php
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\read\tool;

use context;
use context_course;
use context_module;
use local_mcp\security\authenticated_identity;

/**
 * Class get_quizzes.
 */
final class get_quizzes extends base_tool {
    /**
     * Method get_name.
     *
     * @return string Return value.
     */
    public function get_name(): string {
        return 'get_quizzes';
    }

    /**
     * Method get_title.
     *
     * @return string Return value.
     */
    public function get_title(): string {
        return 'Get quizzes';
    }

    /**
     * Method get_description.
     *
     * @return string Return value.
     */
    public function get_description(): string {
        return 'List accessible quizzes; administrative mode includes explicit visibility and section metadata.';
    }

    /**
     * Method get_required_capability.
     *
     * @return string Return value.
     */
    public function get_required_capability(): string {
        return 'moodle/course:view';
    }

    /**
     * Method get_input_schema.
     *
     * @return array Return value.
     */
    public function get_input_schema(): array {
        return $this->object_schema(['courseid' => ['type' => 'integer', 'minimum' => 1],
            "includehidden" => ["type" => "boolean", "default" => false]], ['courseid']);
    }

    /**
     * Method resolve_context.
     *
     * @param array $arguments Parameter arguments.
     * @return context Return value.
     */
    public function resolve_context(array $arguments): context {
        return context_course::instance((int)$arguments['courseid'], MUST_EXIST);
    }

    /**
     * Method execute.
     *
     * @param array $arguments Parameter arguments.
     * @param authenticated_identity $identity Parameter identity.
     * @return array Return value.
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $DB;
        $course = get_course((int)$arguments['courseid']);
        $administrative = !empty($arguments["includehidden"]);
        if ($administrative && !has_capability("moodle/course:manageactivities",
                context_course::instance($course->id), $identity->userid)) {
            throw new \local_mcp\exception\api_exception("permission_denied", 403);
        }
        $modinfo = get_fast_modinfo($course, $identity->userid);
        $out = [];
        foreach ($modinfo->get_instances_of('quiz') as $cm) {
            if (!$cm->uservisible) {
                continue;
            }
            $row = ['cmid' => (int)$cm->id, 'instanceid' => (int)$cm->instance, 'name' => $cm->name,
                'url' => ($cm->url === null ? null : $cm->url->out(false))];
            if ($administrative) {
                if (!has_capability("mod/quiz:manage", context_module::instance($cm->id), $identity->userid)) {
                    continue;
                }
                $row += ["visible" => (bool)$cm->visible, "uservisible" => (bool)$cm->uservisible,
                    "visibleoncoursepage" => (bool)$cm->visibleoncoursepage, "sectionnum" => (int)$cm->sectionnum,
                    "sectionvisible" => (bool)$cm->get_section_info()->visible];
                $row["grade"] = (float)$DB->get_field("quiz", "grade", ["id" => $cm->instance], MUST_EXIST);
                $row["question_count"] = $DB->count_records("quiz_slots", ["quizid" => $cm->instance]);
            }
            $out[] = $row;
        }
        return $administrative ? ["quizzes" => $out, "scope" => "authorized_manageable_quizzes"] : ["quizzes" => $out];
    }
}
