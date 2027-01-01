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
 * Regression tests for automatic enrolment of course creators.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use context_course;
use context_coursecat;
use local_mcp\protocol\mcp_server;
use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\create_course;
use ReflectionMethod;

/**
 * MCP course creation must follow Moodle's standard creator enrolment policy.
 *
 * @covers \local_mcp\write\tool\create_course
 * @covers \local_mcp\write\tool\bulk_create_courses
 * @covers \local_mcp\protocol\mcp_server
 */
final class course_creator_enrolment_test extends advanced_testcase {
    /**
     * Create a user with a role limited to one category.
     *
     * @param int $categoryid Category ID.
     * @param string $role Role shortname.
     * @return authenticated_identity
     */
    private function category_identity(int $categoryid, string $role): authenticated_identity {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => $role], MUST_EXIST);
        role_assign($roleid, $user->id, context_coursecat::instance($categoryid)->id);
        $this->setUser($user);
        return new authenticated_identity((int)$user->id, 'test', ['mcp:write']);
    }

    /**
     * Build arguments valid for both single and batch course creation.
     *
     * @param int $categoryid Category ID.
     * @param string $shortname Course shortname.
     * @return array
     */
    private function course_arguments(int $categoryid, string $shortname): array {
        return [
            'fullname' => 'Creator course ' . $shortname,
            'shortname' => $shortname,
            'categoryid' => $categoryid,
            'summary' => '<p>Course content</p>',
        ];
    }

    /**
     * Invoke the MCP WRITE dispatcher as an authenticated user.
     *
     * @param string $tool Tool name.
     * @param array $arguments Tool arguments.
     * @param authenticated_identity $identity Authenticated user.
     * @return array
     */
    private function call_tool(string $tool, array $arguments, authenticated_identity $identity): array {
        $server = new mcp_server('write');
        $call = new ReflectionMethod(mcp_server::class, 'call_tool');
        if (PHP_VERSION_ID < 80100) {
            $call->setAccessible(true);
        }
        return $call->invoke($server, $tool, $arguments, [], $identity, 'test-course-creator-token');
    }

    /**
     * Check that the configured role and active manual enrolment were actually persisted.
     *
     * @param int $courseid Created course ID.
     * @param int $userid Creator ID.
     * @param int $roleid Configured role ID.
     * @return void
     */
    private function assert_creator_enrolment(int $courseid, int $userid, int $roleid): void {
        global $DB;
        $context = context_course::instance($courseid);
        $this->assertTrue(is_enrolled($context, $userid, '', true));
        $instance = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual'], '*', MUST_EXIST);
        $this->assertTrue($DB->record_exists('user_enrolments', [
            'enrolid' => $instance->id, 'userid' => $userid, 'status' => ENROL_USER_ACTIVE,
        ]));
        $this->assertTrue($DB->record_exists('role_assignments', [
            'contextid' => $context->id, 'userid' => $userid, 'roleid' => $roleid,
        ]));
    }

    /**
     * A category course creator can create a section immediately after confirming a new course.
     *
     * @return void
     */
    public function test_category_creator_can_build_own_course_after_confirmation(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $existing = $generator->create_course(['category' => $category->id]);
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        set_config('creatornewroleid', $roleid);
        $identity = $this->category_identity((int)$category->id, 'coursecreator');
        $existingcontext = context_course::instance($existing->id);
        $this->assertTrue(has_capability('moodle/course:create', context_coursecat::instance($category->id), $identity->userid));
        $this->assertFalse(has_capability('moodle/course:update', $existingcontext, $identity->userid));

        $args = $this->course_arguments((int)$category->id, 'MCP-creator-single');
        $pending = $this->call_tool('create_course', $args, $identity);
        $this->assertTrue($pending['confirmation_required']);
        $this->assertFalse($DB->record_exists('course', ['shortname' => $args['shortname']]));
        $created = $this->call_tool('create_course', $args + [
            'confirmation_token' => $pending['confirmation_token'],
        ], $identity);
        $this->assert_creator_enrolment($created['id'], $identity->userid, $roleid);
        $context = context_course::instance($created['id']);
        $this->assertTrue(has_capability('moodle/course:update', $context, $identity->userid));
        $this->assertFalse(is_enrolled($existingcontext, $identity->userid));
        $this->assertFalse(has_capability('moodle/course:update', $existingcontext, $identity->userid));

        $sectionargs = ['courseid' => $created['id'], 'name' => 'Creator section'];
        $pending = $this->call_tool('create_section', $sectionargs, $identity);
        $this->assertTrue($pending['confirmation_required']);
        $section = $this->call_tool('create_section', $sectionargs + [
            'confirmation_token' => $pending['confirmation_token'],
        ], $identity);
        $this->assertTrue($DB->record_exists('course_sections', [
            'id' => $section['id'], 'course' => $created['id'], 'name' => $sectionargs['name'],
        ]));
    }

    /**
     * Batch creation enrols the creator in every new course, never in a skipped course.
     *
     * @return void
     */
    public function test_batch_enrols_creator_only_in_new_courses(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $existing = $generator->create_course(['category' => $category->id, 'shortname' => 'MCP-existing']);
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        set_config('creatornewroleid', $roleid);
        $identity = $this->category_identity((int)$category->id, 'coursecreator');
        $args = ['courses' => [
            $this->course_arguments((int)$category->id, 'MCP-existing'),
            $this->course_arguments((int)$category->id, 'MCP-batch-a'),
            $this->course_arguments((int)$category->id, 'MCP-batch-b'),
        ]];
        $pending = $this->call_tool('bulk_create_courses', $args, $identity);
        $this->assertTrue($pending['confirmation_required']);
        $this->assertSame(2, $pending['preview']['to_create']);
        $this->assertFalse($DB->record_exists('course', ['shortname' => 'MCP-batch-a']));
        $this->assertFalse($DB->record_exists('course', ['shortname' => 'MCP-batch-b']));
        $result = $this->call_tool('bulk_create_courses', $args + [
            'confirmation_token' => $pending['confirmation_token'],
        ], $identity);
        $this->assertSame(2, $result['created_count']);
        $this->assertSame(1, $result['skipped_count']);
        foreach ($result['created'] as $created) {
            $this->assert_creator_enrolment($created['id'], $identity->userid, $roleid);
        }
        $existingcontext = context_course::instance($existing->id);
        $this->assertFalse(is_enrolled($existingcontext, $identity->userid));
        $this->assertFalse($DB->record_exists('role_assignments', [
            'contextid' => $existingcontext->id, 'userid' => $identity->userid,
        ]));
    }

    /**
     * Administrators can select a role other than editing teacher for course creators.
     *
     * @return void
     */
    public function test_creator_receives_configured_role_not_a_hardcoded_role(): void {
        global $DB;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $editingrole = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        set_config('creatornewroleid', $roleid);
        $identity = $this->category_identity((int)$category->id, 'coursecreator');
        $result = (new create_course())->execute(
            $this->course_arguments((int)$category->id, 'MCP-configured-role'), $identity);
        $this->assert_creator_enrolment($result['id'], $identity->userid, $roleid);
        $this->assertFalse($DB->record_exists('role_assignments', [
            'contextid' => context_course::instance($result['id'])->id,
            'userid' => $identity->userid,
            'roleid' => $editingrole,
        ]));
    }

    /**
     * A disabled creator role must not be replaced with a fallback role.
     *
     * @return void
     */
    public function test_no_enrolment_when_creator_role_is_disabled(): void {
        global $DB;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        set_config('creatornewroleid', 0);
        $identity = $this->category_identity((int)$category->id, 'coursecreator');
        $result = (new create_course())->execute(
            $this->course_arguments((int)$category->id, 'MCP-no-creator-role'), $identity);
        $context = context_course::instance($result['id']);
        $this->assertFalse(is_enrolled($context, $identity->userid));
        $this->assertFalse($DB->record_exists('role_assignments', [
            'contextid' => $context->id, 'userid' => $identity->userid,
        ]));
    }

    /**
     * Category managers already have the required capabilities without enrolment.
     *
     * @return void
     */
    public function test_manager_is_not_enrolled_unnecessarily(): void {
        global $DB;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        set_config('creatornewroleid', $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST));
        $identity = $this->category_identity((int)$category->id, 'manager');
        $result = (new create_course())->execute(
            $this->course_arguments((int)$category->id, 'MCP-manager-course'), $identity);
        $context = context_course::instance($result['id']);
        $this->assertTrue(is_viewing($context, $identity->userid, 'moodle/role:assign'));
        $this->assertFalse(is_enrolled($context, $identity->userid));
    }

    /**
     * Site administrator enrolment follows the Moodle configuration when available.
     *
     * @return void
     */
    public function test_site_administrator_enrolment_setting(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $identity = new authenticated_identity((int)get_admin()->id, 'test', ['mcp:write']);
        $category = $this->getDataGenerator()->create_category();
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        set_config('creatornewroleid', $roleid);
        $hasadminsetting = isset($CFG->enroladminnewcourse);
        set_config('enroladminnewcourse', 0);
        $tool = new create_course();
        $result = $tool->execute($this->course_arguments((int)$category->id, 'MCP-admin-no-enrol'), $identity);
        $this->assertFalse(is_enrolled(context_course::instance($result['id']), $identity->userid));

        if ($hasadminsetting) {
            set_config('enroladminnewcourse', 1);
            $result = $tool->execute($this->course_arguments((int)$category->id, 'MCP-admin-enrol'), $identity);
            $this->assert_creator_enrolment($result['id'], $identity->userid, $roleid);
        }
    }
}
