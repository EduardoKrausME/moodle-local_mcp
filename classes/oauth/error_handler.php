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
 * Safe OAuth error responses and diagnostic metadata.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\oauth;

use coding_exception;
use context_system;
use dml_exception;
use local_mcp\diagnostics;
use local_mcp\exception\api_exception;
use local_mcp\protocol\http;
use moodle_url;
use Throwable;

/**
 * Keep OAuth errors separate from MCP tool errors and never expose exception payloads.
 */
final class error_handler {
    /** @var array<string, int> Explicitly supported public error codes and statuses. */
    private const ERRORS = [
        "invalid_request" => 400,
        "invalid_client" => 400,
        "invalid_client_metadata" => 400,
        "invalid_redirect_uri" => 400,
        "invalid_code_challenge" => 400,
        "invalid_target" => 400,
        "invalid_scope" => 400,
        "unsupported_response_type" => 400,
        "unsupported_grant_type" => 400,
        "invalid_grant" => 400,
        "https_required" => 400,
        "rate_limit_exceeded" => 429,
        "rate_limit_busy" => 503,
        "temporarily_unavailable" => 503,
        "server_error" => 500,
    ];

    /**
     * Normalize known failures without copying details, messages or request parameters.
     *
     * @param Throwable $failure Original failure.
     * @return api_exception Safe OAuth failure.
     */
    public static function normalize(Throwable $failure): api_exception {
        if ($failure instanceof api_exception && isset(self::ERRORS[$failure->machinecode])) {
            $code = $failure->machinecode;
            $status = self::ERRORS[$code];
            if ($code === "invalid_request" && $failure->httpstatus === 405) {
                $status = 405;
            }
            return new api_exception($code, $status);
        }
        if ($failure instanceof \invalid_parameter_exception ||
                ($failure instanceof \moodle_exception && in_array($failure->module, ["error", "moodle"], true) &&
                    in_array($failure->errorcode, ["missingparam", "invalidparameter", "invalidsesskey"], true))) {
            return new api_exception("invalid_request", 400);
        }
        return new api_exception("server_error", 500);
    }

    /**
     * Build diagnostic fields without exception messages, traces, URLs or arguments.
     *
     * @param Throwable $failure Original failure.
     * @param string $endpoint OAuth endpoint name.
     * @return array Safe diagnostic metadata.
     */
    public static function diagnostic_fields(Throwable $failure, string $endpoint): array {
        $error = self::normalize($failure);
        return [
            "phase" => in_array($endpoint, ["authorize", "register", "token"], true) ? "oauth_" . $endpoint : "oauth",
            "error_code" => $error->machinecode,
            "httpstatus" => $error->httpstatus,
            "error_class" => get_class($failure),
            "file" => basename($failure->getFile()),
            "line" => $failure->getLine(),
        ];
    }

    /**
     * Report a failure using the existing opt-in structured diagnostic log.
     *
     * @param Throwable $failure Original failure.
     * @param string $endpoint OAuth endpoint.
     * @return array Public error response.
     */
    public static function report(Throwable $failure, string $endpoint): array {
        $error = self::normalize($failure);
        diagnostics::event("oauth_error", self::diagnostic_fields($failure, $endpoint),
            $error->httpstatus >= 500 ? "ERROR" : "WARNING");
        $message = $error->machinecode === "invalid_target"
            ? get_string("oautherror_invalid_target", "local_mcp") : $error->get_public_message();
        return [
            "error" => $error->machinecode,
            "error_description" => $message,
            "message" => $message,
            "details" => [],
            "reference" => diagnostics::request_id(),
        ];
    }

    /**
     * Send a JSON OAuth error without the MCP bearer challenge or raw exception details.
     *
     * @param Throwable $failure Original failure.
     * @param string $endpoint OAuth endpoint.
     * @return void
     */
    public static function json(Throwable $failure, string $endpoint): void {
        $error = self::normalize($failure);
        $headers = $error->httpstatus === 405 ? ["Allow: POST"] : [];
        $headers[] = "Pragma: no-cache";
        http::json(self::report($failure, $endpoint), $error->httpstatus, $headers);
    }

    /**
     * Render a localized authorization failure locally, never redirect to an unverified callback.
     *
     * @param Throwable $failure Original failure.
     * @return void
     * @throws coding_exception
     * @throws dml_exception
     */
    public static function browser(Throwable $failure): void {
        global $PAGE, $OUTPUT;

        $error = self::normalize($failure);
        $data = self::report($failure, "authorize");
        $PAGE->set_context(context_system::instance());
        $PAGE->set_url(new moodle_url("/local/mcp/oauth/authorize.php"));
        $PAGE->set_title(get_string("oautherrortitle", "local_mcp"));
        http_response_code($error->httpstatus);
        echo $OUTPUT->header();
        echo $OUTPUT->render_from_template("local_mcp/authorization_denied", [
            "body" => get_string("oautherrorbody", "local_mcp", (object)$data),
            "backurl" => (new moodle_url("/"))->out(false),
        ]);
        echo $OUTPUT->footer();
        exit;
    }
}
