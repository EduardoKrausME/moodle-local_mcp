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
 * Initialize a private PDF upload; returns a resumable identifier and negotiated chunk size.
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
 * Initialize a private PDF upload; returns a resumable identifier and negotiated chunk size.
 */
final class mcp_upload_init extends base_tool {
    /** @return string Tool identifier. */
    public function get_name(): string {
        return "mcp_upload_init";
    }

    /** @return string Tool title. */
    public function get_title(): string {
        return 'Upload init';
    }

    /** @return string Tool description. */
    public function get_description(): string {
        return 'Initialize a private PDF upload; returns a resumable identifier and negotiated chunk size.';
    }

    /** @return array Input schema. */
    public function get_input_schema(): array {
        return $this->object_schema([
            'courseid' => ['type' => 'integer', 'minimum' => 1],
            'purpose' => ['type' => 'string', 'enum' => ['mod_superflipbook:create_activity', 'mod_superflipbook:add_pdf']],
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'filename' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 255],
            'filesize' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 41943040],
            'sha256' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
            'preferred_chunk_size' => ['type' => 'integer', 'enum' => [65536, 131072, 262144, 524288, 1048576]],
        ], ['courseid', 'purpose', 'filename', 'filesize', 'sha256']);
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
        return manager::init($arguments, $identity);
    }
}
