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
 * Send one Base64 segment with its binary SHA-256. Identical retries are safe.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\write\tool;

use context;
use context_course;
use local_mcp\security\authenticated_identity;
use local_mcp\upload\manager;

/**
 * Send one Base64 segment with its binary SHA-256. Identical retries are safe.
 */
final class mcp_upload_chunk extends base_tool {
    /** @return string Tool identifier. */
    public function get_name(): string {
        return "mcp_upload_chunk";
    }

    /** @return string Tool title. */
    public function get_title(): string {
        return 'Upload chunk';
    }

    /** @return string Tool description. */
    public function get_description(): string {
        return 'Send one Base64 segment with its binary SHA-256. Identical retries are safe.';
    }

    /** @return array Input schema. */
    public function get_input_schema(): array {
        return $this->object_schema([
            'courseid' => ['type' => 'integer', 'minimum' => 1],
            'upload_id' => ['type' => 'string', 'pattern' => '^[a-f0-9]{48}$'],
            'chunk_index' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 639],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 41943039],
            'chunk_sha256' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
            'chunk_base64' => ['type' => 'string', 'minLength' => 4, 'maxLength' => 1398104],
        ], ['courseid', 'upload_id', 'chunk_index', 'offset', 'chunk_sha256', 'chunk_base64']);
    }

    /** @return string Course capability, with destination-specific checks in the manager. */
    public function get_required_capability(): string {
        return 'moodle/course:manageactivities';
    }

    /**
     * Resolve the course context.
     * @param array $arguments Tool arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return context_course::instance((int)$arguments['courseid'], MUST_EXIST);
    }

    /** @return bool Temporary storage does not publish content. */
    public function requires_confirmation(): bool {
        return false;
    }

    /**
     * Execute the upload operation.
     * @param array $arguments Tool arguments.
     * @param authenticated_identity $identity Acting identity.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        return manager::chunk($arguments, $identity);
    }
}
