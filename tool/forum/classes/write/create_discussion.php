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
 * create_discussion.php
 *
 * @package   mcptool_forum
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mcptool_forum\write;

use coding_exception;
use context;
use local_mcp\write\preview_labels;
use context_module;
use core\exception\moodle_exception;
use dml_exception;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\base_tool;
use moodle_url;

/**
 * Create a new topic in a standard forum after an explicit confirmation.
 */
final class create_discussion extends base_tool {
    /**
     * get_name
     *
     * @return string
     */
    public function get_name(): string {
        return 'forum_create_discussion';
    }

    /**
     * get_title
     *
     * @return string
     */
    public function get_title(): string {
        return 'Forum: create discussion';
    }

    /**
     * get_description
     *
     * @return string
     */
    public function get_description(): string {
        return 'Create a new topic in a standard forum after an explicit confirmation.';
    }

    /**
     * get_required_capability
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'mod/forum:startdiscussion';
    }

    /**
     * get_input_schema
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(['cmid' => ['type' => 'integer', 'minimum' => 1], 'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'message' => ['type' => 'string', 'minLength' => 1], 'groupid' => ['type' => 'integer', 'minimum' => -1]], ['cmid', 'subject', 'message']);
    }

    /**
     * resolve_context
     *
     * @param array $arguments
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return context_module::instance((int)$arguments['cmid'], MUST_EXIST);
    }

    /**
     * Validate the same target before issuing a confirmation and before writing.
     *
     * @param array $arguments Tool arguments.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        [$forum, $groupid, $course, $context, $group] = $this->validate_target($arguments, $identity);
        $arguments['groupid'] = $groupid;
        return parent::preview($arguments, $identity) + preview_labels::course($course) + [
            'forumid' => (int)$forum->id,
            'forumname' => preview_labels::label($forum->name, $context),
            'groupname' => $group ? preview_labels::label($group->name, $context) : get_string('allparticipants'),
        ];
    }

    /**
     * @return array Authorized forum target.
     */
    private function validate_target(array $arguments, authenticated_identity $identity): array {
        global $DB, $CFG, $USER;
        if ((int)$USER->id !== $identity->userid) {
            throw new api_exception('permission_denied', 403);
        }
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        [$course, $cm] = get_course_and_cm_from_cmid((int)$arguments['cmid'], 'forum');
        if (!$cm->uservisible) {
            throw new api_exception('permission_denied', 403);
        }
        $forum = $DB->get_record('forum', ['id' => $cm->instance], '*', MUST_EXIST);
        $context = context_module::instance($cm->id);
        $groupid = array_key_exists('groupid', $arguments) ? (int)$arguments['groupid']
            : (int)groups_get_activity_group($cm, false);
        $group = null;
        if ($groupid > 0) {
            $group = groups_get_activity_allowed_groups($cm, $identity->userid)[$groupid] ?? null;
            if (!groups_get_activity_groupmode($cm) || !$group) {
                throw new api_exception('permission_denied', 403);
            }
        }
        if (!forum_user_can_post_discussion($forum, $groupid, -1, $cm, $context)) {
            throw new api_exception('permission_denied', 403);
        }
        return [$forum, $groupid, $course, $context, $group];
    }

    /**
     * execute
     *
     * @param array $arguments
     * @param authenticated_identity $identity
     * @return array
     * @throws coding_exception
     * @throws moodle_exception
     * @throws dml_exception
     * @throws api_exception
     */
    public function execute(array                  $arguments,
                            authenticated_identity $identity): array {
        [$forum, $groupid] = $this->validate_target($arguments, $identity);
        $discussion = (object)[
            'forum' => $forum->id, 'course' => $forum->course,
            'name' => clean_param($arguments['subject'], PARAM_TEXT),
            'message' => clean_text($arguments['message'], FORMAT_HTML),
            'messageformat' => FORMAT_HTML, 'messagetrust' => 0,
            'groupid' => $groupid, 'mailnow' => 0, 'timestart' => 0, 'timeend' => 0, 'pinned' => 0,
        ];
        $id = forum_add_discussion($discussion, null, null, $identity->userid);
        return ['discussionid' => (int)$id,
            'url' => (new moodle_url('/mod/forum/discuss.php', ['d' => $id]))->out(false)];
    }
}
