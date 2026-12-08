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
 * Test protocol message logging.
 *
 * @package local_mcp
 * @copyright 2026 Eduardo Kraus
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\protocol\http;
use local_mcp\protocol\message_logger;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * Test request/response logging without exposing credentials.
 *
 * @covers \local_mcp\protocol\message_logger
 * @covers \local_mcp\protocol\http
 */
final class message_logger_test extends advanced_testcase {
    /**
     * A diagnostic failure disables tracing without replacing the original response.
     *
     * @return void
     */
    public function test_optional_trace_failure_is_contained(): void {
        $method = new ReflectionMethod(http::class, 'optional_trace');
        $method->setAccessible(true);
        $property = new ReflectionProperty(http::class, 'tracemessages');
        $property->setAccessible(true);
        $previous = $property->getValue();
        try {
            $property->setValue(null, true);
            $method->invoke(null, static function() {
                throw new RuntimeException('Optional diagnostic failure');
            });
            $this->assertFalse($property->getValue());
        } finally {
            $property->setValue(null, $previous);
        }
    }

    /**
     * Body tracing requires the explicit messages level.
     *
     * @return void
     */
    public function test_body_tracing_requires_messages_level(): void {
        $this->resetAfterTest();

        unset_config('debuglevel', 'local_mcp');
        unset_config('debuglogging', 'local_mcp');
        unset_config('logmessages', 'local_mcp');
        $this->assertFalse(message_logger::enabled());

        foreach ([0 => false, 1 => false, 2 => true, 3 => false, -1 => false, 'invalid' => false] as $level => $enabled) {
            set_config('debuglevel', $level, 'local_mcp');
            $this->assertSame($enabled, message_logger::enabled());
        }

        // A stale legacy opt-in cannot override an explicitly selected level.
        set_config('debuglogging', 1, 'local_mcp');
        set_config('logmessages', 1, 'local_mcp');
        set_config('debuglevel', 1, 'local_mcp');
        $this->assertFalse(message_logger::enabled());
    }

    /**
     * @return void
     */
    public function test_initialize_logs_server_version(): void {
        $lines = message_logger::format('outgoing', 'server', [
            'result' => ['serverInfo' => ['version' => '1.3.20']],
        ], 200);
        $this->assertCount(1, $lines);
        $result = json_decode(substr($lines[0], strlen('[local_mcp] ')), true);
        $this->assertSame('outgoing', $result['direction']);
        $this->assertSame(200, $result['httpstatus']);
        $this->assertSame('1.3.20', $result['payload']['result']['serverInfo']['version']);
    }

    /**
     * @return void
     */
    public function test_redacts_secrets_and_embedded_json(): void {
        $token = 'mcp_at_' . str_repeat('x', 40);
        $confirm = 'mcp_confirm_' . str_repeat('z', 40);
        $lines = message_logger::format('incoming', 'server', [
            'method' => 'tools/call',
            'params' => ['arguments' => [
                'shortname' => 'COURSE-001',
                'confirmation_token' => $confirm,
                'password' => 'sensitive-value',
                'image_base64' => str_repeat('A', 200),
            ]],
            'content' => [['type' => 'text', 'text' => json_encode([
                'authorization' => 'Bearer ' . $token,
                'confirmation_token' => $confirm,
            ])]],
        ]);
        $combined = implode("\n", $lines);
        $this->assertStringContainsString('COURSE-001', $combined);
        $this->assertStringNotContainsString($confirm, $combined);
        $this->assertStringNotContainsString($token, $combined);
        $this->assertStringNotContainsString('sensitive-value', $combined);
        $this->assertStringNotContainsString(str_repeat('A', 200), $combined);
    }

    /**
     * @return void
     */
    public function test_large_tool_list_is_split_and_correlated(): void {
        $lines = message_logger::format('outgoing', 'server', [
            'result' => ['tools' => array_fill(0, 200, [
                'name' => 'get_course', 'description' => str_repeat('description ', 15),
            ])],
        ], 200);
        $this->assertGreaterThan(1, count($lines));
        $first = json_decode(substr($lines[0], strlen('[local_mcp] ')), true);
        $last = json_decode(substr(end($lines), strlen('[local_mcp] ')), true);
        $this->assertSame($first['request'], $last['request']);
        $this->assertSame(count($lines), $last['part']);
        $this->assertSame(count($lines), $first['parts']);
        $this->assertFalse($first['truncated']);
    }

