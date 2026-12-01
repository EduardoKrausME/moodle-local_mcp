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
 * diagnostics_test.php
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\diagnostics;
use local_mcp\exception\api_exception;
use stdClass;

/**
 * Test safe and useful PHP error_log diagnostic formats.
 *
 * @covers \local_mcp\diagnostics
 */
final class diagnostics_test extends advanced_testcase {

    /**
     * Check that diagnostic logging is disabled by default and uses a plugin setting.
     *
     * @return void
     */
    public function test_debug_logging_requires_explicit_plugin_setting(): void {
        $this->resetAfterTest();

        unset_config('debuglevel', 'local_mcp');
        unset_config('debuglogging', 'local_mcp');
        unset_config('logmessages', 'local_mcp');
        $this->assertFalse(diagnostics::enabled());

        foreach ([0 => false, 1 => true, 2 => true, 3 => false, -1 => false, 'invalid' => false] as $level => $enabled) {
            set_config('debuglevel', $level, 'local_mcp');
            $this->assertSame($enabled, diagnostics::enabled());
        }
    }

    /**
     * All legacy combinations retain their effective level and obsolete settings are removed.
     *
     * @return void
     */
    public function test_migrate_legacy_debug_settings(): void {
        $this->resetAfterTest();

        foreach ([[0, 0, 0], [0, 1, 0], [1, 0, 1], [1, 1, 2]] as [$events, $messages, $level]) {
            unset_config('debuglevel', 'local_mcp');
            set_config('debuglogging', $events, 'local_mcp');
            set_config('logmessages', $messages, 'local_mcp');
            $this->assertSame($level, diagnostics::level());
            diagnostics::migrate_legacy_settings();
            $this->assertSame((string)$level, (string)get_config('local_mcp', 'debuglevel'));
            $this->assertFalse(get_config('local_mcp', 'debuglogging'));
            $this->assertFalse(get_config('local_mcp', 'logmessages'));
            diagnostics::migrate_legacy_settings();
            $this->assertSame($level, diagnostics::level());
        }

        set_config('debuglevel', 0, 'local_mcp');
        set_config('debuglogging', 1, 'local_mcp');
        set_config('logmessages', 1, 'local_mcp');
        diagnostics::migrate_legacy_settings();
        $this->assertSame(diagnostics::LEVEL_OFF, diagnostics::level());
    }

    /**
     * test_structured_milestone_includes_request_id_and_approved_metadata
     *
     * @return void
     */
    public function test_structured_milestone_includes_request_id_and_approved_metadata(): void {
        $log = diagnostics::format('INFO', 'tools_listed', [
            'method' => 'tools/list',
            'userid' => 2,
            'count' => 25,
            'catalog_sha256' => str_repeat('a', 64),
            'args_keys' => ['shortname', 'summary', 'image_base64'],
            'secret_key' => 'do not log me',
        ]);
        $this->assertStringStartsWith('[local_mcp] ', $log);
        $decoded = json_decode(substr($log, strlen('[local_mcp] ')), true);
        $this->assertIsArray($decoded);
        $this->assertSame('tools_listed', $decoded['event']);
        $plugin = new stdClass();
        require(__DIR__ . '/../version.php');
        $this->assertSame($plugin->release, $decoded['version']);
        $this->assertSame($plugin->version, $decoded['build']);
        $this->assertSame(str_repeat('a', 64), $decoded['catalog_sha256']);
        $this->assertSame('INFO', $decoded['level']);
        $this->assertSame('tools/list', $decoded['method']);
        $this->assertSame(2, $decoded['userid']);
        $this->assertSame(25, $decoded['count']);
        $this->assertSame(['shortname', 'summary', 'image_base64'], $decoded['args_keys']);
        $this->assertSame(12, strlen($decoded['request']));
        $this->assertArrayNotHasKey('secret_key', $decoded);
    }

    /**
     * test_cover_upload_logs_contain_only_safe_metadata
     *
     * @return void
     */
    public function test_cover_upload_logs_contain_only_safe_metadata(): void {
        $log = diagnostics::format('WARNING', 'course_image_download_finished', [
            'courseid' => 39,
            'source' => 'https_url',
            'phase' => 'download',
            'download_status' => 403,
            'download_bytes' => 0,
            'image_url' => 'https://example.org/secret.png?token=sensitive',
            'image_base64' => str_repeat('Z', 200),
            'confirmation_token' => 'mcp_confirm_' . str_repeat('B', 32),
        ]);
        $record = json_decode(substr($log, strlen('[local_mcp] ')), true);
        $this->assertSame(39, $record['courseid']);
        $this->assertSame('download', $record['phase']);
        $this->assertSame(403, $record['download_status']);
        $this->assertSame(0, $record['download_bytes']);
        $this->assertArrayNotHasKey('image_url', $record);
        $this->assertArrayNotHasKey('image_base64', $record);
        $this->assertArrayNotHasKey('confirmation_token', $record);
    }

    /**
     * test_scrubs_tokens_urls_html_base64_and_newlines
     *
     * @return void
     */
    public function test_scrubs_tokens_urls_html_base64_and_newlines(): void {
        $token = 'mcp_' . str_repeat('A', 42);
        $binary = str_repeat('Q', 160);
        $log = diagnostics::format('ERROR', 'exception', [
            'message' => "Bearer {$token} https://example.com/server.php?toke={$token}"
                . " <h1>secret</h1> {$binary}\nInjected",
        ]);
        $this->assertStringNotContainsString($token, $log);
        $this->assertStringNotContainsString('https://example.com', $log);
        $this->assertStringNotContainsString($binary, $log);
        $this->assertStringNotContainsString('<h1>', $log);
        $this->assertStringNotContainsString("\n", $log);
        $this->assertStringContainsString('[redacted]', $log);
    }

    /**
     * Confirm stack frames and rejection reasons are emitted without credentials.
     *
     * @return void
     */
    public function test_stack_trace_is_bounded_and_scrubbed(): void {
        $token = 'mcp_at_' . str_repeat('X', 32);
        $log = diagnostics::format('WARNING', 'exception', [
            'reason' => 'missing_authorization_header',
            'trace' => array_merge(
                ['http.php:97 local_mcp\\protocol\\http::bearer ' . $token],
                array_fill(0, 12, 'mcp_server.php:88 local_mcp\\protocol\\mcp_server->handle')
            ),
        ]);
        $record = json_decode(substr($log, strlen('[local_mcp] ')), true);
        $this->assertSame('missing_authorization_header', $record['reason']);
        $this->assertCount(8, $record['trace']);
        $this->assertStringNotContainsString($token, $log);
    }

    /**
     * test_handles_exception_without_exposing_confirmation_details
     *
     * @return void
     */
    public function test_handles_exception_without_exposing_confirmation_details(): void {
        $error = new api_exception('confirmation_required', 409, '',
            ['confirmation_token' => 'mcp_confirm_' . str_repeat('B', 32)]);
        $line = diagnostics::format('WARNING', 'exception', [
            'error_class' => get_class($error),
            'error_code' => $error->machinecode,
            'httpstatus' => $error->httpstatus,
        ]);
        $decoded = json_decode(substr($line, strlen('[local_mcp] ')), true);
        $this->assertSame('confirmation_required', $decoded['error_code']);
        $this->assertSame(409, $decoded['httpstatus']);
        $this->assertArrayNotHasKey('confirmation_token', $decoded);
    }
}
