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
 * Resumable upload integrity and publication receipt tests.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp;

use advanced_testcase;
use local_mcp\security\authenticated_identity;
use local_mcp\upload\manager;
use local_mcp\exception\api_exception;

/**
 * Test private uploads without creating course content.
 * @covers \local_mcp\upload\manager
 */
final class upload_manager_test extends advanced_testcase {
    /** Check missing chunks, retries, seal, and wrong-owner rejection. */
    public function test_resumable_upload(): void {
        global $USER;
        $this->resetAfterTest();
        if (!get_capability_info('mod/superflipbook:addinstance')) {
            $this->markTestSkipped('Optional Super Flipbook plugin is not installed');
        }
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $identity = new authenticated_identity((int)$USER->id, 'oauth', ['mcp:read', 'mcp:write'], 1, 1, 1, 'test');
        $bytes = "%PDF-1.4\n" . str_repeat('x', 65536) . "\n%%EOF\n";
        $session = manager::init([
            'courseid' => $course->id, 'purpose' => 'mod_superflipbook:create_activity',
            'filename' => 'test.pdf', 'filesize' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
            'preferred_chunk_size' => 65536,
        ], $identity);
        $args = ['courseid' => $course->id, 'upload_id' => $session['upload_id']];
        $this->assertSame([0, 1], manager::status($args, $identity)['missing_chunks']);
        foreach ([1, 0] as $index) {
            $part = substr($bytes, $index * 65536, 65536);
            $chunk = $args + ['chunk_index' => $index, 'offset' => $index * 65536,
                'chunk_sha256' => hash('sha256', $part), 'chunk_base64' => base64_encode($part)];
            $this->assertFalse(manager::chunk($chunk, $identity)['duplicate']);
            $this->assertTrue(manager::chunk($chunk, $identity)['duplicate']);
        }
        $this->assertSame('ready', manager::finalize($args, $identity)['status']);
        $args['file_sha256'] = hash('sha256', $bytes);
        $this->assertSame(strlen($bytes), manager::preview($args, $identity, 'mod_superflipbook:create_activity')['file_size_bytes']);
        $result = manager::publish($args, $identity, 'mod_superflipbook:create_activity',
            static function (\stored_file $file): array {
                return ['bytes' => $file->get_filesize()];
            });
        $this->assertSame(strlen($bytes), $result['bytes']);
        $this->assertSame('published', manager::status($args, $identity)['status']);
        $other = new authenticated_identity((int)$USER->id, 'oauth', ['mcp:read'], 1, 1, 2, 'other');
        $this->expectException(api_exception::class);
        manager::status($args, $other);
    }
}
