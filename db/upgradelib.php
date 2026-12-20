<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Helper functions for the upgrade of the plugin
 *
 * @package     mod_customgroups
 * @copyright   2026 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Remove users who are not enrolled from groups, only in module instances that are not applied yet
 * Groups they created are kept without an owner for the other members, or deleted if there are none
 *
 * @return void
 */
function mod_customgroups_upgrade_remove_unenrolled_users() {
    global $DB;

    $notenrolledsql = <<<SQL
        NOT EXISTS (
            SELECT 1
            FROM {user} u
            WHERE u.id = %s.userid
                AND u.deleted = 0
                AND (c.course = :siteid OR EXISTS (
                    SELECT 1
                    FROM {user_enrolments} ue
                        JOIN {enrol} e ON e.id = ue.enrolid
                    WHERE ue.userid = u.id
                        AND e.courseid = c.course
                ))
        )
    SQL;

    $joinids = $DB->get_fieldset_sql(
        'SELECT j.id
           FROM {customgroups_joins} j
           JOIN {customgroups_groups} g ON g.id = j.groupid
           JOIN {customgroups} c ON c.id = g.module
          WHERE c.applied = 0 AND ' . sprintf($notenrolledsql, 'j'),
        ['siteid' => SITEID]
    );
    foreach (array_chunk($joinids, 1000) as $ids) {
        $DB->delete_records_list('customgroups_joins', 'id', $ids);
    }

    $groupids = $DB->get_fieldset_sql(
        'SELECT g.id
           FROM {customgroups_groups} g
           JOIN {customgroups} c ON c.id = g.module
          WHERE c.applied = 0 AND g.userid <> 0 AND ' . sprintf($notenrolledsql, 'g'),
        ['siteid' => SITEID]
    );
    foreach (array_chunk($groupids, 1000) as $ids) {
        [$idssql, $params] = $DB->get_in_or_equal($ids);
        $DB->set_field_select('customgroups_groups', 'userid', 0, "id {$idssql}", $params);
    }

    $abandonedgroups = $DB->get_records_sql_menu(
        "SELECT g.id, ctx.id contextid
           FROM {customgroups_groups} g
           JOIN {customgroups} c ON c.id = g.module
           JOIN {modules} m ON m.name = 'customgroups'
      LEFT JOIN {course_modules} cm ON cm.module = m.id AND cm.instance = c.id
      LEFT JOIN {context} ctx ON ctx.contextlevel = :contextlevel AND ctx.instanceid = cm.id
          WHERE c.applied = 0 AND g.userid = 0
                AND NOT EXISTS (SELECT 1 FROM {customgroups_joins} j WHERE j.groupid = g.id)",
        ['contextlevel' => CONTEXT_MODULE]
    );
    $filestorage = get_file_storage();
    foreach ($abandonedgroups as $groupid => $contextid) {
        if ($contextid) {
            $filestorage->delete_area_files($contextid, 'mod_customgroups', 'groupimages', $groupid);
        }
        $DB->delete_records('customgroups_groups', ['id' => $groupid]);
    }
}
