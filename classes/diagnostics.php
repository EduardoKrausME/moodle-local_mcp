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
 * Structured diagnostic messages for the PHP error log.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use local_mcp\exception\api_exception;
use stdClass;
use Throwable;

/**
 * Log MCP request milestones and failures without spilling bearer tokens or payloads.
 */
final class diagnostics {
    /** @var int No optional diagnostic logging. */
    public const LEVEL_OFF = 0;
    /** @var int Structured diagnostic events only. */
    public const LEVEL_EVENTS = 1;
    /** @var int Structured events and redacted JSON-RPC messages. */
    public const LEVEL_MESSAGES = 2;

    /** @var string|null A stable log identifier throughout the current PHP request. */
    private static ?string $requestid = null;

    /**
     * Explicit allowlist: unrecognised metadata never reaches the error log.
     */
    private const FIELDS = [
        'side', 'method', 'tool', 'http_method', 'auth_source', 'userid', 'tokenid',
        'clientid', 'connectionid', 'scopes', 'contextid', 'capability', 'phase',
        'count', 'duration_ms', 'status', 'error_code', 'error_class', 'file',
        'line', 'message', 'httpstatus', 'limit', 'used', 'dry_run',
        'confirmation', 'args_keys', 'protocol', 'read', 'write', 'catalog_sha256',
        'component', 'provider', 'schema_path', 'expected', 'actual', 'resolution',
        'courseid', 'source', 'source_bytes', 'bytes', 'width', 'height', 'mime',
        'download_status', 'download_bytes', 'existing_images', 'replaced',
        'reason', 'trace',
    ];

    /**
     * Resolve the configured diagnostic level, defaulting to off for invalid values.
     *
     * @return int Diagnostic level.
     */
    public static function level(): int {
        $level = get_config('local_mcp', 'debuglevel');
        if ($level === false) {
            // Preserve effective logging on existing sites until the upgrade runs.
            if ((string)get_config('local_mcp', 'debuglogging') !== '1') {
                return self::LEVEL_OFF;
            }
            return (string)get_config('local_mcp', 'logmessages') === '1'
                ? self::LEVEL_MESSAGES : self::LEVEL_EVENTS;
        }
        switch ((string)$level) {
            case '1':
                return self::LEVEL_EVENTS;
            case '2':
                return self::LEVEL_MESSAGES;
            default:
                return self::LEVEL_OFF;
        }
    }

    /**
     * Consolidate legacy logging settings during the plugin upgrade.
     *
     * @return void
     */
    public static function migrate_legacy_settings(): void {
        if (get_config('local_mcp', 'debuglevel') === false) {
            set_config('debuglevel', self::level(), 'local_mcp');
        }
        unset_config('debuglogging', 'local_mcp');
        unset_config('logmessages', 'local_mcp');
    }

    /**
     * Check whether structured diagnostic logging is enabled.
     *
     * @return bool True at either enabled diagnostic level.
     */
    public static function enabled(): bool {
        return self::level() !== self::LEVEL_OFF;
    }

    /**
     * Correlate diagnostic messages for one MCP request without logging its token.
     *
     * @return string
     */
    public static function request_id(): string {
        if (self::$requestid === null) {
            self::$requestid = bin2hex(random_bytes(6));
        }
        return self::$requestid;
    }

    /**
     * Return the release declared by the installed plugin, not the MCP client version.
     *
     * @return array
     */
    private static function plugin_version(): array {
        static $version = null;
        if ($version === null) {
            $plugin = new stdClass();
            require(dirname(__DIR__) . '/version.php');
            $version = ['version' => (string)$plugin->release, 'build' => (int)$plugin->version];
        }
        return $version;
    }

