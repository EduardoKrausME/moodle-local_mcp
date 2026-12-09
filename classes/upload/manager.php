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
 * Private, resumable uploads and single-use publication receipts.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\upload;

use context_course;
use context_module;
use context_system;
use context_user;
use local_mcp\course\activity_upload;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp\security\capability_guard;
use local_mcp\security\confirmation_service;
use stdClass;
use stored_file;

/**
 * Store chunks and sealed files privately, with per-session locks.
 */
final class manager {
    /** Maximum number of live uploads per owner. */
    const USER_LIMIT = 5;
    /** Maximum number of live uploads across the site. */
    const SITE_LIMIT = 100;
    /** Idle expiry, in seconds. */
    const IDLE = 7200;
    /** Absolute upload expiry, in seconds. */
    const LIFETIME = 86400;
    /** Receipt retention, in seconds. */
    const RECEIPT_TTL = 2592000;

    /**
     * Acquire a shared Moodle lock.
     * @param string $key Resource key.
     * @return \core\lock\lock
     */
    private static function lock(string $key): \core\lock\lock {
        $lock = \core\lock\lock_config::get_lock_factory('local_mcp')->get_lock('upload_' . $key, 10);
        if (!$lock) {
            throw new api_exception('upload_busy', 409);
        }
        return $lock;
    }

