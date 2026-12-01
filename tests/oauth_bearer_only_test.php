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
 * OAuth-only bearer extraction tests.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\exception\api_exception;
use local_mcp\protocol\http;

/**
 * Verify that OAuth access tokens must be sent in request headers.
 *
 * @covers \local_mcp\protocol\http
 */
final class oauth_bearer_only_test extends advanced_testcase {
    /**
     * @return void
     */
    public function test_bearer_accepts_authorization_header(): void {
        $oldquery = $_SERVER['QUERY_STRING'] ?? null;
        $oldheader = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
        try {
            $_SERVER['QUERY_STRING'] = '';
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer mcp_at_example';
            $this->assertFalse(http::has_query_credentials());
            $this->assertSame(['Bearer mcp_at_example', 'mcp_at_example'], http::bearer());
            $_SERVER['QUERY_STRING'] = 'side=server&note=token%3Dexample&tokenized=value';
            $this->assertFalse(http::has_query_credentials());
            $this->assertSame(['Bearer mcp_at_example', 'mcp_at_example'], http::bearer());
        } finally {
            if ($oldquery === null) {
                unset($_SERVER['QUERY_STRING']);
            } else {
                $_SERVER['QUERY_STRING'] = $oldquery;
            }
            if ($oldheader === null) {
                unset($_SERVER['HTTP_AUTHORIZATION']);
            } else {
                $_SERVER['HTTP_AUTHORIZATION'] = $oldheader;
            }
        }
    }

    /**
     * @return void
     */
    public function test_bearer_accepts_redirected_authorization_header(): void {
        $oldquery = $_SERVER['QUERY_STRING'] ?? null;
        $direct = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
        $redirect = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        try {
            $_SERVER['QUERY_STRING'] = '';
            unset($_SERVER['HTTP_AUTHORIZATION']);
            $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer mcp_at_redirect_example';
            $this->assertSame('redirect_http_authorization', http::authorization_source());
            $this->assertSame(['Bearer mcp_at_redirect_example', 'mcp_at_redirect_example'], http::bearer());
        } finally {
            if ($oldquery === null) {
                unset($_SERVER['QUERY_STRING']);
            } else {
                $_SERVER['QUERY_STRING'] = $oldquery;
            }
            if ($direct === null) {
                unset($_SERVER['HTTP_AUTHORIZATION']);
            } else {
                $_SERVER['HTTP_AUTHORIZATION'] = $direct;
            }
            if ($redirect === null) {
                unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
            } else {
                $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = $redirect;
            }
        }
    }

    /**
     * @return void
     */
    public function test_bearer_rejects_malformed_authorization_header(): void {
        $oldquery = $_SERVER['QUERY_STRING'] ?? null;
        $oldheader = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
        try {
            $_SERVER['QUERY_STRING'] = '';
            $_SERVER['HTTP_AUTHORIZATION'] = 'Basic abc';
            $this->expectException(api_exception::class);
            http::bearer();
        } finally {
            if ($oldquery === null) {
                unset($_SERVER['QUERY_STRING']);
            } else {
                $_SERVER['QUERY_STRING'] = $oldquery;
            }
            if ($oldheader === null) {
                unset($_SERVER['HTTP_AUTHORIZATION']);
            } else {
                $_SERVER['HTTP_AUTHORIZATION'] = $oldheader;
            }
        }
    }

    /**
     * @dataProvider legacy_query_parameters
     * @param string $querystring Query containing a disallowed credential name.
     * @return void
     */
    public function test_bearer_rejects_query_credentials(string $querystring): void {
        $oldquery = $_SERVER['QUERY_STRING'] ?? null;
        $oldheader = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
        try {
            $_SERVER['QUERY_STRING'] = $querystring;
            $this->assertTrue(http::has_query_credentials());
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer mcp_at_example';
            $this->expectException(api_exception::class);
            http::bearer();
        } finally {
            if ($oldquery === null) {
                unset($_SERVER['QUERY_STRING']);
            } else {
                $_SERVER['QUERY_STRING'] = $oldquery;
            }
            if ($oldheader === null) {
                unset($_SERVER['HTTP_AUTHORIZATION']);
            } else {
                $_SERVER['HTTP_AUTHORIZATION'] = $oldheader;
            }
        }
    }

    /**
     * @return array
     */
    public static function legacy_query_parameters(): array {
        return [
            ['token=mcp_example'],
            ['toke=mcp_example'],
            ['token='],
            ['toke'],
            ['token[]=mcp_example'],
            ['toke[nested]=mcp_example'],
            ['%74oken=mcp_example'],
            ['side=server&token='],
            ['token=first&token=second'],
            ['toke%5B%5D='],
        ];
    }
}
