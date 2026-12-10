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
            "shufflequestions" => ["type" => "boolean"],
            "preferredbehaviour" => ["type" => "string", "enum" => ["deferredfeedback", "immediatefeedback", "interactive"]],
            "overallfeedback" => ["type" => "string", "maxLength" => 30000,
                "description" => "Single overall feedback text, independent of the grade."],
            "review" => self::review_schema(),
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
        if (array_key_exists("shuffleanswers", $a)) {
            $info->shuffleanswers = (int)$a["shuffleanswers"];
        }
        $periods = self::review_periods();
        $review = (array)($a["review"] ?? []);
        foreach ($review as $period => $options) {
            $review[$period] = (array)$options;
            foreach ((array)$options as $field => $enabled) {
                $property = $field . $periods[$period];
                $info->$property = (int)$enabled;
            }
        }
        if (isset($review["during"]["attempt"]) && !$review["during"]["attempt"]) {
            throw new api_exception("invalid_params", 400, "Attempt review during the attempt cannot be disabled.");
        }
        if (!empty($review["during"]["overallfeedback"])) {
            throw new api_exception("invalid_params", 400, "Overall feedback cannot be shown during an attempt.");
        }
        if ($info->preferredbehaviour === "deferredfeedback") {
            foreach (["correctness", "marks", "specificfeedback", "generalfeedback", "rightanswer"] as $field) {
                if (!empty($review["during"][$field])) {
                    throw new api_exception("invalid_params", 400, "Deferred feedback is unavailable during the attempt.");
                }
            }
        }
        if (array_key_exists("overallfeedback", $a)) {
            $info->feedbacktext = [["text" => clean_text($a["overallfeedback"], FORMAT_HTML),
                "format" => FORMAT_HTML, "itemid" => 0]];
            $info->feedbackboundaries = [];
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
    }

    /**
     * Review periods mapped to native quiz form field suffixes.
     *
     * @return array
     */
    private static function review_periods(): array {
        return ["during" => "during", "immediately_after" => "immediately",
            "later_while_open" => "open", "after_close" => "closed"];
    }

    /**
     * Structured review options supported by the quiz form.
     *
     * @return array
     */
    private static function review_schema(): array {
        $fields = [];
        foreach (["attempt", "correctness", "marks", "specificfeedback", "generalfeedback",
                "rightanswer", "overallfeedback"] as $field) {
            $fields[$field] = ["type" => "boolean"];
        }
        $periods = [];
        foreach (self::review_periods() as $period => $suffix) {
            $periods[$period] = ["type" => "object", "properties" => $fields, "additionalProperties" => false];
        }
        return ["type" => "object", "properties" => $periods, "additionalProperties" => false];
    }

    /**
     * Validate the same module options as execution without preparing draft files.
     *
     * @param array $arguments Input data.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        global $DB;
        $preview = parent::preview($arguments, $identity);
        $section = $DB->get_record("course_sections", [
            "course" => (int)$arguments["courseid"], "section" => (int)$arguments["sectionnum"],
        ], "*", MUST_EXIST);
        $info = new stdClass();
        $this->configure($info, $arguments, $identity);
        $preview["visible"] = $preview["visible"] ?? (bool)$section->visible;
        $preview["settings"] = (array)$info;
        $preview["settings"]["shufflequestions"] = (bool)($arguments["shufflequestions"] ?? false);
        $preview["settings"]["review"] = [];
        foreach (self::review_periods() as $period => $suffix) {
            foreach (["attempt", "correctness", "marks", "specificfeedback", "generalfeedback",
                    "rightanswer", "overallfeedback"] as $field) {
                $property = $field . $suffix;
                $preview["settings"]["review"][$period][$field] = $period === "during" && $field === "attempt"
                    ? true : !empty($info->$property);
            }
        }
        $preview["intro"] = clean_text($arguments["intro"] ?? "", FORMAT_HTML);
        $preview["gradebook_item_expected"] = $info->grade > 0;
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
        global $DB;
        $this->preview($arguments, $identity);
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = parent::execute($arguments, $identity);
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
                throw new api_exception("invalid_params", 409, "Unexpected gradebook item for a zero-grade quiz.");
            }
            $result["shufflequestions"] = (bool)($arguments["shufflequestions"] ?? false);
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }
}
