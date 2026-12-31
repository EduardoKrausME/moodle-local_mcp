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
 * Regression tests for the glossary entry tool.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use context_module;
use local_mcp\exception\api_exception;
use local_mcp\protocol\mcp_server;
use local_mcp\security\authenticated_identity;
use mcptool_glossary\write\create_entry;
use mod_glossary\event\entry_created;
use moodle_exception;
use ReflectionMethod;

/**
 * Exercise the actual Moodle glossary API through the MCP confirmation flow.
 *
 * @covers \mcptool_glossary\write\create_entry
 * @covers \local_mcp\protocol\mcp_server
 */
final class glossary_create_entry_test extends advanced_testcase {
    /**
     * An editing teacher can confirm an HTML entry and get its actual ID.
     *
     * @return void
     */
    public function test_teacher_creates_entry_only_after_confirmation(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
        $glossary = $generator->create_module('glossary', [
            'course' => $course->id, 'allowduplicatedentries' => 0, 'defaultapproval' => 0,
        ]);
        $this->setUser($teacher);
        $context = context_module::instance($glossary->cmid);
        $this->assertTrue(has_capability('mod/glossary:write', $context, $teacher->id));
        $this->assertTrue(has_capability('mod/glossary:approve', $context, $teacher->id));
        $identity = new authenticated_identity((int)$teacher->id, 'test', ['mcp:write']);
        $server = new mcp_server('write');
        $call = new ReflectionMethod(mcp_server::class, 'call_tool');
        if (PHP_VERSION_ID < 80100) {
            $call->setAccessible(true);
        }
        $args = [
            'cmid' => (int)$glossary->cmid,
            'concept' => 'MCP glossary concept',
            'definition' => '<p>A definition with <strong>HTML</strong>.</p>',
        ];
        $token = 'test-glossary-confirmation';
        $pending = $call->invoke($server, 'glossary_create_entry', $args, [], $identity, $token);
        $this->assertTrue($pending['confirmation_required']);
        $this->assertSame($args, $pending['preview']['arguments']);
        $this->assertFalse($DB->record_exists('glossary_entries', ['glossaryid' => $glossary->id]));

        $sink = $this->redirectEvents();
        try {
            $result = $call->invoke($server, 'glossary_create_entry',
                $args + ['confirmation_token' => $pending['confirmation_token']], [], $identity, $token);
            $this->assertGreaterThan(0, $result['entryid']);
            $this->assertSame((int)$glossary->cmid, $result['cmid']);
            $this->assertSame((int)$glossary->id, $result['glossaryid']);
            $entry = $DB->get_record('glossary_entries', ['id' => $result['entryid']], '*', MUST_EXIST);
            $this->assertEquals($glossary->id, $entry->glossaryid);
            $this->assertEquals($teacher->id, $entry->userid);
            $this->assertSame($args['concept'], $entry->concept);
            $this->assertSame(clean_text($args['definition'], FORMAT_HTML), $entry->definition);
            $this->assertEquals(FORMAT_HTML, $entry->definitionformat);
            $this->assertEquals(1, $entry->approved);
            $events = array_values(array_filter($sink->get_events(), static function($event) {
                return $event instanceof entry_created;
            }));
            $this->assertCount(1, $events);
            $this->assertEquals($entry->id, $events[0]->objectid);
            $this->assertEquals($teacher->id, $events[0]->userid);
            $this->assertEquals($context->id, $events[0]->contextid);
        } finally {
            $sink->close();
        }

        // A new request with the same concept must still follow the glossary's duplicate policy.
        $pending = $call->invoke($server, 'glossary_create_entry', $args, [], $identity, $token);
        try {
            $call->invoke($server, 'glossary_create_entry',
                $args + ['confirmation_token' => $pending['confirmation_token']], [], $identity, $token);
            $this->fail('A duplicate concept was accepted.');
        } catch (moodle_exception $e) {
            $this->assertSame('errconceptalreadyexists', $e->errorcode);
        }
        $this->assertEquals(1, $DB->count_records('glossary_entries', ['glossaryid' => $glossary->id]));
    }

    /**
     * A student who can contribute entries must still follow native approval settings.
     *
     * @return void
     */
    public function test_student_entry_requires_glossary_approval(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $glossary = $generator->create_module('glossary', ['course' => $course->id, 'defaultapproval' => 0]);
        $this->setUser($student);
        $context = context_module::instance($glossary->cmid);
        $this->assertTrue(has_capability('mod/glossary:write', $context, $student->id));
        $this->assertFalse(has_capability('mod/glossary:approve', $context, $student->id));
        $identity = new authenticated_identity((int)$student->id, 'test', ['mcp:write']);
        $result = (new create_entry())->execute([
            'cmid' => (int)$glossary->cmid, 'concept' => 'Student concept', 'definition' => '<p>Definition</p>',
        ], $identity);
        $entry = $DB->get_record('glossary_entries', ['id' => $result['entryid']], '*', MUST_EXIST);
        $this->assertEquals(0, $entry->approved);
        $this->assertEquals($student->id, $entry->userid);
    }

    /**
     * Invalid or forbidden activity targets cannot receive a confirmation token or a new entry.
     *
     * @return void
     */
    public function test_unavailable_targets_and_revoked_permission_are_rejected(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $other = $generator->create_course();
        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
        $glossary = $generator->create_module('glossary', ['course' => $course->id]);
        $foreign = $generator->create_module('glossary', ['course' => $other->id]);
        $page = $generator->create_module('page', ['course' => $course->id]);
        $this->setUser($teacher);
        $identity = new authenticated_identity((int)$teacher->id, 'test', ['mcp:write']);
        $server = new mcp_server('write');
        $call = new ReflectionMethod(mcp_server::class, 'call_tool');
        if (PHP_VERSION_ID < 80100) {
            $call->setAccessible(true);
        }
        $token = 'test-glossary-permission';
        $content = ['concept' => 'Blocked concept', 'definition' => '<p>Definition</p>'];
        foreach ([(int)$foreign->cmid, (int)$page->cmid, 999999999] as $cmid) {
            try {
                $call->invoke($server, 'glossary_create_entry', ['cmid' => $cmid] + $content, [], $identity, $token);
                $this->fail('An unavailable glossary received a confirmation.');
            } catch (api_exception $e) {
                $this->assertSame('permission_denied', $e->machinecode);
                $this->assertSame(403, $e->httpstatus);
            }
        }
        $args = ['cmid' => (int)$glossary->cmid] + $content;
        $pending = $call->invoke($server, 'glossary_create_entry', $args, [], $identity, $token);
        $this->assertTrue($pending['confirmation_required']);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $context = context_module::instance($glossary->cmid);
        assign_capability('mod/glossary:write', CAP_PROHIBIT, $roleid, $context->id, true);
        $this->setUser($teacher);
        $this->assertFalse(has_capability('mod/glossary:write', $context, $teacher->id));
        try {
            $call->invoke($server, 'glossary_create_entry',
                $args + ['confirmation_token' => $pending['confirmation_token']], [], $identity, $token);
            $this->fail('A revoked write permission was ignored.');
        } catch (api_exception $e) {
            $this->assertSame('permission_denied', $e->machinecode);
            $this->assertSame(403, $e->httpstatus);
        }
        $this->assertFalse($DB->record_exists('glossary_entries', ['glossaryid' => $glossary->id]));
        $this->assertFalse($DB->record_exists('glossary_entries', ['glossaryid' => $foreign->id]));
    }
}
