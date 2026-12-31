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
 * Regression test for sending instant messages through MCP.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use core\event\message_sent;
use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\send_message;

/**
 * Verify that a message is stored and its event is emitted successfully.
 *
 * @covers \local_mcp\write\tool\send_message
 */
final class send_message_test extends advanced_testcase {
    /**
     * Sending a private message must use the site course for the event.
     *
     * @return void
     */
    public function test_teacher_can_send_message_and_receive_message_id(): void {
        global $DB;

        $this->preventResetByRollback();
        $this->resetAfterTest();
        set_config('messaging', 1);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
        $generator->enrol_user($student->id, $course->id, 'student');
        set_user_preference('message_provider_moodle_instantmessage_enabled', 'none', $student);
        $this->setUser($teacher);

        $identity = new authenticated_identity((int)$teacher->id, 'test', ['mcp:write']);
        $tool = new send_message();
        $arguments = [
            'touserid' => (int)$student->id,
            'message' => 'MCP message regression',
        ];
        $conditions = ['useridfrom' => $teacher->id];
        $before = $DB->count_records('messages', $conditions);
        $tool->preview($arguments, $identity);
        $this->assertEquals($before, $DB->count_records('messages', $conditions));

        // Redirect emails, but do not redirect messages: that would skip the real message event.
        $emailsink = $this->redirectEmails();
        $eventsink = $this->redirectEvents();
        try {
            $result = $tool->execute($arguments, $identity);
            $this->assertTrue($result['sent']);
            $this->assertGreaterThan(0, $result['messageid']);
            $this->assertEquals($before + 1, $DB->count_records('messages', $conditions));
            $saved = $DB->get_record('messages', ['id' => $result['messageid']], '*', MUST_EXIST);
            $this->assertEquals($teacher->id, $saved->useridfrom);
            $this->assertSame($arguments['message'], $saved->fullmessage);

            $events = array_values(array_filter($eventsink->get_events(), static function($event) {
                return $event instanceof message_sent;
            }));
            $this->assertCount(1, $events);
            $this->assertEquals($result['messageid'], $events[0]->objectid);
            $this->assertEquals($teacher->id, $events[0]->userid);
            $this->assertEquals($student->id, $events[0]->relateduserid);
            $this->assertEquals(SITEID, $events[0]->other['courseid']);
        } finally {
            $eventsink->close();
            $emailsink->close();
        }
    }
}