    /**
     * Serialize an event using a strict allowlist.
     *
     * @param string $level Severity, e.g. INFO, WARNING, ERROR.
     * @param string $event Stable event code.
     * @param array $fields Scalar diagnostic metadata only.
     * @return string JSON log record on one line.
     */
    public static function format(string $level, string $event, array $fields = []): string {
        $record = [
            'request' => self::request_id(),
            'level' => self::clean($level),
            'event' => self::clean($event),
        ] + self::plugin_version();
        foreach ($fields as $key => $value) {
            if (!in_array($key, self::FIELDS, true) || $value === null) {
                continue;
            }
            if (is_bool($value) || is_int($value) || is_float($value)) {
                $record[$key] = $value;
            } else {
                if (is_string($value)) {
                    $record[$key] = self::clean($value);
                } else {
                    if ($key === 'args_keys' || $key === 'scopes' || $key === 'trace') {
                        // Only safe names and sanitized stack frames, never argument values.
                        if (is_array($value)) {
                            $limit = $key === 'trace' ? 8 : 60;
                            $record[$key] = array_map(
                                static fn($item): string => self::clean((string)$item),
                                array_slice(array_values($value), 0, $limit)
                            );
                        }
                    }
                }
            }
        }
        return '[local_mcp] ' . json_encode($record,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Record MCP calls, completion events and failures only during explicit debugging.
     *
     * @param string $event Event name.
     * @param array $fields Event properties.
     * @param string $level Severity.
     * @return void
     */
    public static function event(string $event, array $fields = [], string $level = 'INFO'): void {
        try {
            if (!self::enabled()) {
                return;
            }
            // Optional diagnostic logging must not hide the original failure.
            // phpcs:disable moodle.PHP.ForbiddenFunctions.FoundWithAlternative
            error_log(self::format($level, $event, $fields));
            // phpcs:enable moodle.PHP.ForbiddenFunctions.FoundWithAlternative
        } catch (Throwable $failure) {
            // Never recursively log a logging failure.
            return;
        }
    }

    /**
     * Record an exception class, message, safe source location, and HTTP code.
     * Neither exception context arrays nor tool arguments are logged.
     *
     * @param Throwable $e Exception being reported.
     * @param array $fields Additional safe metadata.
     * @param string $level Severity.
     * @return void
     */
    public static function exception(Throwable $e, array $fields = [], string $level = 'ERROR'): void {
        $details = [
            'error_class' => get_class($e),
            'error_code' => $e instanceof api_exception ? $e->machinecode : (string)$e->getCode(),
            'httpstatus' => $e instanceof api_exception ? $e->httpstatus : 500,
            'message' => $e->getMessage(),
            'file' => basename($e->getFile()),
            'line' => $e->getLine(),
            'trace' => self::safe_trace($e),
        ];
        self::event('exception', array_merge($fields, $details), $level);
    }

    /**
     * Create a bounded stack trace with names and locations, never arguments.
     *
     * @param Throwable $e The exception.
     * @return array Safe stack frames.
     */
    private static function safe_trace(Throwable $e): array {
        $frames = [basename($e->getFile()) . ':' . $e->getLine() . ' (throw)'];
        foreach (array_slice($e->getTrace(), 0, 7) as $frame) {
            $location = basename((string)($frame['file'] ?? 'internal')) .
                ':' . (int)($frame['line'] ?? 0);
            $function = (string)($frame['class'] ?? '') . (string)($frame['type'] ?? '') .
                (string)($frame['function'] ?? '');
            $frames[] = $location . ' ' . $function;
        }
        return $frames;
    }

    /**
     * Keep diagnostic scalar values bounded, single-line and free of sensitive data.
     *
     * @param string $value Raw scalar, never an entire request body.
     * @return string
     */
    private static function clean(string $value): string {
        // Strip all URL strings (query parameters frequently carry MCP credentials).
        $value = preg_replace('~https?://[^\\s<>"\\x27]+~i', '[url]', $value);
        // Match generated credentials, not ordinary MCP tool names.
        $value = preg_replace('/mcp_(?:(?:at|rt|code|confirm)_[A-Za-z0-9_-]+|[A-Za-z0-9_-]{43,})/', '[token]', $value);
        // Bearer credentials must be redacted even after the token itself was replaced.
        $value = preg_replace('/\\bBearer\\s+(?:\\[token\\]|[^\\s&]+)/i', 'Bearer=[redacted]', $value);
        $value = preg_replace('/\\b(Bearer|authorization|password|secret|toke|token)\\s*[:=]\\s*[^\\s&]+/i',
            '$1=[redacted]', $value);
        // Avoid accidental Base64 and HTML blobs from third-party exception messages.
        $value = preg_replace('~(?:data:image/[^\\s]+)~i', '[image]', $value);
        $value = preg_replace('~[A-Za-z0-9+/]{96,}={0,2}~', '[data]', $value);
        $value = preg_replace('~<[^>]*>~', '[html]', $value);
        $value = preg_replace('/[\\r\\n\\t\\x00-\\x1f]+/', ' ', $value);
        return substr($value, 0, 400);
    }
}
