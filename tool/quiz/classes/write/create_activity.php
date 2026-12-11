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
 * Create a quiz course module.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz\write;

use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\activity_create_base;
use stdClass;

/**
 * Moodle activity creation via standard module hooks.
 */
final class create_activity extends activity_create_base {
    /**
     * module_name
     *
     * @return string
     */
    protected function module_name(): string {
        return 'quiz';
    }

    /**
     * extra_properties
     *
     * @return array[]
     */
    protected function extra_properties(): array {
        return [
            'timeopen' => ['type' => 'integer', 'minimum' => 0],
            'timeclose' => ['type' => 'integer', 'minimum' => 0],
            'timelimit' => ['type' => 'integer', 'minimum' => 0],
            'attempts' => ['type' => 'integer', 'minimum' => 0],
            'grade' => ['type' => 'number', 'minimum' => 0],
            'questionsperpage' => ['type' => 'integer', 'minimum' => 1],
            "shuffleanswers" => ["type" => "boolean"],
            "completion_disabled" => ["type" => "boolean",
                "description" => "Explicitly disable completion tracking for this activity."],
            "shufflequestions" => ["type" => "boolean"],
            "prevent_duplicate" => ["type" => "boolean",
                "description" => "Reject an existing quiz with the same name in this course section."],
            "expected_plan_sha256" => ["type" => "string", "pattern" => "^[a-f0-9]{64}$"],
            "preferredbehaviour" => ["type" => "string", "enum" => ["deferredfeedback", "immediatefeedback", "interactive"]],
            "overallfeedback" => ["type" => "string", "maxLength" => 30000,
                "description" => "Single overall feedback text, independent of the grade."],
            "review" => \mcptool_quiz\quiz_review_service::schema(),
        ];
    }

