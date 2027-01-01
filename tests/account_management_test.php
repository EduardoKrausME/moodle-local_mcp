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
 * Test authorization of account and administrator management.
 *
 * @package   local_mcp
 * @copyright 2027 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use context_system;
use local_mcp\exception\api_exception;
use local_mcp\protocol\mcp_server;
use local_mcp\security\account_guard;
use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\create_user;
use local_mcp\write\tool\set_site_config;
use local_mcp\write\tool\suspend_user;
use local_mcp\write\tool\update_user;
use moodle_url;

/**
 * Account operations must respect their protected targets before and after confirmation.
 *
 * @covers \local_mcp\security\account_guard
 * @covers \local_mcp\write\tool\update_user
 * @covers \local_mcp\write\tool\suspend_user
 * @covers \local_mcp\write\tool\create_user
 * @covers \local_mcp\write\tool\set_site_config
 * @covers \local_mcp\protocol\mcp_server
 */
final class account_management_test extends advanced_testcase {
    /**
     * Create a real system manager and two Moodle site administrators.
     *
     * @return array
     */
    private function fixture(): array {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $admin = get_admin();
        $secondadmin = $generator->create_user(['auth' => 'manual']);
        $manager = $generator->create_user();
        $ordinary = $generator->create_user(['auth' => 'manual']);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($roleid, $manager->id, context_system::instance()->id);
        set_config('siteadmins', $CFG->siteadmins . ',' . $secondadmin->id);
        $this->assertTrue(is_siteadmin($admin->id));
        $this->assertTrue(is_siteadmin($secondadmin->id));
        $this->assertFalse(is_siteadmin($manager->id));
        $this->assertTrue(has_capability('moodle/user:update', \context_user::instance($admin->id), $manager->id));
        return [$admin, $secondadmin, $manager, $ordinary];
    }

    /**
     * Invoke the normal write confirmation flow with a real user and token scope.
     *
     * @param string $tool Tool name.
     * @param array $args Tool arguments.
     * @param authenticated_identity $identity Acting user.
     * @return array
     */
    private function call_tool(string $tool, array $args, authenticated_identity $identity): array {
        $server = new mcp_server('write');
        $call = new \ReflectionMethod(mcp_server::class, 'call_tool');
        if (PHP_VERSION_ID < 80100) {
            $call->setAccessible(true);
        }
        return $call->invoke($server, $tool, $args, [], $identity, 'account-management-test-access');
    }

    /**
     * Set the acting Moodle session and matching MCP identity.
     *
     * @param object $user User record.
     * @param array $scopes OAuth scopes.
     * @return authenticated_identity
     */
    private function actor(object $user, array $scopes = ['mcp:write']): authenticated_identity {
        $this->setUser($user);
        return new authenticated_identity((int)$user->id, 'test', $scopes);
    }

    /**
     * Verify permission denial, optionally including the native links.
     *
     * @param callable $action Operation under test.
     * @param int|null $targetid Protected account if applicable.
     * @return api_exception
     */
    private function assert_denied(callable $action, ?int $targetid = null): api_exception {
        try {
            $action();
            $this->fail('A prohibited account operation was accepted.');
        } catch (api_exception $exception) {
            $this->assertSame('permission_denied', $exception->machinecode);
            $this->assertSame(403, $exception->httpstatus);
            if ($targetid !== null) {
                $this->assertSame((new moodle_url('/user/editadvanced.php', ['id' => $targetid]))->out(false),
                    $exception->details['edit_url']);
                $this->assertSame((new moodle_url('/admin/roles/admins.php'))->out(false),
                    $exception->details['site_admins_url']);
            }
            return $exception;
        }
    }

