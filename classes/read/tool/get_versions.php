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
 * Installed Moodle and MCP versions.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\read\tool;

use context;
use context_system;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;

/**
 * Read version metadata without exposing other configuration.
 */
final class get_versions extends base_tool {
    /** @return string Tool name. */
    public function get_name(): string {
        return "get_versions";
    }

    /** @return string Tool title. */
    public function get_title(): string {
        return "Moodle and MCP versions";
    }

    /** @return string Tool description. */
    public function get_description(): string {
        return "Return Moodle and local_mcp code versions, installed database versions and upgrade status.";
    }

    /** @return string Required capability. */
    public function get_required_capability(): string {
        return "moodle/site:config";
    }

    /** @return array Input schema. */
    public function get_input_schema(): array {
        return $this->object_schema([]);
    }

    /**
     * Resolve the system context.
     *
     * @param array $arguments Tool arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return context_system::instance();
    }

    /**
     * Read version metadata for the authenticated administrator.
     *
     * @param array $arguments Tool arguments.
     * @param authenticated_identity $identity Authenticated identity.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        global $CFG;
        if (!has_capability($this->get_required_capability(), context_system::instance(), $identity->userid)) {
            throw new api_exception("permission_denied", 403);
        }

        // Load the code metadata separately from the installed database versions.
        $version = null;
        $release = null;
        require($CFG->dirroot . "/version.php");
        $plugin = new \stdClass();
        require(__DIR__ . "/../../../version.php");

        return [
            "moodle" => self::metadata($version, $release, get_config("core", "version")),
            "local_mcp" => self::metadata($plugin->version ?? null, $plugin->release ?? null,
                get_config("local_mcp", "version")),
        ];
    }

    /**
     * Normalize code and database versions without losing decimal version suffixes.
     *
     * @param mixed $version Code version.
     * @param mixed $release Code release.
     * @param mixed $installed Installed database version.
     * @return array
     */
    private static function metadata($version, $release, $installed): array {
        return [
            "version" => $version === null ? null : (string)$version,
            "release" => $release === null ? null : (string)$release,
            "installed_version" => $installed === false ? null : (string)$installed,
            "upgrade_pending" => $version !== null && ($installed === false || $version > $installed),
        ];
    }
}