    /**
     * A full catalog must survive both the old 64-part and 4096-byte text limits.
     *
     * @return void
     */
    public function test_full_tool_catalog_can_be_reassembled(): void {
        $description = str_repeat('Descrição completa do conteúdo. ', 200) . ' FINAL mcp_create_activity';
        $payload = ['result' => ['tools' => array_fill(0, 400, [
            'name' => 'mcp_create_activity',
            'description' => $description,
        ])]];
        $lines = message_logger::format('outgoing', 'server', $payload, 200);
        $this->assertGreaterThan(64, count($lines));
        $json = '';
        foreach ($lines as $index => $line) {
            $record = json_decode(substr($line, strlen('[local_mcp] ')), true);
            $this->assertSame($index + 1, $record['part']);
            $this->assertSame(count($lines), $record['parts']);
            $this->assertFalse($record['truncated']);
            $json .= $record['payload_fragment'];
        }
        $this->assertGreaterThan(448000, strlen($json));
        $this->assertSame($record['message_bytes'], strlen($json));
        $this->assertSame($payload, json_decode($json, true));
    }

    /**
     * Tool names must remain visible while generated credentials are masked.
     *
     * @return void
     */
    public function test_tool_names_and_free_text_credentials(): void {
        $secrets = [
            'mcp_at_' . str_repeat('A', 43),
            'mcp_rt_' . str_repeat('B', 64),
            'mcp_code_' . str_repeat('C', 43),
            'mcp_confirm_' . str_repeat('D', 43),
            'mcp_' . str_repeat('E', 43),
        ];
        $lines = message_logger::format('outgoing', 'server', [
            'name' => 'mcp_create_activity',
            'description' => 'mcp_save_content ' . implode(' ', $secrets),
        ], 200);
        $log = implode("\n", $lines);
        $this->assertStringContainsString('mcp_create_activity', $log);
        $this->assertStringContainsString('mcp_save_content', $log);
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }
        $event = diagnostics::format('INFO', 'tool_call', ['tool' => 'mcp_create_activity']);
        $this->assertStringContainsString('mcp_create_activity', $event);
    }

    /**
     * Alternative password field names must be redacted in tool arguments and JSON text.
     */
    public function test_password_variants_are_redacted_in_nested_payloads(): void {
        $newpassword = 'ReallySecret!12—value';
        $lines = message_logger::format('incoming', 'server', [
            'params' => ['arguments' => [
                'newpassword' => $newpassword,
                'passwordconfirmation' => $newpassword,
                'nested' => ['oldpassword' => $newpassword],
            ]],
            'content' => [['type' => 'text', 'text' => json_encode([
                'newpassword' => $newpassword,
                'passwordconfirmation' => $newpassword,
            ])]],
        ]);
        $serialized = implode("\n", $lines);
        $this->assertStringNotContainsString($newpassword, $serialized);
        $this->assertStringContainsString('[REDACTED]', $serialized);
    }

    /**
     * GIFT payloads must never disclose question content or answer keys in protocol traces.
     */
    public function test_gift_payload_is_replaced_with_diagnostic_metadata(): void {
        $gift = "::Private question::Example? {=Private correct answer ~Private distractor}";
        $lines = message_logger::format('incoming', 'server', [
            'method' => 'tools/call',
            'params' => ['name' => 'import_gift_question_bank', 'arguments' => [
                'courseid' => 12, 'cmid' => 118,
                'gift' => $gift,
            ]],
            'content' => [['type' => 'text', 'text' => json_encode(['gift' => $gift])]],
        ]);
        $log = implode("\n", $lines);
        $this->assertStringNotContainsString('Private question', $log);
        $this->assertStringNotContainsString('Private correct answer', $log);
        $this->assertStringNotContainsString('Private distractor', $log);
        $this->assertStringContainsString('import_gift_question_bank', $log);
        $this->assertStringContainsString('GIFT omitted; bytes=' . strlen($gift), $log);
        $this->assertStringContainsString(hash('sha256', $gift), $log);
    }

    /**
     * Host metadata and app source must not leak into diagnostic logs.
     */
    public function test_app_metadata_and_html_are_omitted(): void {
        $meta = ["openai/userLocation" => ["city" => "Private city"], "openai/session" => "private-session",
            "openai/subject" => "private-subject", "openai/organization" => "private-org",
            "openai/userAgent" => "private-agent", "nested" => ["arbitrary" => "private-extra"]];
        $lines = message_logger::format("outgoing", "server", [
            "params" => ["_meta" => $meta],
            "result" => ["contents" => [["uri" => "ui://local-mcp/workflow-next",
                "mimeType" => "text/html;profile=mcp-app", "text" => "<script>private-app-source</script>",
                "_meta" => $meta]],
                "content" => [["type" => "text", "text" => json_encode(["_meta" => $meta])],
                    ["type" => "text", "text" => json_encode([["_meta" => $meta]])]]],
        ], 200);
        $log = implode("\n", $lines);
        $this->assertStringNotContainsString("private-", $log);
        $this->assertStringNotContainsString("Private city", $log);
        $this->assertStringContainsString("metadata omitted", $log);
        $this->assertStringContainsString("UI HTML omitted", $log);
        $this->assertStringContainsString("ui://local-mcp/workflow-next", $log);
    }
}
