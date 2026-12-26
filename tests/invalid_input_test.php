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
 * Regression coverage for MCP negative-input handling and confirmation previews.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;

/**
 * Verify that invalid client arguments never become unexpected internal exceptions.
 *
 * @covers \local_mcp\write\preview_labels
 * @covers \local_mcp\protocol\mcp_server
 * @covers \local_mcp\security\input_guard
 * @covers \local_mcp\question\bank_service
 * @covers \local_mcp\read\tool\get_question
 * @covers \local_mcp\read\tool\get_assignment
 * @covers \local_mcp\read\tool\get_submissions
 * @covers \local_mcp\write\tool\update_question
 * @covers \local_mcp\write\tool\suspend_user
 * @covers \local_mcp\write\tool\grade_submission
 * @covers \mcptool_book\read\get_chapter
 * @covers \mcptool_book\write\update_chapter
 * @covers \mcptool_forum\read\get_posts
 * @covers \mcptool_forum\write\reply_to_post
 * @covers \mcptool_quiz\write\add_question
 */
final class invalid_input_test extends advanced_testcase {
    /**
     * Missing questions, users, chapters and discussion records return API 404 responses.
     */
    public function test_missing_resource_ids_have_stable_error_codes(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $missingid = 999999999;
        $cases = [
            [new \local_mcp\read\tool\get_question(), ["questionid" => $missingid], "question_not_found"],
            [new \local_mcp\write\tool\update_question(), ["questionid" => $missingid], "question_not_found"],
            [new \local_mcp\read\tool\get_assignment(), ["cmid" => $missingid], "activity_not_found"],
            [new \local_mcp\read\tool\get_submissions(), ["cmid" => $missingid], "activity_not_found"],
            [new \local_mcp\write\tool\suspend_user(), ["userid" => $missingid], "user_not_found"],
            [new \mcptool_book\read\get_chapter(), ["chapterid" => $missingid], "chapter_not_found"],
            [new \mcptool_book\write\update_chapter(), ["chapterid" => $missingid], "chapter_not_found"],
            [new \mcptool_forum\read\get_posts(), ["discussionid" => $missingid], "discussion_not_found"],
            [new \mcptool_forum\write\reply_to_post(), ["postid" => $missingid], "post_not_found"],
        ];
        foreach ($cases as [$tool, $arguments, $code]) {
            try {
                $tool->resolve_context($arguments);
                $this->fail($tool->get_name() . " must reject an unknown identifier.");
            } catch (api_exception $e) {
                $this->assertSame($code, $e->machinecode, $tool->get_name());
                $this->assertSame(404, $e->httpstatus, $tool->get_name());
            }
        }
    }