    /**
     * Managers and administrators cannot change any field of a site administrator.
     */
    public function test_all_administrator_profile_updates_are_blocked(): void {
        global $DB;
        [$admin, $secondadmin, $manager] = $this->fixture();
        $tool = new update_user();
        $requests = [
            ['email' => 'updated@example.invalid'],
            ['firstname' => 'Updated'],
            ['lastname' => 'Other'],
            ['password' => 'Valid!Pass123456'],
            ['firstname' => 'Updated', 'email' => 'updated@example.invalid', 'password' => 'Valid!Pass123456'],
        ];
        $beforetokens = $DB->count_records('local_mcp_confirm');
        foreach ([$manager, $admin, $secondadmin] as $actor) {
            $identity = $this->actor($actor);
            foreach ([$admin, $secondadmin] as $target) {
                $before = $DB->get_record('user', ['id' => $target->id], '*', MUST_EXIST);
                foreach ($requests as $changes) {
                    $args = ['userid' => (int)$target->id] + $changes;
                    $this->assert_denied(fn() => $this->call_tool('update_user', $args, $identity), (int)$target->id);
                    $this->assert_denied(fn() => $tool->execute($args, $identity), (int)$target->id);
                }
                $this->assertEquals($before, $DB->get_record('user', ['id' => $target->id], '*', MUST_EXIST));
            }
        }
        $this->assertEquals($beforetokens, $DB->count_records('local_mcp_confirm'));
    }

    /**
     * Site administrators cannot be suspended, and ordinary managers cannot suspend themselves or the guest account.
     */
    public function test_protected_accounts_cannot_be_suspended(): void {
        global $DB;
        [$admin, $secondadmin, $manager] = $this->fixture();
        $tool = new suspend_user();
        $beforetokens = $DB->count_records('local_mcp_confirm');
        foreach ([$admin, $manager, $secondadmin] as $actor) {
            $identity = $this->actor($actor);
            foreach ([$admin, $secondadmin] as $target) {
                $args = ['userid' => (int)$target->id];
                $this->assert_denied(fn() => $this->call_tool('suspend_user', $args, $identity), (int)$target->id);
                $this->assert_denied(fn() => $tool->execute($args, $identity), (int)$target->id);
                $this->assertEquals(0, $DB->get_field('user', 'suspended', ['id' => $target->id]));
            }
        }
        $identity = $this->actor($manager);
        foreach ([$manager->id, guest_user()->id] as $userid) {
            $args = ['userid' => (int)$userid];
            $this->assert_denied(fn() => $this->call_tool('suspend_user', $args, $identity));
            $this->assert_denied(fn() => $tool->execute($args, $identity));
            $this->assertEquals(0, $DB->get_field('user', 'suspended', ['id' => $userid]));
        }
        $this->assertEquals($beforetokens, $DB->count_records('local_mcp_confirm'));
    }

    /**
     * Previously approved writes must fail if their target has since become a site administrator.
     */
    public function test_promotion_after_preview_invalidates_account_changes(): void {
        global $CFG, $DB;
        [, , $manager, $target] = $this->fixture();
        $identity = $this->actor($manager);
        $update = ['userid' => (int)$target->id, 'email' => 'changed@example.invalid'];
        $suspend = ['userid' => (int)$target->id];
        $updatepending = $this->call_tool('update_user', $update, $identity);
        $suspendpending = $this->call_tool('suspend_user', $suspend, $identity);
        $this->assertTrue($updatepending['confirmation_required']);
        $this->assertTrue($suspendpending['confirmation_required']);
        $before = $DB->get_record('user', ['id' => $target->id], '*', MUST_EXIST);
        set_config('siteadmins', $CFG->siteadmins . ',' . $target->id);
        $this->assertTrue(is_siteadmin($target->id));
        $this->assert_denied(fn() => $this->call_tool('update_user',
            $update + ['confirmation_token' => $updatepending['confirmation_token']], $identity), (int)$target->id);
        $this->assert_denied(fn() => $this->call_tool('suspend_user',
            $suspend + ['confirmation_token' => $suspendpending['confirmation_token']], $identity), (int)$target->id);
        $this->assertEquals($before, $DB->get_record('user', ['id' => $target->id], '*', MUST_EXIST));
    }

