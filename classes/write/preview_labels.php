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
 * Display labels for authorized confirmation previews.
 *
 * @package   local_mcp
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp\write;

use context;
use context_course;
use stdClass;

/** Keep Moodle display data outside the arguments used to approve a write. */
final class preview_labels {
    /** Return plain text after applying the filters for the target context. */
    public static function label(string $value, context $context): string {
        return self::plain(format_string($value, true, ['context' => $context]));
    }

    /** Convert an already formatted Moodle label to plain text for JSON. */
    public static function plain(string $value): string {
        return trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Return the authorized course identifier and localized course name. */
    public static function course(stdClass $course): array {
        return [
            'courseid' => (int)$course->id,
            'coursename' => self::label($course->fullname, context_course::instance($course->id)),
        ];
    }

    /** A valid operation does not by itself grant access to the target profile. */
    public static function user(stdClass $user, context $context, int $actorid): ?string {
        global $CFG, $USER;
        if ((int)$USER->id !== $actorid) {
            return null;
        }
        if (method_exists(\core\user::class, 'can_view_profile')) {
            $visible = \core\user::can_view_profile($user);
        } else {
            require_once($CFG->dirroot . '/user/lib.php');
            $visible = user_can_view_profile($user);
        }
        if (!$visible) {
            return null;
        }
        return fullname($user, has_capability('moodle/site:viewfullnames', $context, $actorid));
    }
}
