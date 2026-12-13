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
 * Regression tests for atomic quiz question batches.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\question\bank_service;
use local_mcp\security\authenticated_identity;
use mcptool_quiz\quiz_compat;
use mcptool_quiz\quiz_service;
use mcptool_quiz\write\add_question;
use mcptool_quiz\write\bulk_add_questions;
use mcptool_quiz\write\create_activity;

/**
 * Exercise native attachments and the real MCP confirmation dispatcher.
 *
 * @covers \mcptool_quiz\bulk_question_service
 * @covers \mcptool_quiz\question_attachment_service
 * @covers \mcptool_quiz\write\bulk_add_questions
 * @covers \local_mcp\protocol\mcp_server
 */
final class bulk_quiz_add_questions_test extends advanced_testcase {
    /**
     * Build a native ungraded quiz and its bank.
     *
     * @param authenticated_identity $identity Acting admin.
     * @param string $name Fixture name.
     * @param int $count Questions to create.
     * @return array
     */
    private function fixture(authenticated_identity $identity, string $name, int $count = 3): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $category = bank_service::create_category([
            'contextid' => \context_course::instance($course->id)->id, 'parentid' => 0, 'name' => $name,
        ], $identity);
        $questions = [];
        for ($i = 0; $i < $count; $i++) {
            $questions[] = bank_service::save([
                'categoryid' => $category['id'], 'qtype' => 'multichoice', 'name' => $name . ' Q' . $i,
                'questiontext' => '<p>Question?</p>',
                'answers' => [['text' => 'Correct', 'fraction' => 1], ['text' => 'Incorrect', 'fraction' => 0]],
            ], $identity);
        }
        $quiz = (new create_activity())->execute([
            'courseid' => (int)$course->id, 'sectionnum' => 0, 'name' => $name, 'grade' => 0, 'visible' => false,
        ], $identity);
        $DB->set_field('quiz', 'questionsperpage', 1, ['id' => $quiz['instanceid']]);
        return [$course, $quiz, $questions];
    }

    /**
     * Call the real dispatcher rather than bypassing confirmation.
     *
     * @param array $args Tool arguments.
     * @param authenticated_identity $identity Acting user.
     * @param array $params MCP options.
     * @return array
     */
    private function dispatch(array $args, authenticated_identity $identity, array $params = []): array {
        $server = new \local_mcp\protocol\mcp_server('write');
        $call = new \ReflectionMethod(\local_mcp\protocol\mcp_server::class, 'call_tool');
        $call->setAccessible(true);
        return $call->invoke($server, 'bulk_quiz_add_questions', $args, $params, $identity, 'bulk-quiz-test-access');
    }

    /**
     * One approval appends across courses, preserves the original slot and grade, and cannot be replayed.
     */
    public function test_confirmed_multi_course_batch(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $identity = new authenticated_identity($USER->id, 'test', ['mcp:write']);
        [$course, $first, $questions] = $this->fixture($identity, 'First');
        [$othercourse, $second, $otherquestions] = $this->fixture($identity, 'Second');
        $existing = (new add_question())->execute([
            'cmid' => $first['cmid'], 'questionid' => $questions[0]['questionid'], 'page' => 1, 'maxmark' => 1,
        ], $identity);
        $oldslot = $DB->get_record('quiz_slots', ['id' => $existing['slotid']], '*', MUST_EXIST);
        $args = ['quizzes' => [
            ['cmid' => $second['cmid'], 'questions' => [
                ['questionid' => $otherquestions[0]['questionid'], 'page' => 1, 'maxmark' => 1],
                ['questionid' => $otherquestions[1]['questionid'], 'page' => 2, 'maxmark' => 2],
            ]],
            ['cmid' => $first['cmid'], 'expected_layout_sha256' => quiz_service::layout_hash($first['instanceid']),
                'questions' => [
                    ['questionid' => $questions[1]['questionid'], 'maxmark' => 1],
                    ['questionid' => $questions[2]['questionid'], 'maxmark' => 1.5],
                ]],
        ]];
        if (quiz_compat::supports_fixed_versions()) {
            $args['quizzes'][0]['questions'][1]['version'] = $otherquestions[1]['version'];
        }
        $dry = $this->dispatch($args, $identity, ['dry_run' => true]);
        $this->assertTrue($dry['dry_run']);
        $this->assertSame(4, $dry['preview']['requested']);
        $this->assertSame([2, 3], array_column($dry['preview']['quizzes'][1]['questions'], 'effective_page'));
        $pending = $this->dispatch($args, $identity);
        $this->assertTrue($pending['confirmation_required']);
        $this->assertSame($dry['preview']['plan_sha256'], $pending['preview']['plan_sha256']);
        $this->assertEquals(1, $DB->count_records('quiz_slots', ['quizid' => $first['instanceid']]));
        $this->assertEquals(0, $DB->count_records('quiz_slots', ['quizid' => $second['instanceid']]));
        $confirmed = $args + ['confirmation_token' => $pending['confirmation_token']];
        $result = $this->dispatch($confirmed, $identity);
        $this->assertSame(4, $result['added_count']);
        $this->assertTrue($result['atomic']);
        $this->assertSame([1, 2, 2, 3], array_column($result['items'], 'page'));
        $this->assertEquals($oldslot, $DB->get_record('quiz_slots', ['id' => $existing['slotid']]));
        $this->assertEquals(3.5, $DB->get_field('quiz', 'sumgrades', ['id' => $first['instanceid']]));
        $this->assertEquals(3, $DB->get_field('quiz', 'sumgrades', ['id' => $second['instanceid']]));
        foreach ([$first, $second] as $quiz) {
            $this->assertEquals(0, $DB->get_field('quiz', 'grade', ['id' => $quiz['instanceid']]));
            $this->assertEquals(0, $DB->count_records('grade_items', [
                'itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quiz['instanceid'],
            ]));
        }
        if (quiz_compat::supports_fixed_versions()) {
            $this->assertSame('fixed', $result['items'][1]['version_policy']);
            $this->assertSame($otherquestions[1]['version'], $result['items'][1]['effective_version']);
            $this->assertSame('latest', $result['items'][0]['version_policy']);
        }
        try {
            $this->dispatch($confirmed, $identity);
            $this->fail('A used confirmation was accepted.');
        } catch (api_exception $e) {
            $this->assertContains($e->machinecode, ['confirmation_expired', 'question_already_in_quiz', 'quiz_layout_changed']);
        }
        $this->assertEquals(3, $DB->count_records('quiz_slots', ['quizid' => $first['instanceid']]));
        $this->assertEquals(2, $DB->count_records('quiz_slots', ['quizid' => $second['instanceid']]));
    }

    /**
     * State changes in a secondary target invalidate the entire approval.
     */
    public function test_secondary_quiz_change_invalidates_confirmation(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $identity = new authenticated_identity($USER->id, 'test', ['mcp:write']);
        [$course, $first, $questions] = $this->fixture($identity, 'A', 1);
        [$othercourse, $second, $otherquestions] = $this->fixture($identity, 'B', 1);
        $args = ['quizzes' => [
            ['cmid' => $first['cmid'], 'questions' => [['questionid' => $questions[0]['questionid']]]],
            ['cmid' => $second['cmid'], 'questions' => [['questionid' => $otherquestions[0]['questionid']]]],
        ]];
        $pending = $this->dispatch($args, $identity);
        $DB->set_field('quiz', 'questionsperpage', 2, ['id' => $second['instanceid']]);
        try {
            $this->dispatch($args + ['confirmation_token' => $pending['confirmation_token']], $identity);
            $this->fail('A stale secondary quiz was accepted.');
        } catch (api_exception $e) {
            $this->assertSame('confirmation_expired', $e->machinecode);
            $this->assertSame('arguments_mismatch', $e->details['reason']);
        }
        foreach ([$first, $second] as $quiz) {
            $this->assertEquals(0, $DB->count_records('quiz_slots', ['quizid' => $quiz['instanceid']]));
        }
    }

    /**
     * Duplicates, aggregate overflow and attempts to insert before the tail are rejected before writes.
     */
    public function test_invalid_batches_do_not_write(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $identity = new authenticated_identity($USER->id, 'test', ['mcp:write']);
        [$course, $quiz, $questions] = $this->fixture($identity, 'Invalid', 3);
        $one = ['questionid' => $questions[0]['questionid']];
        $two = ['questionid' => $questions[1]['questionid']];
        $bad = [
            [[$one, $one], 'question_already_in_quiz'],
            [[['maxmark' => 50000] + $one, ['maxmark' => 50000] + $two], 'invalid_params'],
            [array_fill(0, 101, $one), 'invalid_params'],
        ];
        foreach ($bad as [$items, $code]) {
            try {
                (new bulk_add_questions())->preview(['quizzes' => [
                    ['cmid' => $quiz['cmid'], 'questions' => $items],
                ]], $identity);
                $this->fail('Invalid batch accepted.');
            } catch (api_exception $e) {
                $this->assertSame($code, $e->machinecode);
            }
        }
        $this->assertEquals(0, $DB->count_records('quiz_slots', ['quizid' => $quiz['instanceid']]));
        (new add_question())->execute(['cmid' => $quiz['cmid'], 'page' => 1] + $one, $identity);
        (new add_question())->execute(['cmid' => $quiz['cmid'], 'page' => 2] + $two, $identity);
        try {
            (new bulk_add_questions())->preview(['quizzes' => [
                ['cmid' => $quiz['cmid'], 'questions' => [['questionid' => $questions[2]['questionid'], 'page' => 1]]],
            ]], $identity);
            $this->fail('Insertion before existing slots accepted.');
        } catch (api_exception $e) {
            $this->assertSame('invalid_params', $e->machinecode);
        }
        $this->assertEquals(2, $DB->count_records('quiz_slots', ['quizid' => $quiz['instanceid']]));
    }

    /**
     * A teacher with access to the first course cannot use a batch to modify another course.
     */
    public function test_each_course_requires_permission(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $identity = new authenticated_identity($USER->id, 'test', ['mcp:write']);
        [$course, $first, $questions] = $this->fixture($identity, 'Allowed', 1);
        [$othercourse, $second, $otherquestions] = $this->fixture($identity, 'Forbidden', 1);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        $teacheridentity = new authenticated_identity($teacher->id, 'test', ['mcp:write']);
        $args = ['quizzes' => [
            ['cmid' => $first['cmid'], 'questions' => [['questionid' => $questions[0]['questionid']]]],
            ['cmid' => $second['cmid'], 'questions' => [['questionid' => $otherquestions[0]['questionid']]]],
        ]];
        // The first target alone must be allowed, so the rejection genuinely tests the second context.
        $preview = (new bulk_add_questions())->preview(['quizzes' => [$args['quizzes'][0]]], $teacheridentity);
        $this->assertSame(1, $preview['requested']);
        try {
            (new bulk_add_questions())->preview($args, $teacheridentity);
            $this->fail('A foreign course was accepted.');
        } catch (api_exception $e) {
            $this->assertSame('permission_denied', $e->machinecode);
        }
        foreach ([$first, $second] as $quiz) {
            $this->assertEquals(0, $DB->count_records('quiz_slots', ['quizid' => $quiz['instanceid']]));
        }
    }

    /**
     * The payload order is part of the approved state; adding another item must require a new token.
     */
    public function test_confirmation_rejects_changed_payload(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $identity = new authenticated_identity($USER->id, 'test', ['mcp:write']);
        [$course, $quiz, $questions] = $this->fixture($identity, 'Tamper', 2);
        $args = ['quizzes' => [
            ['cmid' => $quiz['cmid'], 'questions' => [['questionid' => $questions[0]['questionid']]]],
        ]];
        $pending = $this->dispatch($args, $identity);
        $args['quizzes'][0]['questions'][] = ['questionid' => $questions[1]['questionid']];
        try {
            $this->dispatch($args + ['confirmation_token' => $pending['confirmation_token']], $identity);
            $this->fail('Changed payload accepted.');
        } catch (api_exception $e) {
            $this->assertSame('confirmation_expired', $e->machinecode);
            $this->assertSame('arguments_mismatch', $e->details['reason']);
        }
        $this->assertEquals(0, $DB->count_records('quiz_slots', ['quizid' => $quiz['instanceid']]));
    }
}
