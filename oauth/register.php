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
 * register.php
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_mcp\exception\api_exception;
use local_mcp\oauth\client_service;
use local_mcp\oauth\error_handler;
use local_mcp\protocol\http;
use local_mcp\security\rate_limiter;
use local_mcp\security\transport;

// phpcs:disable moodle.Files.RequireLogin.Missing
define('NO_DEBUG_DISPLAY', true);
require_once(__DIR__ . '/../../../config.php');

try {
    transport::require_secure();
    if ($_SERVER["REQUEST_METHOD"] !== "POST") {
        throw new api_exception("invalid_request", 405);
    }
    rate_limiter::check('oauth_register', getremoteaddr(),
        (int)get_config('local_mcp', 'rateoauth') ?: rate_limiter::DEFAULT_OAUTH_PER_MINUTE);
    $data = http::request_json();

    $result = client_service::register_public($data);
    http::json($result, 201);
} catch (\Throwable $e) {
    error_handler::json($e, "register");
}