    /**
     * A manager with the native capability can still edit and suspend ordinary accounts.
     */
    public function test_manager_can_update_and_suspend_ordinary_account(): void {
        global $DB;
        [, , $manager, $target] = $this->fixture();
        $identity = $this->actor($manager);
        $update = ['userid' => (int)$target->id, 'firstname' => 'Updated', 'email' => 'updated@example.invalid'];
        $pending = $this->call_tool('update_user', $update, $identity);
        $this->assertTrue($pending['confirmation_required']);
        $this->assertSame($target->firstname, $DB->get_field('user', 'firstname', ['id' => $target->id]));
        $result = $this->call_tool('update_user', $update + ['confirmation_token' => $pending['confirmation_token']], $identity);
        $this->assertTrue($result['updated']);
        $this->assertSame('Updated', $DB->get_field('user', 'firstname', ['id' => $target->id]));
        $this->assertSame('updated@example.invalid', $DB->get_field('user', 'email', ['id' => $target->id]));

        $args = ['userid' => (int)$target->id];
        $pending = $this->call_tool('suspend_user', $args, $identity);
        $this->assertTrue($pending['confirmation_required']);
        $this->assertFalse($pending['preview']['already_suspended']);
        $this->assertEquals(0, $DB->get_field('user', 'suspended', ['id' => $target->id]));
        $sink = $this->redirectEvents();
        $result = $this->call_tool('suspend_user', $args + ['confirmation_token' => $pending['confirmation_token']], $identity);
        $this->assertTrue($result['suspended']);
        $this->assertEquals(1, $DB->get_field('user', 'suspended', ['id' => $target->id]));
        $events = array_filter($sink->get_events(), static function($event) {
            return $event instanceof \core\event\user_updated;
        });
        $this->assertCount(1, $events);
        $sink->close();
        $pending = $this->call_tool('suspend_user', $args, $identity);
        $this->assertTrue($pending['preview']['already_suspended']);
        $this->assertTrue($this->call_tool('suspend_user',
            $args + ['confirmation_token' => $pending['confirmation_token']], $identity)['suspended']);
    }

    /**
     * Administrator membership remains outside closed write schemas and direct calls.
     */
    public function test_no_administrator_assignment_and_native_management_link(): void {
        global $CFG, $DB;
        [$admin, , , $target] = $this->fixture();
        $identity = $this->actor($admin);
        $link = (new moodle_url('/admin/roles/admins.php'))->out(false);
        $beforeadmins = $CFG->siteadmins;
        $beforeusers = $DB->count_records('user');
        $beforetokens = $DB->count_records('local_mcp_confirm');
        $cases = [
            [new create_user(), [
                'username' => 'newaccounttest', 'firstname' => 'New', 'lastname' => 'Account',
                'email' => 'newaccount@example.invalid', 'siteadmin' => true,
            ]],
            [new update_user(), ['userid' => (int)$target->id, 'siteadmin' => true]],
            [new set_site_config(), ['settings' => [['name' => 'siteadmins', 'value' => (string)$target->id]]]],
        ];
        foreach ($cases as [$tool, $args]) {
            $this->assertStringContainsString($link, $tool->get_description());
            try {
                $this->call_tool($tool->get_name(), $args, $identity);
                $this->fail('The closed write schema accepted administrator membership.');
            } catch (api_exception $exception) {
                $this->assertSame('invalid_params', $exception->machinecode);
                $this->assertSame($link, $exception->details['site_admins_url']);
            }
            $this->assertSame($link, $this->assert_denied(fn() => $tool->preview($args, $identity))->details['site_admins_url']);
            $this->assertSame($link, $this->assert_denied(fn() => $tool->execute($args, $identity))->details['site_admins_url']);
        }
        $this->assertSame($beforeadmins, $CFG->siteadmins);
        $this->assertFalse(is_siteadmin($target->id));
        $this->assertEquals($beforeusers, $DB->count_records('user'));
        $this->assertEquals($beforetokens, $DB->count_records('local_mcp_confirm'));
    }

    /**
     * Account links do not bypass the native capability or OAuth write scope.
     */
    public function test_capability_and_write_scope_remain_required(): void {
        global $DB;
        [$admin, , $manager, $ordinary] = $this->fixture();
        $args = ['userid' => (int)$admin->id, 'firstname' => 'Changed'];
        $identity = $this->actor($ordinary);
        $exception = $this->assert_denied(fn() => $this->call_tool('update_user', $args, $identity));
        $this->assertArrayNotHasKey('edit_url', $exception->details);
        $this->assert_denied(fn() => (new update_user())->execute($args, $identity));
        $identity = $this->actor($manager, ['mcp:read']);
        try {
            $this->call_tool('update_user', $args, $identity);
            $this->fail('An identity without mcp:write was allowed to update a user.');
        } catch (api_exception $exception) {
            $this->assertSame('insufficient_scope', $exception->machinecode);
        }
        $this->assertSame($admin->firstname, $DB->get_field('user', 'firstname', ['id' => $admin->id]));
    }
}
