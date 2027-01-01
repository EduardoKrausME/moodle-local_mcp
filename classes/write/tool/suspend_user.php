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
 * suspend_user.php
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\write\tool;

use context;
use context_user;
use core\user;
use local_mcp\security\account_guard;
use local_mcp\security\authenticated_identity;
use local_mcp\security\input_guard;
use local_mcp\exception\api_exception;

/**
 * Class suspend_user.
 */
final class suspend_user extends base_tool {
    /**
     * Method get_name.
     *
     * @return string Return value.
     */
    public function get_name(): string {
        return 'suspend_user';
    }

    /**
     * Method get_title.
     *
     * @return string Return value.
     */
    public function get_title(): string {
        return 'Suspend user';
    }

    /**
     * Method get_description.
     *
     * @return string Return value.
     */
    public function get_description(): string {
        return 'Suspend a Moodle user account and end its sessions. Site administrators and the connected account '
            . 'cannot be suspended through MCP. Manage administrator membership in Moodle: '
            . account_guard::administrators_url();
    }

    /**
     * Method get_required_capability.
     *
     * @return string Return value.
     */
    public function get_required_capability(): string {
        return 'moodle/user:update';
    }

    /**
     * Method get_input_schema.
     *
     * @return array Return value.
     */
    public function get_input_schema(): array {
        return $this->object_schema(['userid' => ['type' => 'integer', 'minimum' => 1]], ['userid']);
    }

    /**
     * Method resolve_context.
     *
     * @param array $arguments Parameter arguments.
     * @return context Return value.
     */
    public function resolve_context(array $arguments): context {
        $user = input_guard::record("user", (int)$arguments["userid"], "user_not_found");
        if ($user->deleted) {
            throw new api_exception("user_not_found", 404);
        }
        return context_user::instance((int)$user->id, MUST_EXIST);
    }

    /**
     * Check the same target before confirmation and execution.
     *
     * @param array $arguments Tool arguments.
     * @param authenticated_identity $identity Connected user.
     * @return \stdClass
     */
    private function target(array $arguments, authenticated_identity $identity): \stdClass {
        $userid = (int)$arguments['userid'];
        $user = account_guard::target($userid, $identity);
        if ($userid === $identity->userid) {
            throw new api_exception('permission_denied', 403, '', [], 'You cannot suspend your own account.');
        }
        return $user;
    }

    /**
     * Validate the target without changing account data or sessions.
     *
     * @param array $arguments Tool arguments.
     * @param authenticated_identity $identity Connected user.
     * @return array
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        $user = $this->target($arguments, $identity);
        return parent::preview($arguments, $identity) + ['already_suspended' => (bool)$user->suspended];
    }

    /**
     * Suspend an eligible account using the native user API and terminate its sessions.
     *
     * @param array $arguments Tool arguments.
     * @param authenticated_identity $identity Connected user.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/lib.php');
        $target = $this->target($arguments, $identity);
        $userid = (int)$target->id;
        if (empty($target->suspended)) {
            $update = (object)['id' => $userid, 'suspended' => 1];
            if (method_exists(user::class, 'update_user')) {
                user::update_user($update, false);
            } else {
                user_update_user($update, false);
            }
            if (!(int)$DB->get_field('user', 'suspended', ['id' => $userid, 'deleted' => 0], MUST_EXIST)) {
                throw new api_exception('user_update_not_persisted', 500);
            }
        }
        // Moodle 3.10 and 4.0 use the older native session API.
        if (method_exists(\core\session\manager::class, 'destroy_user_sessions')) {
            \core\session\manager::destroy_user_sessions($userid);
        } else {
            \core\session\manager::kill_user_sessions($userid);
        }
        return ['suspended' => true, 'userid' => $userid];
    }
}
