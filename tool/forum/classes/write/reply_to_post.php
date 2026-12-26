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
 * reply_to_post.php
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
use dml_exception;
use local_mcp\exception\api_exception;
use local_mcp\security\input_guard;
use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\base_tool;

/**
 * Reply to an existing discussion post as the authenticated Moodle user.
 */
final class reply_to_post extends base_tool {
    /**
     * get_name
     *
     * @return string
     */
    public function get_name(): string {
        return 'forum_reply_to_post';
    }

    /**
     * get_title
     *
     * @return string
     */
    public function get_title(): string {
        return 'Forum: reply to post';
    }

    /**
     * get_description
     *
     * @return string
     */
    public function get_description(): string {
        return 'Reply to an existing discussion post as the authenticated Moodle user.';
    }

    /**
     * get_required_capability
     *
     * @return string
     */
    public function get_required_capability(): string {
        return 'mod/forum:replypost';
    }

    /**
     * get_input_schema
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema(['postid' => ['type' => 'integer', 'minimum' => 1], 'message' => ['type' => 'string', 'minLength' => 1], 'subject' => ['type' => 'string']], ['postid', 'message']);
    }

    /**
     * resolve_context
     *
     * @param array $arguments
     * @return context
     * @throws coding_exception
     * @throws dml_exception
     */
    public function resolve_context(array $arguments): context {
        global $DB;
        $post = input_guard::record("forum_posts", (int)$arguments["postid"], "post_not_found");
        $discussion = input_guard::record("forum_discussions", (int)$post->discussion, "discussion_not_found");
        return input_guard::instance("forum", (int)$discussion->forum, (int)$discussion->course);
    }

    /**
     * Validate the same target before issuing a confirmation and before writing.
     *
     * @param array $arguments Tool arguments.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        [$parent, $discussion, $forum, $course, $context] = $this->validate_target($arguments, $identity);
        return parent::preview($arguments, $identity) + preview_labels::course($course) + [
            'cmid' => (int)$context->instanceid,
            'forumid' => (int)$forum->id,
            'forumname' => preview_labels::label($forum->name, $context),
            'discussionid' => (int)$discussion->id,
            'discussionname' => preview_labels::label($discussion->name, $context),
            'postsubject' => preview_labels::label($parent->subject, $context),
        ];
    }

    /**
     * @return array Authorized forum target.
     */
    private function validate_target(array $arguments, authenticated_identity $identity): array {
        global $CFG, $USER;
        if ((int)$USER->id !== $identity->userid) {
            throw new api_exception('permission_denied', 403);
        }
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        $parent = input_guard::record("forum_posts", (int)$arguments["postid"], "post_not_found");
        $discussion = input_guard::record("forum_discussions", (int)$parent->discussion, "discussion_not_found");
        $forum = input_guard::record("forum", (int)$discussion->forum, "forum_not_found");
        if ((int)$discussion->course !== (int)$forum->course) {
            throw new api_exception('permission_denied', 403);
        }
        $context = input_guard::instance("forum", (int)$forum->id, (int)$discussion->course);
        [$course, $cm] = get_course_and_cm_from_cmid((int)$context->instanceid, 'forum');
        if (!$cm->uservisible) {
            throw new api_exception('permission_denied', 403);
        }
        $context = context_module::instance($cm->id);
        if (!forum_user_can_see_post($forum, $discussion, $parent, $USER, $cm)
            || !forum_user_can_post($forum, $discussion, $USER, $cm, $course, $context)) {
            throw new api_exception('permission_denied', 403);
        }
        return [$parent, $discussion, $forum, $course, $context];
    }

    /**
     * execute
     *
     * @param array $arguments
     * @param authenticated_identity $identity
     * @return int[]
     * @throws coding_exception
     * @throws dml_exception
     * @throws api_exception
     */
    public function execute(array                  $arguments,
                            authenticated_identity $identity): array {
        [$parent, $discussion] = $this->validate_target($arguments, $identity);
        $post = (object)[
            'discussion' => $discussion->id, 'parent' => $parent->id,
            'subject' => clean_param($arguments['subject'] ?? ('Re: ' . $parent->subject), PARAM_TEXT),
            'message' => clean_text($arguments['message'], FORMAT_HTML),
            'messageformat' => FORMAT_HTML, 'messagetrust' => 0, 'itemid' => 0,
            'mailnow' => 0, 'attachments' => 0,
        ];
        $id = forum_add_new_post($post, null);
        return ['postid' => (int)$id, 'discussionid' => (int)$discussion->id];
    }
}
