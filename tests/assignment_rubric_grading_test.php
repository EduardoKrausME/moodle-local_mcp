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
 * Regression tests for native assignment rubric finalization.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\protocol\mcp_server;
use local_mcp\security\authenticated_identity;
use mcptool_assign\service;

/**
 * Verify the rubric draft, native grade and marking workflow stay consistent.
 *
 * @covers \mcptool_assign\service
 * @covers \mcptool_assign\write\apply_rubric_draft
 * @covers \mcptool_assign\write\set_marking_workflow
 * @covers \local_mcp\protocol\mcp_server
 */
final class assignment_rubric_grading_test extends advanced_testcase {
    /**
     * Create a submitted assignment with a two-criterion rubric worth 100 points.
     *
     * @param bool $workflow Whether marking workflow is enabled.
     * @return array
     */
    private function fixture(bool $workflow = true): array {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . "/mod/assign/locallib.php");

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $generator->enrol_user($teacher->id, $course->id, "editingteacher");
        $generator->enrol_user($student->id, $course->id, "student");
        $module = $generator->create_module("assign", [
            "course" => $course->id, "grade" => 100, "markingworkflow" => (int)$workflow,
            "markingallocation" => 0, "assignsubmission_onlinetext_enabled" => 1,
        ]);
        [$course, $cm] = get_course_and_cm_from_cmid($module->cmid, "assign");
        $context = \context_module::instance($cm->id);
        $assign = new \assign($context, $cm, $course);
        $submission = $assign->get_user_submission($student->id, true);
        $DB->set_field("assign_submission", "status", ASSIGN_SUBMISSION_STATUS_SUBMITTED, ["id" => $submission->id]);

        $rubricgenerator = $generator->get_plugin_generator("gradingform_rubric");
        $controller = $rubricgenerator->create_instance(
            $context, "mod_assign", "submissions", "Test rubric", "Test rubric", [
                "Content" => ["Low" => 0, "Medium" => 5, "High" => 10],
                "Clarity" => ["Low" => 0, "High" => 10],
            ]);
        $criteria = [];
        $lowlevels = [];
        foreach ($controller->get_definition()->rubric_criteria as $criterion) {
            $score = $criterion["description"] === "Content" ? 5.0 : 10.0;
            foreach ($criterion["levels"] as $level) {
                if ((float)$level["score"] === $score) {
                    $criteria[] = [
                        "criterionid" => (int)$criterion["id"],
                        "levelid" => (int)$level["id"],
                        "remark" => "Criterion feedback",
                    ];
                }
                if ((float)$level["score"] === 0.0) {
                    $lowlevels[(int)$criterion["id"]] = (int)$level["id"];
                }
            }
        }