    /**
     * A quiz CMID cannot be used to preview or read assignment grades.
     */
    public function test_assignment_tools_reject_wrong_module_type(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id]);
        foreach ([new \local_mcp\read\tool\get_assignment(),
                  new \local_mcp\read\tool\get_submissions(),
                  new \local_mcp\write\tool\grade_submission()] as $tool) {
            try {
                $tool->resolve_context(["cmid" => (int)$quiz->cmid]);
                $this->fail($tool->get_name() . " must reject a quiz CMID.");
            } catch (api_exception $e) {
                $this->assertSame("activity_not_found", $e->machinecode);
                $this->assertSame(404, $e->httpstatus);
            }
        }
        $identity = new authenticated_identity((int)$USER->id, "test", ["mcp:write"]);
        try {
            (new \local_mcp\write\tool\grade_submission())->preview(
                ["cmid" => (int)$quiz->cmid, "userid" => (int)$USER->id, "grade" => 1], $identity
            );
            $this->fail("A quiz must never produce an assignment grading preview.");
        } catch (api_exception $e) {
            $this->assertSame("activity_not_found", $e->machinecode);
        }
    }

    /**
     * The question must exist before a quiz addition can be approved.
     */
    public function test_quiz_preview_rejects_unknown_question(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module("quiz", ["course" => $course->id]);
        $identity = new authenticated_identity((int)$USER->id, "test", ["mcp:write"]);
        $tool = new \mcptool_quiz\write\add_question();
        try {
            $tool->preview(["cmid" => (int)$quiz->cmid, "questionid" => 999999999], $identity);
            $this->fail("A nonexistent question must not receive an approval preview.");
        } catch (api_exception $e) {
            $this->assertSame("question_not_found", $e->machinecode);
            $this->assertSame(404, $e->httpstatus);
        }
    }

    /**
     * Check the public error fields for both native and guarded context lookups.
     */
    public function test_context_denials_do_not_identify_resources(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $user = $generator->create_user();
        $role = $generator->create_role();
        $coursecontext = \context_course::instance($course->id);
        assign_capability('mod/page:view', CAP_PROHIBIT, $role, $coursecontext->id);
        role_assign($role, $user->id, $coursecontext->id);
        $this->setUser($user);
        $server = new \local_mcp\protocol\mcp_server('server');
        $resolve = new \ReflectionMethod($server, 'authorized_context');
        if (PHP_VERSION_ID < 80100) {
            $resolve->setAccessible(true);
        }
        $expected = new api_exception('permission_denied', 403);
        $read = new \mcptool_page\read\get_content();
        $write = new \local_mcp\write\tool\set_activity_groupmode();
        $guarded = new \local_mcp\read\tool\get_assignment();
        foreach ([$read, $write, $guarded] as $tool) {
            foreach ([(int)$page->cmid, 999999999] as $cmid) {
                try {
                    $resolve->invoke($server, $tool, ['cmid' => $cmid], (int)$user->id, $tool->get_name());
                    $this->fail('Unexpected access to ' . $tool->get_name());
                } catch (api_exception $e) {
                    $this->assertSame($expected->machinecode, $e->machinecode);
                    $this->assertSame(403, $e->httpstatus);
                    $this->assertSame([], $e->details);
                    $this->assertSame($expected->get_public_message(), $e->get_public_message());
                }
            }
        }
        $this->setAdminUser();
        $context = $resolve->invoke($server, $read, ['cmid' => $page->cmid], (int)get_admin()->id, $read->get_name());
        $this->assertSame((int)$page->cmid, (int)$context->instanceid);
    }

    /**
     * Only missing targets and access denials should be masked.
     */
    public function test_context_preserves_validation_and_database_failures(): void {
        $server = new \local_mcp\protocol\mcp_server('read');
        $resolve = new \ReflectionMethod($server, 'authorized_context');
        if (PHP_VERSION_ID < 80100) {
            $resolve->setAccessible(true);
        }
        foreach ([new api_exception('invalid_params', 400), new \dml_read_exception('test', 'SELECT 1', [])] as $failure) {
            $tool = $this->createMock(\local_mcp\read\tool_interface::class);
            $tool->method('resolve_context')->willThrowException($failure);
            try {
                $resolve->invoke($server, $tool, [], 1, 'test');
                $this->fail('Expected resolution to fail.');
            } catch (\Throwable $e) {
                $this->assertSame($failure, $e);
            }
        }
    }

    /** Suspended recipients must not receive messages or enrolments after a valid preview. */
    public function test_revalidate_users_before_writes(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->messaging = 1;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $user = $generator->create_user();
        $identity = new authenticated_identity((int)get_admin()->id, 'test', ['mcp:write']);
        $cases = [
            [new \local_mcp\write\tool\send_message(), ['touserid' => $user->id, 'message' => 'Test']],
            [new \local_mcp\write\tool\enrol_user(), [
                'courseid' => $course->id, 'userid' => $user->id,
                'roleid' => $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST),
            ]],
        ];
        $ctx = \context_course::instance($course->id);
        $DB->insert_record('role_names', [
            'contextid' => $ctx->id, 'roleid' => $cases[1][1]['roleid'], 'name' => 'Course apprentice',
        ]);
        $message = $cases[0][0]->preview($cases[0][1], $identity);
        $this->assertSame($cases[0][1], $message['arguments']);
        $this->assertSame(fullname($user, true), $message['touserfullname']);
        $other = $generator->create_user(['firstname' => $user->firstname, 'lastname' => $user->lastname]);
        $second = $cases[0][0]->preview(['touserid' => $other->id, 'message' => 'Test'], $identity);
        $this->assertSame($message['touserfullname'], $second['touserfullname']);
        $this->assertNotSame($message['arguments']['touserid'], $second['arguments']['touserid']);
        $enrol = $cases[1][0]->preview($cases[1][1], $identity);
        $this->assertSame('Course apprentice', $enrol['rolename']);
        $this->assertSame($course->fullname, $enrol['coursename']);
        $this->assertSame(fullname($user, true), $enrol['userfullname']);
        $this->assertSame((int)$user->id, $enrol['userid']);
        $this->assertFalse($enrol['already_enrolled']);
        foreach ([$message, $enrol] as $preview) {
            $this->assertStringNotContainsString($user->email, json_encode($preview));
            $this->assertArrayNotHasKey('username', $preview);
        }
        $DB->set_field('user', 'suspended', 1, ['id' => $user->id]);
        foreach ($cases as [$tool, $args]) {
            $this->assert_target_denied($tool, $args, $identity);
        }
        $this->assertFalse(is_enrolled(\context_course::instance($course->id), $user->id));
    }

    /** Group selection must belong to this forum, even for users with access to all groups. */
    public function test_forum_rejects_foreign_group(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $other = $generator->create_course();
        $forum = $generator->create_module('forum', ['course' => $course->id, 'groupmode' => SEPARATEGROUPS]);
        $group = $generator->create_group(['courseid' => $other->id]);
        $identity = new authenticated_identity((int)get_admin()->id, 'test', ['mcp:write']);
        $tool = new \mcptool_forum\write\create_discussion();
        $args = ['cmid' => $forum->cmid, 'subject' => 'Test', 'message' => 'Body', 'groupid' => (int)$group->id];
        $this->assert_target_denied($tool, $args, $identity);
        $local = $generator->create_group(['courseid' => $course->id, 'name' => 'Team A']);
        $args['groupid'] = (int)$local->id;
        $preview = $tool->preview($args, $identity);
        $this->assertSame($args, $preview['arguments']);
        $this->assertSame('Team A', $preview['groupname']);
        $this->assertSame($forum->name, $preview['forumname']);
        $this->assertSame($course->fullname, $preview['coursename']);
    }

    /** A deleted parent must not be previewed or receive a reply. */
    public function test_reply_revalidates_parent_visibility(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $forum = $generator->create_module('forum', ['course' => $course->id, 'type' => 'general']);
        $discussion = $generator->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $course->id, 'forum' => $forum->id, 'userid' => get_admin()->id,
        ]);
        $identity = new authenticated_identity((int)get_admin()->id, 'test', ['mcp:write']);
        $tool = new \mcptool_forum\write\reply_to_post();
        $postid = $DB->get_field('forum_discussions', 'firstpost', ['id' => $discussion->id], MUST_EXIST);
        $args = ['postid' => (int)$postid, 'message' => 'Reply'];
        $preview = $tool->preview($args, $identity);
        $this->assertSame($args, $preview['arguments']);
        $this->assertSame($forum->name, $preview['forumname']);
        $this->assertSame($discussion->name, $preview['discussionname']);
        $this->assertSame($DB->get_field('forum_posts', 'subject', ['id' => $postid]), $preview['postsubject']);
        $this->assertArrayNotHasKey('body', $preview);
        $DB->set_field('forum_posts', 'deleted', 1, ['id' => $args['postid']]);
        $this->assert_target_denied($tool, $args, $identity);
    }

    /** A real user ID is not a valid grading target during blind marking. */
    public function test_grading_respects_blind_marking(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $course->id, 'student');
        $assign = $generator->create_module('assign', ['course' => $course->id, 'blindmarking' => 1]);
        $identity = new authenticated_identity((int)get_admin()->id, 'test', ['mcp:write']);
        $args = ['cmid' => $assign->cmid, 'userid' => $user->id, 'grade' => 5];
        $this->assert_target_denied(new \local_mcp\write\tool\grade_submission(), $args, $identity);
    }

    /** Protected profiles must stay anonymous even when a caller already has the user ID. */
    public function test_preview_labels_respect_profile_visibility(): void {
        global $CFG, $USER;
        $this->resetAfterTest();
        $CFG->forceloginforprofiles = 1;
        $user = $this->getDataGenerator()->create_user();
        $context = \context_user::instance($user->id);
        $this->setGuestUser();
        $this->assertNull(\local_mcp\write\preview_labels::user($user, $context, (int)$USER->id));
        $this->setAdminUser();
        $this->assertNull(\local_mcp\write\preview_labels::user($user, $context, (int)$user->id));
    }

    /** A grading preview identifies the activity and student without saving a grade. */
    public function test_grading_and_groupmode_labels(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['fullname' => 'Design & testing', 'groupmodeforce' => 0]);
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $course->id, 'student');
        $assign = $generator->create_module('assign', [
            'course' => $course->id, 'name' => 'Project', 'groupmode' => NOGROUPS, 'grade' => 100,
        ]);
        $identity = new authenticated_identity((int)get_admin()->id, 'test', ['mcp:write']);
        $args = ['cmid' => $assign->cmid, 'userid' => $user->id, 'grade' => 5];
        $grade = (new \local_mcp\write\tool\grade_submission())->preview($args, $identity);
        $this->assertSame('Project', $grade['activityname']);
        $this->assertSame($course->fullname, $grade['coursename']);
        $this->assertSame(fullname($user, true), $grade['userfullname']);
        $this->assertSame(5.0, $grade['grade']);
        $this->assertFalse($DB->record_exists('assign_grades', ['assignment' => $assign->id, 'userid' => $user->id]));
        $mode = (new \local_mcp\write\tool\set_activity_groupmode())->preview([
            'cmid' => $assign->cmid, 'expected_groupmode' => NOGROUPS, 'groupmode' => VISIBLEGROUPS,
        ], $identity);
        $this->assertSame('Project', $mode['activityname']);
        $this->assertSame(get_string('groupsnone'), $mode['old_groupmode_name']);
        $this->assertSame(get_string('groupsvisible'), $mode['new_groupmode_name']);
        $this->assertSame(VISIBLEGROUPS, $mode['new_groupmode']);
    }

    /** Both paths must refuse the target with the same public error. */
    private function assert_target_denied(object $tool, array $args, authenticated_identity $identity): void {
        foreach (['preview', 'execute'] as $method) {
            try {
                $tool->{$method}($args, $identity);
                $this->fail($tool->get_name() . ' allowed ' . $method);
            } catch (api_exception $e) {
                $this->assertSame('permission_denied', $e->machinecode);
                $this->assertSame(403, $e->httpstatus);
                $this->assertSame([], $e->details);
            }
        }
    }
}
