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
 * authorize.php
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_mcp\oauth\authorization_service;
use local_mcp\oauth\consent_presentation;
use local_mcp\oauth\error_handler;
use local_mcp\exception\api_exception;
use local_mcp\security\transport;
use local_mcp\security\user_access;

// phpcs:disable moodle.Files.RequireLogin.Missing
define("NO_DEBUG_DISPLAY", true);
require_once(__DIR__ . "/../../../config.php");

header("Cache-Control: no-store");
header("Referrer-Policy: no-referrer");

try {
    transport::require_secure();
    $clientid = required_param("client_id", PARAM_RAW_TRIMMED);
    $redirecturi = required_param("redirect_uri", PARAM_URL);
    $responsetype = required_param("response_type", PARAM_ALPHANUMEXT);
    $scopeparam = optional_param("scope", "mcp:read", PARAM_RAW_TRIMMED);
    $state = required_param("state", PARAM_RAW_TRIMMED);
    $challenge = required_param("code_challenge", PARAM_RAW_TRIMMED);
    $method = required_param("code_challenge_method", PARAM_ALPHANUMEXT);
    $resource = required_param("resource", PARAM_URL);
} catch (\Throwable $e) {
    error_handler::browser($e);
}

$returnurl = new moodle_url('/local/mcp/oauth/authorize.php', [
    'client_id' => $clientid,
    'redirect_uri' => $redirecturi,
    'response_type' => $responsetype,
    'scope' => $scopeparam,
    'state' => $state,
    'code_challenge' => $challenge,
    'code_challenge_method' => $method,
    'resource' => $resource,
]);

// Preserve the OAuth request URL through Moodle's standard login redirect.
// The third argument of require_login() is a course module, not a return URL.
require_login(null, false);

$PAGE->set_context(context_system::instance());
$PAGE->set_url($returnurl);
$PAGE->set_title(get_string('pluginname', 'local_mcp'));
$PAGE->set_heading(get_string('pluginname', 'local_mcp'));

$PAGE->add_body_class("mcp-consent-page");

// Any authenticated, non-guest Moodle user may authorize an MCP client.
// Individual tools still enforce scopes and Moodle capabilities in their own contexts.
if (!isloggedin() || !user_access::is_eligible($USER)) {
    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('local_mcp/authorization_denied', [
        'title' => get_string('authorizationdeniedtitle', 'local_mcp'),
        'body' => get_string('authorizationdeniedbody', 'local_mcp'),
        'backurl' => (new moodle_url('/'))->out(false),
    ]);
    echo $OUTPUT->footer();
    exit;
}

try {
    [$client, $scopes] = authorization_service::validate_request([
        'client_id' => $clientid,
        'redirect_uri' => $redirecturi,
        'response_type' => $responsetype,
        'scope' => $scopeparam,
        'state' => $state,
        'code_challenge' => $challenge,
        'code_challenge_method' => $method,
        'resource' => $resource,
    ]);
} catch (\Throwable $e) {
    error_handler::browser($e);
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    try {
        require_sesskey();
        $decision = required_param("decision", PARAM_ALPHA);
        if ($decision !== "cancel" && $decision !== "authorize") {
            throw new api_exception("invalid_request", 400);
        }
        if ($decision === "authorize") {
            $code = authorization_service::issue_code(
                $client, $USER->id, $redirecturi, $scopes, $challenge, $resource);
        }
    } catch (\Throwable $e) {
        error_handler::browser($e);
    }
    if ($decision === "cancel") {
        redirect(new moodle_url($redirecturi, ["error" => "access_denied", "state" => $state]));
    }
    redirect(new moodle_url($redirecturi, ["code" => $code, "state" => $state]));
}

$consentdetails = consent_presentation::details($client, $redirecturi);
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_mcp/authorization_consent', [
    // Moodle Mustache escapes these values when rendering untrusted client metadata.
    'clientname' => $client->name,
    "origin" => $consentdetails["origin"],
    "redirecturi" => $consentdetails["redirecturi"],
    'sitename' => $SITE->fullname,
    'sitedomain' => (string)parse_url($CFG->wwwroot, PHP_URL_HOST),
    'read' => in_array('mcp:read', $scopes, true),
    'write' => in_array('mcp:write', $scopes, true),
    'date' => userdate(time()),
    'action' => $returnurl->out(false),
    'sesskey' => sesskey(),
]);
echo $OUTPUT->footer();
