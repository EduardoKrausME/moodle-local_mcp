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
 * OAuth error handling regression tests.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\oauth\authorization_service;
use local_mcp\oauth\client_service;
use local_mcp\oauth\error_handler;
use local_mcp\oauth\resource;
use local_mcp\oauth\token_service;

/**
 * Verify safe failures without weakening OAuth validation.
 */
final class oauth_error_test extends advanced_testcase {
    /**
     * Unknown and disabled clients must return the same structured failure.
     *
     * @covers \local_mcp\oauth\client_service::by_clientid
     * @covers \local_mcp\oauth\token_service::exchange_code
     * @covers \local_mcp\oauth\token_service::refresh
     */
    public function test_unavailable_clients(): void {
        global $DB;

        $this->resetAfterTest();
        $registration = client_service::register_public([
            "redirect_uris" => ["https://example.org/callback"],
        ]);
        $client = client_service::by_clientid($registration["client_id"]);
        $DB->set_field("local_mcp_oauth_client", "enabled", 0, ["id" => $client->id]);
        foreach (["unregistered-client", $registration["client_id"]] as $clientid) {
            $this->assert_oauth_error("invalid_client", static function() use ($clientid) {
                client_service::by_clientid($clientid);
            });
            $this->assert_oauth_error("invalid_client", static function() use ($clientid) {
                token_service::exchange_code($clientid, "code", "https://example.org/callback",
                    str_repeat("a", 43), resource::endpoint("server"));
            });
            $this->assert_oauth_error("invalid_client", static function() use ($clientid) {
                token_service::refresh($clientid, "refresh");
            });
        }
    }

    /**
     * Authorization validation still checks every security parameter.
     *
     * @covers \local_mcp\oauth\authorization_service::validate_request
     */
    public function test_authorization_validation(): void {
        $this->resetAfterTest();
        $registration = client_service::register_public([
            "redirect_uris" => ["https://example.org/callback"],
        ]);
        $request = [
            "client_id" => $registration["client_id"],
            "redirect_uri" => "https://example.org/callback",
            "response_type" => "code",
            "scope" => "mcp:write mcp:read",
            "state" => "state",
            "code_challenge" => str_repeat("a", 43),
            "code_challenge_method" => "S256",
            "resource" => resource::endpoint("server"),
        ];
        [$client, $scopes] = authorization_service::validate_request($request);
        $this->assertSame($registration["client_id"], $client->clientid);
        $this->assertSame(["mcp:write", "mcp:read"], $scopes);
        foreach ([
            ["state", "", "invalid_request"],
            ["response_type", "token", "unsupported_response_type"],
            ["code_challenge_method", "plain", "invalid_code_challenge"],
            ["code_challenge", "short", "invalid_code_challenge"],
            ["code_challenge", str_repeat("a", 43) . "\n", "invalid_code_challenge"],
            ["resource", "https://example.org/server", "invalid_target"],
            ["redirect_uri", "https://example.org/callback/", "invalid_redirect_uri"],
            ["scope", "mcp:read unknown", "invalid_scope"],
        ] as [$field, $value, $expected]) {
            $invalid = $request;
            $invalid[$field] = $value;
            $this->assert_oauth_error($expected, static function() use ($invalid) {
                authorization_service::validate_request($invalid);
            });
        }
    }

    /**
     * Malformed registration metadata fails as a client error without PHP type errors.
     *
     * @covers \local_mcp\oauth\client_service::register_public
     */
    public function test_invalid_registration_metadata(): void {
        $this->resetAfterTest();
        $base = ["redirect_uris" => ["https://example.org/callback"]];
        foreach ([
            ["redirect_uris" => "https://example.org/callback"],
            ["redirect_uris" => [["https://example.org/callback"]]],
            ["grant_types" => "authorization_code"],
            ["response_types" => [["code"]]],
            ["token_endpoint_auth_method" => "client_secret_basic"],
            ["client_name" => ["name"]],
        ] as $invalid) {
            $this->assert_oauth_error("invalid_client_metadata", static function() use ($base, $invalid) {
                client_service::register_public(array_replace($base, $invalid));
            });
        }
        $this->assert_oauth_error("invalid_redirect_uri", static function() {
            client_service::register_public(["redirect_uris" => ["http://example.org/callback"]]);
        });
    }

    /**
     * Responses and diagnostics must not contain exception messages or OAuth secrets.
     *
     * @covers \local_mcp\oauth\error_handler
     */
    public function test_error_redaction(): void {
        $secret = "private-state-and-verifier";
        $failure = new api_exception("invalid_redirect_uri", 400, $secret, ["value" => $secret], $secret);
        $normalized = error_handler::normalize($failure);
        $this->assertSame("invalid_redirect_uri", $normalized->machinecode);
        $this->assertSame(400, $normalized->httpstatus);
        $response = error_handler::report($failure, "authorize");
        $this->assertSame("invalid_redirect_uri", $response["error"]);
        $this->assertSame($response["message"], $response["error_description"]);
        $this->assertSame([], $response["details"]);
        $this->assertNotEmpty($response["reference"]);
        $this->assertStringNotContainsString($secret, json_encode($response));
        $fields = error_handler::diagnostic_fields($failure, $secret);
        $this->assertSame("oauth", $fields["phase"]);
        $this->assertArrayNotHasKey("message", $fields);
        $this->assertArrayNotHasKey("trace", $fields);
        $this->assertStringNotContainsString($secret, json_encode($fields));

        $unexpected = new \RuntimeException($secret);
        $response = error_handler::report($unexpected, "token");
        $this->assertSame("server_error", $response["error"]);
        $this->assertSame(500, error_handler::normalize($unexpected)->httpstatus);
        $this->assertStringNotContainsString($secret, json_encode($response));
        $this->assertStringNotContainsString($secret, json_encode(error_handler::diagnostic_fields($unexpected, "token")));
        $this->assertSame("invalid_request",
            error_handler::normalize(new \invalid_parameter_exception($secret))->machinecode);
        $this->assertSame(405, error_handler::normalize(new api_exception("invalid_request", 405))->httpstatus);
        $this->assertSame(429, error_handler::normalize(new api_exception("rate_limit_exceeded", 429))->httpstatus);
    }

    /**
     * Assert an exact structured OAuth validation error.
     *
     * @param string $expected Expected machine code.
     * @param callable $operation Operation expected to fail.
     * @return void
     */
    private function assert_oauth_error(string $expected, callable $operation): void {
        try {
            $operation();
            $this->fail("OAuth validation unexpectedly accepted the request.");
        } catch (api_exception $e) {
            $this->assertSame($expected, $e->machinecode);
            $this->assertSame(400, $e->httpstatus);
        }
    }
}
