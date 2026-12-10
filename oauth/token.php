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
 * token.php
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_mcp\exception\api_exception;
use local_mcp\oauth\token_service;
use local_mcp\oauth\error_handler;
use local_mcp\protocol\http;
use local_mcp\security\rate_limiter;
use local_mcp\security\transport;

// phpcs:disable moodle.Files.RequireLogin.Missing
define('NO_DEBUG_DISPLAY', true);
require_once(__DIR__ . '/../../../config.php');

try {
    transport::require_secure();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new api_exception('invalid_request', 405);
    }
    rate_limiter::check('oauth_token', getremoteaddr(),
        (int)get_config('local_mcp', 'rateoauth') ?: rate_limiter::DEFAULT_OAUTH_PER_MINUTE);

    $grant = required_param('grant_type', PARAM_ALPHANUMEXT);
    $clientid = required_param('client_id', PARAM_RAW_TRIMMED);
    if ($grant === 'authorization_code') {
        $result = token_service::exchange_code(
            $clientid,
            required_param('code', PARAM_RAW_TRIMMED),
            required_param('redirect_uri', PARAM_URL),
            required_param('code_verifier', PARAM_RAW_TRIMMED),
            required_param('resource', PARAM_URL)
        );
    } else {
        if ($grant === 'refresh_token') {
            $result = token_service::refresh(
                $clientid,
                required_param('refresh_token', PARAM_RAW_TRIMMED),
                optional_param('resource', '', PARAM_URL) ?: null
            );
        } else {
            throw new api_exception('unsupported_grant_type', 400);
        }
    }
    http::json($result);
} catch (\Throwable $e) {
    error_handler::json($e, "token");
}