    /**
     * configure
     *
     * @param stdClass $info
     * @param array $a
     * @param authenticated_identity $identity
     * @return void
     * @throws api_exception
     */
    protected function configure(stdClass $info, array $a, authenticated_identity $identity): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        $info->timeopen = (int)($a['timeopen'] ?? 0);
        $info->timeclose = (int)($a['timeclose'] ?? 0);
        if ($info->timeclose && $info->timeopen && $info->timeclose <= $info->timeopen) {
            throw new api_exception('invalid_quiz_dates', 400);
        }
        $info->timelimit = (int)($a['timelimit'] ?? 0);
        $info->attempts = (int)($a['attempts'] ?? 0);
        $info->grade = (float)($a['grade'] ?? $CFG->gradepointdefault);
        $info->questionsperpage = (int)($a['questionsperpage'] ?? 1);
        $info->preferredbehaviour = $a["preferredbehaviour"] ?? "deferredfeedback";
        // Expose the existing native database default in the creation plan.
        $info->shuffleanswers = (int)($a["shuffleanswers"] ?? false);
        $review = \mcptool_quiz\quiz_review_service::normalize($a["review"] ?? [], $info->preferredbehaviour);
        \mcptool_quiz\quiz_review_service::apply_to_form($info, $review);
        if (array_key_exists("overallfeedback", $a)) {
            \mcptool_quiz\quiz_feedback_service::configure($info, $a["overallfeedback"]);
        }
        if (!empty($a["completion_disabled"])) {
            $info->completion = 0;
            $info->completionview = 0;
            $info->completionusegrade = 0;
            $info->completiongradeitemnumber = null;
            $info->completionattemptsexhausted = 0;
            $info->completionminattempts = 0;
            $info->completionpass = 0;
            $info->completionpassgrade = 0;
            $info->completionexpected = 0;
        }
        $info->grademethod = QUIZ_GRADEHIGHEST;
        $info->navmethod = 'free';
        $info->overduehandling = 'autosubmit';
        $info->graceperiod = 0;
        $info->quizpassword = '';
        $info->subnet = '';
        $info->browsersecurity = '-';
        $info->delay1 = 0;
        $info->delay2 = 0;
        $info->showuserpicture = 0;
        // Legacy quiz grade-item creation reads these before loading the database record.
        $info->decimalpoints = (int)(get_config("quiz", "decimalpoints") ?: 0);
        $questiondecimalpoints = get_config("quiz", "questiondecimalpoints");
        $info->questiondecimalpoints = $questiondecimalpoints === false ? -1 : (int)$questiondecimalpoints;
    }

    /**
     * Validate the same module options as execution without preparing draft files.
     *
     * @param array $arguments Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        global $DB, $CFG;
        $preview = parent::preview($arguments, $identity);
        require_once($CFG->dirroot . "/course/lib.php");
        $course = get_course((int)$arguments["courseid"]);
        $module = $DB->get_record("modules", ["name" => "quiz"], "*", MUST_EXIST);
        if (!course_allowed_module($course, "quiz")) {
            throw new api_exception("permission_denied", 403);
        }
        $section = $DB->get_record("course_sections", [
            "course" => (int)$arguments["courseid"], "section" => (int)$arguments["sectionnum"],
        ]);
        if (!$section) {
            throw new api_exception("section_not_found", 404);
        }
        $preview["name"] = trim($preview["name"]);
        if ($preview["name"] === "") {
            throw new api_exception("invalid_params", 400);
        }

        // Read the same native completion defaults without preparing files or creating a section.
        $info = \core_completion\manager::get_default_completion($course, $module);
        $this->configure($info, $arguments, $identity);
        $preview["visible"] = $preview["visible"] ?? (bool)$section->visible;
        $preview["sectionid"] = (int)$section->id;
        $preview["settings"] = (array)$info;
        $preview["settings"]["completion"] = (int)($info->completion ?? 0);
        $preview["settings"]["completionview"] = (int)($info->completionview ?? 0);
        $preview["settings"]["completionexpected"] = (int)($info->completionexpected ?? 0);
        $preview["settings"]["completionusegrade"] = (int)($info->completionusegrade ?? 0);
        $preview["settings"]["shufflequestions"] = (bool)($arguments["shufflequestions"] ?? false);
        $preview["settings"]["review"] = \mcptool_quiz\quiz_review_service::normalize(
            $arguments["review"] ?? [], $info->preferredbehaviour);
        $preview["intro"] = clean_text($arguments["intro"] ?? "", FORMAT_HTML);
        $preview["gradebook_item_expected"] = $info->grade > 0;
        if (!empty($arguments["prevent_duplicate"]) && $DB->record_exists_sql(
                "SELECT q.id FROM {quiz} q
                  JOIN {course_modules} cm ON cm.instance = q.id AND cm.course = q.course
                  JOIN {modules} m ON m.id = cm.module AND m.name = :module
                 WHERE q.course = :course AND cm.section = :section AND q.name = :name",
                ["module" => "quiz", "course" => (int)$arguments["courseid"],
                    "section" => $section->id, "name" => $preview["name"]])) {
            throw new api_exception("invalid_params", 409, get_string("quizduplicatename", "mcptool_quiz"));
        }
        $gradeitems = $DB->get_records("grade_items", ["courseid" => (int)$arguments["courseid"]], "id ASC",
            "id,itemtype,itemmodule,iteminstance,gradetype,grademax,hidden,categoryid");
        $preview["plan_sha256"] = hash("sha256", json_encode([
            $preview, $section->id, $section->sequence, array_values($gradeitems),
        ]));
        if (isset($arguments["expected_plan_sha256"]) &&
                !hash_equals($preview["plan_sha256"], $arguments["expected_plan_sha256"])) {
            throw new api_exception("quiz_layout_changed", 409, get_string("quizplanchanged", "mcptool_quiz"));
        }
        return $preview;
    }

    /**
     * Create the quiz and apply its initial internal section shuffle setting.
     *
     * @param array $arguments Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $key = "course_" . (int)$arguments["courseid"] . "_section_" . (int)$arguments["sectionnum"];
        return \mcptool_quiz\quiz_service::with_lock($key, function() use ($arguments, $identity): array {
            return $this->execute_locked($arguments, $identity);
        });
    }

    /**
     * Create the module under the MCP creation lock.
     *
     * @param array $arguments Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    private function execute_locked(array $arguments, authenticated_identity $identity): array {
        global $DB;
        $plan = $this->preview($arguments, $identity);
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = parent::execute($arguments, $identity);
            $cm = $DB->get_record("course_modules", ["id" => $result["cmid"]], "*", MUST_EXIST);
            if ((bool)$cm->visible !== $plan["visible"] || (int)$cm->section !== $plan["sectionid"]) {
                throw new api_exception("quiz_layout_changed", 409, get_string("quizplanchanged", "mcptool_quiz"));
            }
            if (array_key_exists("shufflequestions", $arguments)) {
                $section = $DB->get_record("quiz_sections", [
                    "quizid" => $result["instanceid"], "firstslot" => 1,
                ], "*", MUST_EXIST);
                $structure = \mcptool_quiz\quiz_compat::structure($result["instanceid"]);
                $structure->set_section_shuffle($section->id, (bool)$arguments["shufflequestions"]);
            }
            $result["gradebook_item_count"] = $DB->count_records("grade_items", [
                "courseid" => $result["courseid"], "itemmodule" => "quiz",
                "iteminstance" => $result["instanceid"], "itemtype" => "mod",
            ]);
            if (isset($arguments["grade"]) && (float)$arguments["grade"] === 0.0 &&
                    $result["gradebook_item_count"] !== 0) {
                throw new api_exception("invalid_params", 409, get_string("quizunexpectedgradeitem", "mcptool_quiz"));
            }
            $result["shufflequestions"] = (bool)($arguments["shufflequestions"] ?? false);
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }
}
