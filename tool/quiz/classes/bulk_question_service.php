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
 * Atomic planning and execution of multiple question attachments.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_quiz;

use local_mcp\compat;
use local_mcp\exception\api_exception;
use local_mcp\extension\manager;
use local_mcp\question\bank_service;
use local_mcp\security\authenticated_identity;
use local_mcp\security\confirmation_service;
use local_mcp\security\input_guard;

/** Plans are read-only, deterministic and revalidated under ordered locks. */
final class bulk_question_service {
    /** @var int Maximum number of attachments across the entire request. */
    private const MAX_QUESTIONS = 100;

    /**
     * Validate shape and bounds before acquiring any locks.
     *
     * @param array $a Arguments.
     * @return array
     */
    private static function groups(array $a): array {
        $groups = $a['quizzes'] ?? null;
        if (!is_array($groups) || !compat::is_list($groups) || !$groups || count($groups) > self::MAX_QUESTIONS) {
            throw new api_exception('invalid_params', 400);
        }
        $seen = [];
        $total = 0;
        foreach ($groups as $group) {
            if (!is_array($group) || empty($group['cmid']) || !is_int($group['cmid']) || $group['cmid'] < 1 ||
                    !isset($group['questions']) || !is_array($group['questions']) ||
                    !compat::is_list($group['questions']) || !$group['questions']) {
                throw new api_exception('invalid_params', 400);
            }
            if (isset($seen[$group['cmid']])) {
                throw new api_exception('invalid_params', 400, '', ['cmid' => $group['cmid']]);
            }
            $seen[$group['cmid']] = true;
            $total += count($group['questions']);
            if ($total > self::MAX_QUESTIONS) {
                throw new api_exception('invalid_params', 400);
            }
            foreach ($group['questions'] as $question) {
                if (!is_array($question) || !isset($question['questionid']) ||
                        !is_int($question['questionid']) || $question['questionid'] < 1) {
                    throw new api_exception('invalid_params', 400);
                }
            }
        }
        return $groups;
    }

    /**
     * Apply every extension's restrictions to both the batch and individual action.
     *
     * @param array $a Batch arguments.
     * @param array $item Individual arguments.
     * @param authenticated_identity $identity Acting user.
     * @return void
     */
    private static function authorize(array $a, array $item, authenticated_identity $identity): void {
        $context = input_guard::module($item['cmid'], 'quiz');
        foreach (manager::access_policies() as $policy) {
            foreach (['bulk_quiz_add_questions' => $a, 'quiz_add_question' => $item] as $tool => $args) {
                if (!$policy->tool_visible($identity->userid, $tool, true)) {
                    throw new api_exception('permission_denied', 403);
                }
                $policy->authorize_tool($identity->userid, $tool, true, $context, $args);
            }
        }
    }

