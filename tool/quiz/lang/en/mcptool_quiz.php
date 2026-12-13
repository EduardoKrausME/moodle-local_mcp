<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * English translation.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

$string['pluginname'] = 'Quiz activity MCP tools';
$string['privacy:metadata'] = 'This integration stores no personal data of its own.';
$string['quiz_validate_description'] = 'Evaluate a quiz against a versioned pedagogical profile using read-only audit facts. No settings or attempts are changed.';
$string['quiz_validate_title'] = 'Validate quiz';
$string['quizbusy'] = 'The quiz is busy. Generate a new preview and retry.';
$string['quizcompletioninvalid'] = 'Invalid completion mode or rules. Automatic completion requires view or grade, and grade completion requires a positive grade.';
$string['quizcompletionunavailable'] = 'Completion tracking is not enabled in this course.';
$string['quizduplicatename'] = 'A quiz with this name already exists in the section.';
$string['quizfeedbackbandsinvalid'] = 'Feedback bands require a positive grade and strictly descending, representable percentages below 100, ending at zero.';
$string['quizfeedbackconflict'] = 'Use either a single overall feedback message or graded feedback bands, not both.';
$string['quizgradecompletion'] = 'Grade-based completion must be removed before setting the maximum grade to zero.';
$string['quizgradefeedback'] = 'Explicitly replace or remove existing overall feedback when changing the maximum grade.';
$string['quizgradehistory'] = 'Existing gradebook records or grading rules prevent this maximum-grade change.';
$string['quizgradeinvalid'] = 'The maximum grade must be non-negative and representable at Moodle grade precision.';
$string['quizgradeitemlocked'] = 'The quiz gradebook item is locked. No settings were changed.';
$string['quizgradeupdatefailed'] = 'The native grade update did not produce the expected result.';
$string['quizplanchanged'] = 'The quiz creation plan changed. Generate a new preview.';
$string['quizreviewattemptrequired'] = 'Attempt review during the attempt cannot be disabled.';
$string['quizreviewdeferredduring'] = 'Deferred feedback is unavailable during the attempt.';
$string['quizreviewmarksrequiremax'] = 'Showing marks requires showing maximum marks on this Moodle version.';
$string['quizreviewoptionunsupported'] = 'Unsupported review option: {$a}';
$string['quizreviewoverallfeedbackduring'] = 'Overall feedback cannot be shown during an attempt.';
$string['quizreviewrequiresattempt'] = 'This review option requires attempt review in the same period.';
$string['quizreviewunsupported'] = 'Review periods are unavailable on this Moodle version.';
$string['quizunexpectedgradeitem'] = 'An unexpected gradebook item was created for a zero-grade quiz.';
$string['quizversionnotpersisted'] = 'The requested question version was not persisted.';
$string['quizversionunsupported'] = 'Fixed question versions are not supported on this Moodle version.';
$string['validation_profile_certification'] = 'Certification';
$string['validation_profile_certification_description'] = 'Certification workflow baseline. Time limits, attempt limits, answer disclosure and proctoring remain recommendations unless explicitly required by local policy.';
$string['validation_profile_custom'] = 'Custom';
$string['validation_profile_custom_description'] = 'Caller-defined rules. The institution or assessment owner defines required conditions and recommendations.';
$string['validation_profile_formative'] = 'Formative';
$string['validation_profile_formative_description'] = 'Practice and formative feedback baseline. Recommendations are advisory and may be replaced or extended.';
$string['validation_profile_summative'] = 'Summative';
$string['validation_profile_summative_description'] = 'Graded assessment baseline. Recommendations are advisory and must be aligned with the local assessment design.';
$string['validation_result_fail'] = 'This required condition was not met.';
$string['validation_result_not_checked'] = 'The required data is unavailable or cannot be interpreted on this Moodle version.';
$string['validation_result_pass'] = 'The observed value satisfies this rule.';
$string['validation_result_warning'] = 'This recommendation was not met; review it in the context of the assessment design.';
$string['validation_rule_answers_hidden_while_open_reason'] = 'Keeping answer disclosure controlled while the quiz remains open can reduce unintended sharing.';
$string['validation_rule_answers_hidden_while_open_recommendation'] = 'Review whether correctness and right-answer information should remain hidden while the quiz is open.';
$string['validation_rule_feedback_after_close_reason'] = 'Feedback after the quiz closes may support review and consolidation of learning.';
$string['validation_rule_feedback_after_close_recommendation'] = 'Review whether to provide specific, general or overall feedback after closing.';
$string['validation_rule_finite_attempts_reason'] = 'A finite attempt count may be appropriate for controlled assessments.';
$string['validation_rule_finite_attempts_recommendation'] = 'Confirm the intended attempt policy; zero means unlimited attempts in Moodle.';
$string['validation_rule_positive_grade_reason'] = 'A positive grade may be relevant when the quiz contributes to assessment.';
$string['validation_rule_positive_grade_recommendation'] = 'Confirm whether the quiz should contribute a positive grade to the course gradebook.';
$string['validation_rule_practice_attempts_reason'] = 'Repeated practice may benefit from more than one attempt.';
$string['validation_rule_practice_attempts_recommendation'] = 'If this quiz is intended for practice, consider allowing more than one attempt.';
$string['validation_rule_question_feedback_available_reason'] = 'Specific or general question feedback should be configured in a reachable review period.';
$string['validation_rule_question_feedback_available_recommendation'] = 'Enable attempt review and specific or general feedback immediately after submission or in a later reachable review period.';
$string['validation_rule_questions_present_reason'] = 'A quiz without questions is not ready to be delivered.';
$string['validation_rule_questions_present_recommendation'] = 'Add or select at least one question before delivering the quiz.';
$string['validation_rule_time_limit_reason'] = 'A time limit may be relevant for some certification workflows.';
$string['validation_rule_time_limit_recommendation'] = 'Confirm whether a time limit is required by the institution or assessment design.';

$string['bulkappendonly'] = 'The batch may only append questions at the tail without moving existing slots.';