    /**
     * Bind ownership to the authenticated connection and OAuth family, not a rotating access token.
     * @param authenticated_identity $identity Acting identity.
     * @return string
     */
    private static function binding(authenticated_identity $identity): string {
        return hash('sha256', json_encode([
            $identity->type, $identity->userid, $identity->clientid, $identity->connectionid,
            $identity->family ?? $identity->tokenid,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Check the destination's actual module permissions.
     * @param stdClass $rec Upload metadata.
     * @param authenticated_identity $identity Acting identity.
     */
    private static function authorize(stdClass $rec, authenticated_identity $identity): void {
        $course = context_course::instance((int)$rec->courseid, MUST_EXIST);
        if ($rec->purpose === 'mod_superflipbook:create_activity' && !(int)$rec->cmid) {
            capability_guard::check('moodle/course:manageactivities', $course, $identity->userid);
            capability_guard::check('mod/superflipbook:addinstance', $course, $identity->userid);
        } else if ($rec->purpose === 'mod_superflipbook:add_pdf' && (int)$rec->cmid) {
            $cm = get_coursemodule_from_id('superflipbook', (int)$rec->cmid, (int)$rec->courseid, false, MUST_EXIST);
            capability_guard::check('mod/superflipbook:manage', context_module::instance($cm->id), $identity->userid);
        } else {
            throw new api_exception('invalid_upload_purpose', 400);
        }
    }

    /**
     * Read only an owned, unexpired upload in its authorized context.
     * @param array $args Tool arguments.
     * @param authenticated_identity $identity Acting identity.
     * @return stdClass
     */
    private static function owned(array $args, authenticated_identity $identity): stdClass {
        global $DB;
        $rec = $DB->get_record('local_mcp_upload', ['publicid' => $args['upload_id']]);
        if (!$rec || (int)$rec->userid !== $identity->userid ||
                (int)$rec->courseid !== (int)$args['courseid'] ||
                !hash_equals($rec->binding, self::binding($identity))) {
            throw new api_exception('upload_not_found', 404);
        }
        if ((int)$rec->expiresat <= time()) {
            throw new api_exception('upload_expired', 409);
        }
        self::authorize($rec, $identity);
        return $rec;
    }

    /**
     * Build a private File API record.
     * @param stdClass $rec Upload metadata.
     * @param string $area File area.
     * @param string $name Filename.
     * @return array
     */
    private static function file_record(stdClass $rec, string $area, string $name): array {
        return [
            'contextid' => context_system::instance()->id, 'component' => 'local_mcp',
            'filearea' => $area, 'itemid' => (int)$rec->id, 'filepath' => '/',
            'filename' => $name, 'userid' => (int)$rec->userid,
        ];
    }

    /**
     * Fetch an exact private stored file.
     * @param stdClass $rec Upload metadata.
     * @param string $area File area.
     * @param string $name Filename.
     * @return stored_file|false
     */
    private static function file(stdClass $rec, string $area, string $name) {
        return get_file_storage()->get_file(
            context_system::instance()->id, 'local_mcp', $area, (int)$rec->id, '/', $name
        );
    }

    /**
     * Compute the number of segments.
     * @param stdClass $rec Upload metadata.
     * @return int
     */
    private static function count_chunks(stdClass $rec): int {
        return (int)ceil($rec->filesize / $rec->chunkbytes);
    }

    /**
     * Update expiry without extending the absolute lifetime.
     * @param stdClass $rec Upload metadata.
     */
    private static function touch(stdClass $rec): void {
        global $DB;
        $rec->expiresat = min(time() + self::IDLE, (int)$rec->timecreated + self::LIFETIME);
        $DB->set_field('local_mcp_upload', 'expiresat', $rec->expiresat, ['id' => $rec->id]);
    }

    /**
     * Reserve bounded storage before accepting bytes.
     * @param array $args Tool arguments.
     * @param authenticated_identity $identity Acting identity.
     * @return array
     */
    public static function init(array $args, authenticated_identity $identity): array {
        global $DB, $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $name = $args['filename'];
        $course = get_course((int)$args['courseid']);
        $maxbytes = get_max_upload_file_size($CFG->maxbytes, $course->maxbytes);
        if (clean_param($name, PARAM_FILE) !== $name || !preg_match('/\.pdf$/i', $name) ||
                strpbrk($name, '/\\') !== false || $args['filesize'] < 1 ||
                $args['filesize'] > activity_upload::MAX_BYTES ||
                ($maxbytes > 0 && $args['filesize'] > $maxbytes)) {
            throw new api_exception('invalid_upload', 400);
        }
        $rec = (object)[
            'publicid' => bin2hex(random_bytes(24)), 'userid' => $identity->userid,
            'binding' => self::binding($identity), 'courseid' => (int)$args['courseid'],
            'purpose' => $args['purpose'], 'cmid' => (int)($args['cmid'] ?? 0),
            'filename' => $name, 'filesize' => (int)$args['filesize'], 'sha256' => $args['sha256'],
            'chunkbytes' => (int)($args['preferred_chunk_size'] ?? 262144), 'state' => 'uploading',
            'timecreated' => time(), 'expiresat' => time() + self::IDLE,
        ];
        self::authorize($rec, $identity);
        $lock = self::lock('quota');
        try {
            $where = "state IN ('uploading', 'ready', 'publishing')";
            if ($DB->count_records_select('local_mcp_upload', $where . ' AND userid = ?', [$identity->userid])
                    >= self::USER_LIMIT || $DB->count_records_select('local_mcp_upload', $where) >= self::SITE_LIMIT) {
                throw new api_exception('upload_quota_exceeded', 429);
            }
            $rec->id = $DB->insert_record('local_mcp_upload', $rec);
            return self::describe($rec);
        } finally {
            $lock->release();
        }
    }

    /**
     * Report persisted progress, never trusting client counters.
     * @param stdClass $rec Upload metadata.
     * @return array
     */
    private static function describe(stdClass $rec): array {
        $result = [
            'upload_id' => $rec->publicid, 'status' => $rec->state, 'courseid' => (int)$rec->courseid,
            'purpose' => $rec->purpose, 'filename' => $rec->filename, 'filesize' => (int)$rec->filesize,
            'sha256' => $rec->sha256, 'chunk_size' => (int)$rec->chunkbytes,
            'total_chunks' => self::count_chunks($rec), 'expires_at' => (int)$rec->expiresat,
        ];
        if ($rec->state === 'uploading') {
            $missing = [];
            $bytes = 0;
            for ($i = 0; $i < self::count_chunks($rec); $i++) {
                $file = self::file($rec, 'uploadchunks', (string)$i);
                if (!$file) {
                    $missing[] = $i;
                } else {
                    $bytes += $file->get_filesize();
                }
            }
            $result += ['missing_chunks' => $missing, 'received_bytes' => $bytes,
                'received_chunks' => self::count_chunks($rec) - count($missing)];
        } else if ($rec->state === 'published') {
            $result['publication'] = json_decode($rec->result, true, 512, JSON_THROW_ON_ERROR);
        } else if ($rec->state === 'publishing') {
            $result['reconciliation_required'] = true;
        }
        return $result;
    }

    /**
     * Receive one bounded, independently hashed chunk. Identical retries are safe.
     * @param array $args Tool arguments.
     * @param authenticated_identity $identity Acting identity.
     * @return array
     */
    public static function chunk(array $args, authenticated_identity $identity): array {
        $lock = self::lock($args['upload_id']);
        try {
            $rec = self::owned($args, $identity);
            $index = (int)$args['chunk_index'];
            $offset = $index * (int)$rec->chunkbytes;
            if ($rec->state !== 'uploading' || $index < 0 || $index >= self::count_chunks($rec) ||
                    $offset !== (int)$args['offset']) {
                throw new api_exception('invalid_chunk_position', 409);
            }
            $size = min((int)$rec->chunkbytes, (int)$rec->filesize - $offset);
            $encoded = $args['chunk_base64'];
            if (strlen($encoded) !== 4 * (int)ceil($size / 3)) {
                throw new api_exception('invalid_chunk_size', 400);
            }
            $bytes = base64_decode($encoded, true);
            if ($bytes === false || strlen($bytes) !== $size || base64_encode($bytes) !== $encoded ||
                    !hash_equals($args['chunk_sha256'], hash('sha256', $bytes))) {
                throw new api_exception('invalid_chunk_hash', 400);
            }
            $existing = self::file($rec, 'uploadchunks', (string)$index);
            if ($existing && !hash_equals($args['chunk_sha256'], hash('sha256', $existing->get_content()))) {
                throw new api_exception('chunk_conflict', 409);
            }
            if (!$existing) {
                get_file_storage()->create_file_from_string(self::file_record($rec, 'uploadchunks', (string)$index), $bytes);
            }
            self::touch($rec);
            return ['upload_id' => $rec->publicid, 'chunk_index' => $index, 'bytes' => $size,
                'duplicate' => (bool)$existing, 'sha256' => $args['chunk_sha256']];
        } finally {
            $lock->release();
        }
    }

    /**
     * Read a session or its publication receipt.
     * @param array $args Tool arguments.
     * @param authenticated_identity $identity Acting identity.
     * @return array
     */
    public static function status(array $args, authenticated_identity $identity): array {
        $lock = self::lock($args['upload_id']);
        try {
            return self::describe(self::owned($args, $identity));
        } finally {
            $lock->release();
        }
    }

    /**
     * List owned sessions in the requested course.
     * @param array $args Tool arguments.
     * @param authenticated_identity $identity Acting identity.
     * @return array
     */
    public static function listing(array $args, authenticated_identity $identity): array {
        global $DB;
        $records = $DB->get_records_select('local_mcp_upload',
            'userid = ? AND binding = ? AND courseid = ? AND expiresat > ?',
            [$identity->userid, self::binding($identity), $args['courseid'], time()], 'id DESC', '*', 0, 100);
        $uploads = [];
        foreach ($records as $rec) {
            try {
                $uploads[] = self::status(['upload_id' => $rec->publicid, 'courseid' => $rec->courseid], $identity);
            } catch (api_exception $e) {
                // A concurrently removed or no longer authorized session is not disclosed.
                continue;
            }
        }
        return ['uploads' => $uploads];
    }

    /**
     * Assemble using a private temporary file, verify SHA-256 and scan before sealing.
     * @param array $args Tool arguments.
     * @param authenticated_identity $identity Acting identity.
     * @return array
     */
    public static function finalize(array $args, authenticated_identity $identity): array {
        global $DB;
        $lock = self::lock($args['upload_id']);
        try {
            $rec = self::owned($args, $identity);
            if ($rec->state === 'ready') {
                return self::describe($rec);
            }
            if ($rec->state !== 'uploading') {
                throw new api_exception('invalid_upload_state', 409);
            }
            $tmp = make_request_directory() . '/upload.pdf';
            $out = fopen($tmp, 'xb');
            if (!$out) {
                throw new api_exception('upload_storage_failed', 503);
            }
            try {
                for ($i = 0; $i < self::count_chunks($rec); $i++) {
                    $file = self::file($rec, 'uploadchunks', (string)$i);
                    if (!$file) {
                        throw new api_exception('missing_chunks', 409);
                    }
                    $input = $file->get_content_file_handle();
                    try {
                        if (stream_copy_to_stream($input, $out) !== $file->get_filesize()) {
                            throw new api_exception('upload_storage_failed', 503);
                        }
                    } finally {
                        fclose($input);
                    }
                }
            } finally {
                fclose($out);
            }
            if (filesize($tmp) !== (int)$rec->filesize || !hash_equals($rec->sha256, hash_file('sha256', $tmp))) {
                throw new api_exception('upload_hash_mismatch', 409);
            }
            if (file_get_contents($tmp, false, null, 0, 5) !== '%PDF-') {
                throw new api_exception('invalid_pdf_content', 400);
            }
            \core\antivirus\manager::scan_file($tmp, $rec->filename, true);
            // A worker may have died after storing the sealed file but before updating the state.
            $sealed = self::file($rec, 'uploadsealed', $rec->filename);
            if ($sealed) {
                $sealed->delete();
            }
            get_file_storage()->create_file_from_pathname(
                self::file_record($rec, 'uploadsealed', $rec->filename) + ['mimetype' => 'application/pdf'], $tmp
            );
            $rec->state = 'ready';
            $rec->expiresat = (int)$rec->timecreated + self::LIFETIME;
            $DB->update_record('local_mcp_upload', $rec);
            self::delete_area($rec, 'uploadchunks');
            return self::describe($rec);
        } finally {
            $lock->release();
        }
    }

    /**
     * Check the immutable reference against the precise publication destination.
     * @param stdClass $rec Upload metadata.
     * @param array $args Publication arguments.
     * @param string $purpose Intended operation.
     * @return stored_file
     */
    private static function sealed(stdClass $rec, array $args, string $purpose): stored_file {
        if ($rec->state !== 'ready' || $rec->purpose !== $purpose ||
                (int)$rec->cmid !== (int)($args['cmid'] ?? 0) ||
                !hash_equals($rec->sha256, $args['file_sha256'])) {
            throw new api_exception('invalid_upload_reference', 409);
        }
        $file = self::file($rec, 'uploadsealed', $rec->filename);
        if (!$file || $file->get_filesize() !== (int)$rec->filesize) {
            throw new api_exception('invalid_upload_reference', 409);
        }
        $stream = $file->get_content_file_handle();
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            if (!hash_equals($rec->sha256, hash_final($hash))) {
                throw new api_exception('upload_hash_mismatch', 409);
            }
        } finally {
            fclose($stream);
        }
        return $file;
    }

    /**
     * Non-mutating publication preview.
     * @param array $args Publication arguments including courseid.
     * @param authenticated_identity $identity Acting identity.
     * @param string $purpose Intended operation.
     * @return array
     */
    public static function preview(array $args, authenticated_identity $identity, string $purpose): array {
        $lock = self::lock($args['upload_id']);
        try {
            $rec = self::owned($args, $identity);
            self::sealed($rec, $args, $purpose);
            return ['filename' => $rec->filename, 'file_size_bytes' => (int)$rec->filesize,
                'file_sha256' => $rec->sha256, 'upload_id' => $rec->publicid];
        } finally {
            $lock->release();
        }
    }

    /**
     * Copy a sealed file to a fresh, single-file Moodle draft for the acting user.
     * @param stored_file $file Sealed file.
     * @param int $userid Acting user.
     * @return int
     */
    public static function draft(stored_file $file, int $userid): int {
        global $CFG, $USER;
        require_once($CFG->libdir . '/filelib.php');
        if ((int)$USER->id !== $userid) {
            throw new api_exception('permission_denied', 403);
        }
        $draft = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_storedfile([
            'contextid' => context_user::instance($userid)->id, 'component' => 'user',
            'filearea' => 'draft', 'itemid' => $draft, 'filepath' => '/',
            'filename' => $file->get_filename(), 'userid' => $userid,
        ], $file);
        return $draft;
    }

    /**
     * Execute an already-confirmed publication at most once, and persist its receipt.
     * A worker lost during an uncertain write leaves a non-retryable publishing state.
     * @param array $args Confirmed arguments including courseid.
     * @param authenticated_identity $identity Acting identity.
     * @param string $purpose Intended operation.
     * @param callable $callback Publication receiving a stored_file.
     * @return array
     */
    public static function publish(array $args, authenticated_identity $identity, string $purpose, callable $callback): array {
        global $DB;
        $lock = self::lock($args['upload_id']);
        try {
            $rec = self::owned($args, $identity);
            $operation = confirmation_service::args_hash($args);
            if ($rec->state === 'published') {
                $receipt = json_decode($rec->result, true, 512, JSON_THROW_ON_ERROR);
                if ($rec->purpose !== $purpose || !hash_equals($receipt['operation_hash'], $operation)) {
                    throw new api_exception('upload_already_published', 409);
                }
                return $receipt['result'] + ['already_executed' => true];
            }
            $file = self::sealed($rec, $args, $purpose);
            $rec->state = 'publishing';
            $rec->expiresat = time() + self::RECEIPT_TTL;
            $DB->update_record('local_mcp_upload', $rec);
            $transaction = $DB->start_delegated_transaction();
            try {
                $result = $callback($file);
                $rec->state = 'published';
                $rec->result = json_encode(['operation_hash' => $operation, 'result' => $result], JSON_THROW_ON_ERROR);
                $DB->update_record('local_mcp_upload', $rec);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
                throw $e;
            }
            self::delete_area($rec, 'uploadsealed');
            self::delete_area($rec, 'uploadchunks');
            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Delete one private area of a session.
     * @param stdClass $rec Upload metadata.
     * @param string $area Private file area.
     */
    private static function delete_area(stdClass $rec, string $area): void {
        get_file_storage()->delete_area_files(context_system::instance()->id, 'local_mcp', $area, (int)$rec->id);
    }

    /**
     * Remove a session and its temporary files; never touch published module content.
     * @param stdClass $rec Upload metadata.
     */
    private static function remove(stdClass $rec): void {
        global $DB;
        self::delete_area($rec, 'uploadchunks');
        self::delete_area($rec, 'uploadsealed');
        $DB->delete_records('local_mcp_upload', ['id' => $rec->id]);
    }

    /**
     * Cancel an unpublished upload.
     * @param array $args Tool arguments.
     * @param authenticated_identity $identity Acting identity.
     * @return array
     */
    public static function abort(array $args, authenticated_identity $identity): array {
        $lock = self::lock($args['upload_id']);
        try {
            $rec = self::owned($args, $identity);
            if (!in_array($rec->state, ['uploading', 'ready'], true)) {
                throw new api_exception('invalid_upload_state', 409);
            }
            self::remove($rec);
            return ['upload_id' => $rec->publicid, 'status' => 'aborted'];
        } finally {
            $lock->release();
        }
    }

    /**
     * Clean expired sessions under their own locks.
     */
    public static function cleanup(): void {
        global $DB;
        $records = $DB->get_records_select('local_mcp_upload', 'expiresat <= ?', [time()], 'id ASC', '*', 0, 100);
        foreach ($records as $rec) {
            try {
                $lock = self::lock($rec->publicid);
            } catch (api_exception $e) {
                continue;
            }
            try {
                $current = $DB->get_record('local_mcp_upload', ['id' => $rec->id]);
                if ($current && (int)$current->expiresat <= time()) {
                    self::remove($current);
                }
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * Erase private upload files for privacy requests.
     * @param int|null $userid User ID or null for all users.
     */
    public static function erase(?int $userid = null): void {
        global $DB;
        foreach ($DB->get_records('local_mcp_upload', $userid === null ? [] : ['userid' => $userid]) as $rec) {
            $lock = self::lock($rec->publicid);
            try {
                self::remove($rec);
            } finally {
                $lock->release();
            }
        }
    }
}
