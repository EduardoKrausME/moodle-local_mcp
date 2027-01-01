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
 * Guard administrative account operations exposed through MCP.
 *
 * @package   local_mcp
 * @copyright 2027 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\security;

use context_user;
use local_mcp\exception\api_exception;
use moodle_url;
use stdClass;

/**
 * Keep protected Moodle accounts and site administrator membership outside MCP writes.
 */
final class account_guard {
    /**
     * Native page for editing an existing account.
     *
     * @param int $userid User ID.
     * @return string
     */
    public static function edit_url(int $userid): string {
        return (new moodle_url('/user/editadvanced.php', ['id' => $userid]))->out(false);
    }

    /**
     * Native page for adding and removing site administrators.
     *
     * @return string
     */
    public static function administrators_url(): string {
        return (new moodle_url('/admin/roles/admins.php'))->out(false);
    }

    /**
     * Authorize account mutations against the connected identity and current target.
     *
     * @param int $userid User ID.
     * @param authenticated_identity $identity Connected user.
     * @return stdClass
     */
    public static function target(int $userid, authenticated_identity $identity): stdClass {
        global $DB;
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0]);
        if (!$user) {
            throw new api_exception('permission_denied', 403);
        }
        capability_guard::check('moodle/user:update', context_user::instance($userid, MUST_EXIST), $identity->userid);
        if (is_siteadmin($userid)) {
            throw new api_exception('permission_denied', 403, '', [
                'edit_url' => self::edit_url($userid),
                'site_admins_url' => self::administrators_url(),
            ], 'Site administrator accounts cannot be changed through MCP. Manage them in Moodle.');
        }
        if (isguestuser($user) || is_mnet_remote_user($user)) {
            throw new api_exception('permission_denied', 403);
        }
        return $user;
    }

    /**
     * Identify explicit attempts to set administrator membership in unsupported input.
     * No such fields are accepted by the public tool schemas.
     *
     * @param string $tool Tool name.
     * @param array $arguments Tool arguments.
     * @return bool
     */
    public static function administrator_assignment_requested(string $tool, array $arguments): bool {
        if ($tool === 'set_site_config') {
            if (is_array($arguments['settings'] ?? null)) {
                foreach ($arguments['settings'] as $setting) {
                    if (is_array($setting) && ($setting['name'] ?? null) === 'siteadmins') {
                        return true;
                    }
                }
            }
            return false;
        }
        if (!in_array($tool, ['create_user', 'update_user'], true)) {
            return false;
        }
        foreach (['siteadmin', 'siteadmins', 'administrator', 'admin', 'isadmin', 'is_admin', 'is_siteadmin'] as $field) {
            if (array_key_exists($field, $arguments)) {
                return true;
            }
        }
        $roles = $arguments['roles'] ?? [];
        if (!is_array($roles)) {
            $roles = [$roles];
        }
        $roles[] = $arguments['role'] ?? null;
        foreach ($roles as $role) {
            if (is_string($role) && in_array(strtolower(trim($role)),
                    ['admin', 'administrator', 'siteadmin', 'site administrator'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Reject administrator membership changes even if a caller bypasses schema validation.
     *
     * @param string $tool Tool name.
     * @param array $arguments Tool arguments.
     * @return void
     */
    public static function require_no_administrator_assignment(string $tool, array $arguments): void {
        if (self::administrator_assignment_requested($tool, $arguments)) {
            throw new api_exception('permission_denied', 403, '', [
                'site_admins_url' => self::administrators_url(),
            ], 'Site administrators can only be appointed or removed in Moodle.');
        }
    }
}