    /**
     * Hash persisted grade rows without returning student information or loading every grade into memory.
     *
     * @param string $table Table name (internal constant).
     * @param array $conditions Conditions.
     * @return string
     */
    private static function rows_hash(string $table, array $conditions): string {
        global $DB;
        $hash = hash_init('sha256');
        $rows = $DB->get_recordset($table, $conditions, 'id ASC');
        try {
            foreach ($rows as $row) {
                hash_update($hash, json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
            }
        } finally {
            $rows->close();
        }
        return hash_final($hash);
    }

    /**
     * Fingerprint the settings, original slots, sections, references and existing quiz grade data.
     * Only the sum of marks and technical modification time may change.
     *
     * @param int $quizid Quiz instance.
     * @param array $slotids Original slots.
     * @return string
     */
    private static function protected_hash(int $quizid, array $slotids): string {
        global $DB;
        $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
        unset($quiz->sumgrades, $quiz->timemodified);
        $slots = array_intersect_key($DB->get_records('quiz_slots', ['quizid' => $quizid], 'slot ASC'),
            array_fill_keys($slotids, true));
        $references = [];
        foreach (['question_references', 'question_set_references'] as $table) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            foreach ($slots as $slot) {
                $references[$table][] = self::rows_hash($table, [
                    'component' => 'mod_quiz', 'questionarea' => 'slot', 'itemid' => $slot->id,
                ]);
            }
        }
        $gradeitems = $DB->get_records('grade_items', ['courseid' => $quiz->course,
            'itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quizid], 'id ASC');
        $grades = [];
        foreach ($gradeitems as $gradeitem) {
            $grades[] = self::rows_hash('grade_grades', ['itemid' => $gradeitem->id]);
        }
        return hash('sha256', json_encode([
            $quiz, array_values($slots), $references, array_values($gradeitems), $grades,
            self::rows_hash('quiz_grades', ['quiz' => $quizid]),
            self::rows_hash('quiz_sections', ['quizid' => $quizid]),
            quiz_service::layout_hash($quizid, $slotids),
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /**
     * Construct the entire plan without modifying the quizzes or their questions.
     *
     * @param array $a Arguments.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public static function plan(array $a, authenticated_identity $identity): array {
        global $DB;
        $groups = self::groups($a);
        $attachment = new question_attachment_service();
        $quizzes = [];
        $total = 0;
        foreach ($groups as $group) {
            $cmid = $group['cmid'];
            [$quiz, $cm] = quiz_service::target($cmid, $identity, 'mod/quiz:manage');
            $quizid = (int)$quiz->id;
            $layout = quiz_service::layout_hash($quizid);
            if (isset($group['expected_layout_sha256'])) {
                quiz_service::verify_layout($quizid, $group['expected_layout_sha256']);
            }
            $slots = $DB->get_records('quiz_slots', ['quizid' => $quizid], 'slot ASC');
            $slotids = array_map('intval', array_keys($slots));
            $lastpage = 1;
            $count = 0;
            $sum = 0.0;
            foreach ($slots as $slot) {
                if ((int)$slot->page > $lastpage) {
                    $lastpage = (int)$slot->page;
                    $count = 1;
                } else {
                    $count++;
                }
                $sum += (float)$slot->maxmark;
            }
            $initialsum = $sum;
            $entries = [];
            $questions = [];
            foreach ($group['questions'] as $question) {
                $item = ['cmid' => $cmid, 'expected_layout_sha256' => $layout] + $question;
                self::authorize($a, $item, $identity);
                $row = $attachment->preview($item, $identity);
                $entry = $row['questionbankentryid'];
                if (isset($entries[$entry])) {
                    throw new api_exception('question_already_in_quiz', 409, '', [
                        'cmid' => $cmid, 'questionid' => $row['questionid'],
                    ]);
                }
                $entries[$entry] = true;
                $page = question_attachment_service::resolve_page($row['page'], $lastpage, $count,
                    (int)$quiz->questionsperpage);
                // Inserting before the tail could renumber existing slots or sections.
                if ($page < $lastpage || ($count === 0 && $page !== 1)) {
                    throw new api_exception('invalid_params', 400, '', [
                        'cmid' => $cmid, 'questionid' => $row['questionid'],
                    ], get_string('bulkappendonly', 'mcptool_quiz'));
                }
                $count = $page === $lastpage ? $count + 1 : 1;
                $lastpage = $page;
                $sum += $row['maxmark'];
                if (round($sum, 5) > 99999.99999) {
                    throw new api_exception('invalid_params', 400);
                }
                $row['effective_page'] = $page;
                $row['index'] = $total++;
                $questions[] = $row;
            }
            $quizzes[] = [
                'cmid' => $cmid, 'quizid' => $quizid, 'courseid' => (int)$cm->course,
                'layout_sha256' => $layout, 'protected_sha256' => self::protected_hash($quizid, $slotids),
                'original_slotids' => $slotids, 'before_count' => count($slots),
                'after_count' => count($slots) + count($questions), 'before_sumgrades' => round($initialsum, 5),
                'after_sumgrades' => round($sum, 5), 'grade' => (float)$quiz->grade,
                'questions' => $questions,
            ];
        }
        $plan = ['operation' => 'bulk_quiz_add_questions', 'atomic' => true,
            'requested' => $total, 'quiz_count' => count($quizzes), 'quizzes' => $quizzes];
        $plan['plan_sha256'] = confirmation_service::args_hash($plan);
        if (isset($a['expected_plan_sha256']) && !hash_equals($a['expected_plan_sha256'], $plan['plan_sha256'])) {
            throw new api_exception('quiz_layout_changed', 409);
        }
        return $plan;
    }

    /**
     * Acquire the same locks used by individual operations in numeric CMID order.
     *
     * @param array $ids Ordered CMIDs.
     * @param int $index Current lock index.
     * @param callable $operation Callback.
     * @return array
     */
    private static function locked(array $ids, int $index, callable $operation): array {
        if ($index === count($ids)) {
            return $operation();
        }
        return quiz_service::with_lock('cm_' . $ids[$index], static function() use ($ids, $index, $operation): array {
            return self::locked($ids, $index + 1, $operation);
        });
    }

    /**
     * Execute the full confirmed plan under one database transaction.
     *
     * @param array $a Arguments.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public static function execute(array $a, authenticated_identity $identity): array {
        $ids = array_column(self::groups($a), 'cmid');
        sort($ids, SORT_NUMERIC);
        return self::locked($ids, 0, static function() use ($a, $identity): array {
            global $DB;
            // Authorize and validate under the locks before opening the transaction.
            $plan = self::plan($a, $identity);
            $transaction = $DB->start_delegated_transaction();
            try {
                $attachment = new question_attachment_service();
                $results = [];
                $layouts = [];
                foreach ($plan['quizzes'] as $i => $quiz) {
                    $layout = $quiz['layout_sha256'];
                    foreach ($quiz['questions'] as $j => $row) {
                        $item = ['cmid' => $quiz['cmid'], 'expected_layout_sha256' => $layout,
                            'expected_bankentryid' => $row['questionbankentryid'],
                            'expected_question_sha256' => $row['question_sha256']] + $a['quizzes'][$i]['questions'][$j];
                        try {
                            self::authorize($a, $item, $identity);
                            $result = $attachment->execute_locked($item, $identity);
                            if ($result['page'] !== $row['effective_page'] ||
                                    $result['effective_questionid'] !== $row['effective_questionid'] ||
                                    $result['effective_version'] !== $row['effective_version'] ||
                                    $result['version_policy'] !== $row['version_policy'] ||
                                    $result['maxmark'] !== $row['maxmark']) {
                                throw new api_exception('quiz_layout_changed', 409);
                            }
                        } catch (api_exception $failure) {
                            throw new api_exception($failure->machinecode, $failure->httpstatus, '', [
                                'index' => $row['index'], 'cmid' => $quiz['cmid'],
                                'questionid' => $row['questionid'], 'atomic' => true,
                            ], $failure->get_public_message());
                        }
                        $layout = $result['layout_sha256'];
                        $results[] = ['index' => $row['index'], 'status' => 'added'] + $result;
                    }
                    $layouts[$quiz['cmid']] = $layout;
                }
                // Verify all targets again before committing any part of the batch.
                foreach ($plan['quizzes'] as $quiz) {
                    $quizid = $quiz['quizid'];
                    quiz_service::verify_layout($quizid, $layouts[$quiz['cmid']]);
                    if (!hash_equals($quiz['protected_sha256'],
                            self::protected_hash($quizid, $quiz['original_slotids'])) ||
                            (int)$DB->count_records('quiz_slots', ['quizid' => $quizid]) !== $quiz['after_count'] ||
                            abs((float)$DB->get_field('quiz', 'sumgrades', ['id' => $quizid], MUST_EXIST)
                                - $quiz['after_sumgrades']) > 0.000001 ||
                            quiz_has_attempts($quizid)) {
                        throw new api_exception('quiz_layout_changed', 409, '', ['cmid' => $quiz['cmid'], 'atomic' => true]);
                    }
                    foreach ($quiz['questions'] as $row) {
                        if (!hash_equals($row['question_sha256'], quiz_compat::question_hash(
                                bank_service::row($row['questionid']), bank_service::row($row['effective_questionid'])))) {
                            throw new api_exception('question_version_conflict', 409, '', [
                                'cmid' => $quiz['cmid'], 'questionid' => $row['questionid'], 'atomic' => true,
                            ]);
                        }
                    }
                }
                $transaction->allow_commit();
                return ['atomic' => true, 'requested' => $plan['requested'], 'added_count' => count($results),
                    'quiz_count' => $plan['quiz_count'], 'plan_sha256' => $plan['plan_sha256'], 'items' => $results,
                    'layouts' => $layouts];
            } catch (\Throwable $failure) {
                $transaction->rollback($failure);
            }
        });
    }
}
