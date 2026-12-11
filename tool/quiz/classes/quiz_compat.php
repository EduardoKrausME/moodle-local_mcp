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
 * Version-specific Quiz APIs in one place, shared by the MCP quiz tools.
 *
 * @package mcptool_quiz
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

final class quiz_compat {
    /**
     * mod_quiz\quiz_settings is available from Moodle 4.2 onwards.
     *
     * @param int $quizid Native quiz ID.
     * @return \mod_quiz\structure
     */
    public static function structure(int $quizid): \mod_quiz\structure {
        global $CFG;
        if (class_exists(\mod_quiz\quiz_settings::class)) {
            return \mod_quiz\structure::create_for_quiz(
                \mod_quiz\quiz_settings::create($quizid));
        }
        require_once($CFG->dirroot . '/mod/quiz/attemptlib.php');
        return \mod_quiz\structure::create_for_quiz(\quiz::create($quizid));
    }

    /**
     * Recalculate total quiz marks using the native API of the installed version.
     */
    public static function recompute_sumgrades(int $quizid): void {
        global $CFG, $DB;
        if (class_exists(\mod_quiz\quiz_settings::class)) {
            \mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades();
            return;
        }
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
        quiz_update_sumgrades($quiz);
    }
    /**
     * Change the maximum grade using Moodle's native calculator.
     *
     * @param int $quizid Quiz instance.
     * @param float $grade New maximum.
     */
    public static function set_maximum_grade(int $quizid, float $grade): void {
        global $CFG, $DB;
        if (class_exists(\mod_quiz\quiz_settings::class)) {
            $calculator = \mod_quiz\quiz_settings::create($quizid)->get_grade_calculator();
            if (method_exists($calculator, "update_quiz_maximum_grade")) {
                $calculator->update_quiz_maximum_grade($grade);
                return;
            }
        }
        require_once($CFG->dirroot . "/mod/quiz/locallib.php");
        $quiz = $DB->get_record("quiz", ["id" => $quizid], "*", MUST_EXIST);
        // The legacy API expects the module form's instance ID.
        $quiz->instance = $quiz->id;
        if (!quiz_set_grade($grade, $quiz)) {
            throw new \local_mcp\exception\api_exception("invalid_params", 409,
                get_string("quizgradeupdatefailed", "mcptool_quiz"));
        }
    }

    /**
     * Update the one student's final grade through the version's native Quiz API.
     */
    public static function recompute_final_grade(int $quizid, int $userid): void {
        global $CFG, $DB;
        if (class_exists(\mod_quiz\quiz_settings::class)) {
            \mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()
                ->recompute_final_grade($userid);
            return;
        }
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
        quiz_save_best_grade($quiz, $userid);
    }

    /**
     * Verify question-use permissions for the authenticated MCP identity.
     *
     * @param object $question Question bank record.
     * @param \local_mcp\security\authenticated_identity $identity Acting user.
     */
    public static function require_question_use(object $question,
            \local_mcp\security\authenticated_identity $identity): void {
        $context = \local_mcp\question\bank_service::category_context((int)$question->questioncategoryid);
        if (!has_capability("moodle/question:useall", $context, $identity->userid) &&
                ((int)$question->createdby !== $identity->userid ||
                    !has_capability("moodle/question:usemine", $context, $identity->userid))) {
            throw new \local_mcp\exception\api_exception("permission_denied", 403);
        }
        // Preserve Moodle's native permission check as well.
        quiz_require_question_use((int)$question->id);
    }

    /**
     * Hash selected and effective question records and answer state without exposing answer keys.
     *
     * @param object $requested Selected question.
     * @param object $effective Effective question version.
     * @return string
     */
    public static function question_hash(object $requested, object $effective): string {
        global $DB;
        $records = [];
        foreach ([$requested, $effective] as $question) {
            $row = (array)$question;
            ksort($row);
            $answers = $DB->get_records("question_answers", ["question" => $question->id], "id ASC");
            $options = $question->qtype === "multichoice"
                ? $DB->get_record("qtype_multichoice_options", ["questionid" => $question->id]) : null;
            $records[] = [$row, array_values($answers), $options];
        }
        return hash("sha256", json_encode($records, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Check whether native fixed question versions are supported.
     *
     * @return bool
     */
    public static function supports_fixed_versions(): bool {
        global $DB;
        return $DB->get_manager()->table_exists("question_references") &&
            (method_exists(\mod_quiz\structure::class, "update_slot_version") ||
                class_exists(\mod_quiz\external\submit_question_version::class));
    }

    /**
     * Select the exact version using the available native quiz API.
     *
     * The caller must already have verified the quiz, slot, reference, question
     * capability, ready version and absence of attempts.
     *
     * @param int $quizid Native quiz ID.
     * @param int $slotid Native slot ID.
     * @param int $version Native question version.
     * @return bool Whether the reference changed.
     */
    public static function pin_version(int $quizid, int $slotid, int $version): bool {
        global $DB;
        $DB->get_record("quiz_slots", ["id" => $slotid, "quizid" => $quizid], "id", MUST_EXIST);
        $cm = get_coursemodule_from_instance("quiz", $quizid, 0, false, MUST_EXIST);
        $reference = $DB->get_record("question_references", [
            "usingcontextid" => \context_module::instance($cm->id)->id,
            "component" => "mod_quiz", "questionarea" => "slot", "itemid" => $slotid,
        ], "*", MUST_EXIST);
        if ($reference->version !== null && (int)$reference->version === $version) {
            return false;
        }
        if (method_exists(\mod_quiz\structure::class, "update_slot_version")) {
            return self::structure($quizid)->update_slot_version($slotid, $version);
        }
        if (class_exists(\mod_quiz\external\submit_question_version::class)) {
            $result = \mod_quiz\external\submit_question_version::execute($slotid, $version);
            if (!empty($result["result"]) &&
                    (int)$DB->get_field("question_references", "version", ["id" => $reference->id]) === $version) {
                return true;
            }
        }
        throw new \local_mcp\exception\api_exception("invalid_params", 409,
            get_string("quizversionnotpersisted", "mcptool_quiz"));
    }
}