        $args = [
            "cmid" => (int)$cm->id, "userid" => (int)$student->id,
            "expected_submission_timemodified" => (int)$submission->timemodified, "criteria" => $criteria,
        ];
        $ready = [
            "cmid" => (int)$cm->id, "userid" => (int)$student->id,
            "state" => "readyforreview", "expected_state" => "",
        ];
        $this->setUser($teacher);
        $identity = new authenticated_identity($teacher->id, "test", ["mcp:write"]);
        return [$module, $identity, $args, $ready, $lowlevels];
    }

    /**
     * Call an MCP write tool through its actual confirmation flow.
     *
     * @param string $name Tool name.
     * @param array $args Tool arguments.
     * @param authenticated_identity $identity Acting teacher.
     * @param bool $dryrun Request a dry run.
     * @return array
     */
    private function call_tool(string $name, array $args, authenticated_identity $identity, bool $dryrun = false): array {
        $server = new mcp_server("write");
        $call = new \ReflectionMethod(mcp_server::class, "call_tool");
        if (PHP_VERSION_ID < 80100) {
            $call->setAccessible(true);
        }
        return $call->invoke($server, $name, $args, $dryrun ? ["dry_run" => true] : [], $identity, "rubric-test-access");
    }

    /**
     * Read the raw grade actually delivered to the gradebook.
     *
     * @param int $instanceid Assignment ID.
     * @param int $userid Student ID.
     * @return float|null
     */
    private function raw_grade(int $instanceid, int $userid): ?float {
        global $DB;
        $itemid = $DB->get_field("grade_items", "id", [
            "itemmodule" => "assign", "iteminstance" => $instanceid, "itemnumber" => 0,
        ], MUST_EXIST);
        $record = $DB->get_record("grade_grades", ["itemid" => $itemid, "userid" => $userid]);
        return isset($record->rawgrade) ? (float)$record->rawgrade : null;
    }

    /**
     * Drafts remain incomplete until approved, then the native rubric and gradebook follow the workflow.
     */
    public function test_ready_for_review_finalizes_draft_without_releasing_grade(): void {
        global $DB;
        [$module, $identity, $args, $ready] = $this->fixture();
        $dry = $this->call_tool("assign_apply_rubric_draft", $args, $identity, true);
        $this->assertTrue($dry["dry_run"]);
        $this->assertFalse($dry["preview"]["finalizes_rubric"]);
        $this->assertFalse($DB->record_exists("assign_grades", ["assignment" => $module->id]));
        $pending = $this->call_tool("assign_apply_rubric_draft", $args, $identity);
        $this->assertTrue($pending["confirmation_required"]);
        $this->assertFalse($DB->record_exists("assign_grades", ["assignment" => $module->id]));
        $draft = $this->call_tool("assign_apply_rubric_draft",
            $args + ["confirmation_token" => $pending["confirmation_token"]], $identity);
        $this->assertTrue($draft["draft_saved"]);
        $this->assertFalse($draft["published"]);
        $grade = $DB->get_record("assign_grades", ["assignment" => $module->id, "userid" => $args["userid"]]);
        $this->assertEquals(-1, $grade->grade);
        $this->assertEquals(\gradingform_instance::INSTANCE_STATUS_INCOMPLETE,
            $DB->get_field("grading_instances", "status", ["id" => $draft["gradinginstanceid"]]));
        $this->assertNull($this->raw_grade($module->id, $args["userid"]));

        $review = $this->call_tool("assign_set_marking_workflow", $ready, $identity);
        $this->assertTrue($review["preview"]["finalizes_rubric"]);
        $this->assertEquals(75, $review["preview"]["grade"]);
        $this->assertEquals(-1, $DB->get_field("assign_grades", "grade", ["id" => $grade->id]));
        $result = $this->call_tool("assign_set_marking_workflow",
            $ready + ["confirmation_token" => $review["confirmation_token"]], $identity);
        $this->assertTrue($result["rubric_finalized"]);
        $this->assertFalse($result["released"]);
        $this->assertEquals(75, $DB->get_field("assign_grades", "grade", ["id" => $grade->id]));
        $this->assertEquals($identity->userid, $DB->get_field("assign_grades", "grader", ["id" => $grade->id]));
        $this->assertEquals(\gradingform_instance::INSTANCE_STATUS_ACTIVE,
            $DB->get_field("grading_instances", "status", ["id" => $draft["gradinginstanceid"]]));
        $fillings = $DB->get_records("gradingform_rubric_fillings", ["instanceid" => $draft["gradinginstanceid"]]);
        $this->assertCount(2, $fillings);
        foreach ($fillings as $filling) {
            $this->assertSame("Criterion feedback", $filling->remark);
        }
        $this->assertSame("readyforreview", $DB->get_field("assign_user_flags", "workflowstate", [
            "assignment" => $module->id, "userid" => $args["userid"],
        ]));
        $this->assertNull($this->raw_grade($module->id, $args["userid"]));

        $release = array_replace($ready, ["state" => "released", "expected_state" => "readyforreview"]);
        $pending = $this->call_tool("assign_set_marking_workflow", $release, $identity);
        $released = $this->call_tool("assign_set_marking_workflow",
            $release + ["confirmation_token" => $pending["confirmation_token"]], $identity);
        $this->assertTrue($released["released"]);
        $this->assertFalse($released["rubric_finalized"]);
        $this->assertEquals(75, $this->raw_grade($module->id, $args["userid"]));
    }

    /**
     * Explicit finalization works without marking workflow and writes the grade immediately.
     */
    public function test_explicit_finalization_without_workflow(): void {
        global $DB;
        [$module, $identity, $args] = $this->fixture(false);
        try {
            $this->call_tool("assign_apply_rubric_draft", $args, $identity);
            $this->fail("An ordinary draft must still require marking workflow.");
        } catch (api_exception $exception) {
            $this->assertSame("marking_workflow_required_for_drafts", $exception->machinecode);
        }
        $this->assertFalse($DB->record_exists("assign_grades", ["assignment" => $module->id]));
        $args["finalize"] = true;
        $pending = $this->call_tool("assign_apply_rubric_draft", $args, $identity);
        $this->assertTrue($pending["preview"]["finalizes_rubric"]);
        $this->assertFalse($DB->record_exists("assign_grades", ["assignment" => $module->id]));
        $result = $this->call_tool("assign_apply_rubric_draft",
            $args + ["confirmation_token" => $pending["confirmation_token"]], $identity);
        $this->assertTrue($result["graded"]);
        $this->assertTrue($result["published"]);
        $this->assertEquals(75, $result["grade"]);
        $this->assertEquals(75, $this->raw_grade($module->id, $args["userid"]));
        $this->assertEquals(\gradingform_instance::INSTANCE_STATUS_ACTIVE,
            $DB->get_field("grading_instances", "status", ["id" => $result["gradinginstanceid"]]));
    }

    /**
     * Explicit grading under marking workflow records the grade but does not publish it.
     */
    public function test_explicit_finalization_keeps_workflow_grade_unreleased(): void {
        global $DB;
        [$module, $identity, $args] = $this->fixture();
        $result = service::rubric_draft($args + ["finalize" => true], $identity);
        $this->assertFalse($result["published"]);
        $this->assertEquals(75, $result["grade"]);
        $this->assertSame("inmarking", $DB->get_field("assign_user_flags", "workflowstate", [
            "assignment" => $module->id, "userid" => $args["userid"],
        ]));
        $this->assertEquals(75, $DB->get_field("assign_grades", "grade", [
            "assignment" => $module->id, "userid" => $args["userid"],
        ]));
        $this->assertNull($this->raw_grade($module->id, $args["userid"]));
    }

    /**
     * A modified rubric cannot be finalized with an approval for the old selections.
     */
    public function test_confirming_modified_draft_is_rejected(): void {
        global $DB;
        [$module, $identity, $args, $ready, $lowlevels] = $this->fixture();
        $draft = service::rubric_draft($args, $identity);
        $pending = $this->call_tool("assign_set_marking_workflow", $ready, $identity);
        $criterion = $args["criteria"][0]["criterionid"];
        $DB->set_field("gradingform_rubric_fillings", "levelid", $lowlevels[$criterion], [
            "instanceid" => $draft["gradinginstanceid"], "criterionid" => $criterion,
        ]);
        try {
            $this->call_tool("assign_set_marking_workflow",
                $ready + ["confirmation_token" => $pending["confirmation_token"]], $identity);
            $this->fail("A stale approval finalized a modified rubric.");
        } catch (api_exception $exception) {
            $this->assertSame("confirmation_expired", $exception->machinecode);
            $this->assertSame("arguments_mismatch", $exception->details["reason"]);
        }
        $this->assertEquals(-1, $DB->get_field("assign_grades", "grade", [
            "assignment" => $module->id, "userid" => $args["userid"],
        ]));
        $this->assertEquals(\gradingform_instance::INSTANCE_STATUS_INCOMPLETE,
            $DB->get_field("grading_instances", "status", ["id" => $draft["gradinginstanceid"]]));
        $this->assertNull($this->raw_grade($module->id, $args["userid"]));
    }

    /**
     * Another teacher cannot activate a rubric draft belonging to the original marker.
     */
    public function test_workflow_does_not_finalize_another_markers_draft(): void {
        global $DB;
        [$module, $identity, $args, $ready] = $this->fixture();
        $draft = service::rubric_draft($args, $identity);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $module->course, "editingteacher");
        $this->setUser($teacher);
        $otheridentity = new authenticated_identity($teacher->id, "test", ["mcp:write"]);
        try {
            service::workflow($ready, $otheridentity);
            $this->fail("The draft of a different marker was finalized.");
        } catch (api_exception $exception) {
            $this->assertSame("rubric_draft_not_found", $exception->machinecode);
        }
        $this->assertEquals(\gradingform_instance::INSTANCE_STATUS_INCOMPLETE,
            $DB->get_field("grading_instances", "status", ["id" => $draft["gradinginstanceid"]]));
        $this->assertEquals(-1, $DB->get_field("assign_grades", "grade", [
            "assignment" => $module->id, "userid" => $args["userid"],
        ]));
    }

    /**
     * An invalid selection may not create a grade or a draft.
     */
    public function test_incomplete_rubric_is_rejected_before_mutation(): void {
        global $DB;
        [$module, $identity, $args] = $this->fixture();
        array_pop($args["criteria"]);
        $args["finalize"] = true;
        try {
            service::rubric_draft($args, $identity);
            $this->fail("An incomplete rubric was finalized.");
        } catch (api_exception $exception) {
            $this->assertSame("invalid_rubric_criteria", $exception->machinecode);
        }
        $this->assertFalse($DB->record_exists("assign_grades", ["assignment" => $module->id]));
        $this->assertFalse($DB->record_exists("grading_instances", ["raterid" => $identity->userid]));
    }
}
