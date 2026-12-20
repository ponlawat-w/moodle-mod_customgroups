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
 * Defines restore_customgroups_activity_task class
 *
 * @package    mod_customgroups
 * @copyright  2026 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

require_once($CFG->dirroot . '/mod/customgroups/backup/moodle2/restore_customgroups_stepslib.php');

/**
 * customgroups restore task that provides all the settings and steps to perform one
 * complete restore of the activity
 */
class restore_customgroups_activity_task extends restore_activity_task {
    /**
     * Define (add) particular settings this activity can have
     */
    protected function define_my_settings() {
        // No particular settings for this activity.
    }

    /**
     * Define (add) particular steps this activity can have
     */
    protected function define_my_steps() {
        $this->add_step(new restore_customgroups_activity_structure_step('customgroups_structure', 'customgroups.xml'));
    }

    /**
     * Define the contents in the activity that must be
     * processed by the link decoder
     * @return restore_decode_content[]
     */
    public static function define_decode_contents() {
        return [
            new restore_decode_content('customgroups', ['intro'], 'customgroups'),
            new restore_decode_content('customgroups_groups', ['description'], 'customgroups_group'),
        ];
    }

    /**
     * Define the decoding rules for links belonging
     * to the activity to be executed by the link decoder
     * @return restore_decode_rule[]
     */
    public static function define_decode_rules() {
        return [
            new restore_decode_rule(
                'CUSTOMGROUPVIEWBYID',
                '/mod/customgroups/view.php?id=$1',
                ['course_module']
            ),
            new restore_decode_rule(
                'CUSTOMGROUPVIEWBYINSTANCE',
                '/mod/customgroups/view.php?instance=$1',
                ['customgroups']
            ),
            new restore_decode_rule(
                'CUSTOMGROUPVIEWBYIDANDG',
                '/mod/customgroups/view.php?id=$1&amp;g=$2',
                ['course_module', 'customgroups_group']
            ),
            new restore_decode_rule(
                'CUSTOMGROUPVIEWBYINSTANCEANDG',
                '/mod/customgroups/view.php?instance=$1&amp;g=$2',
                ['customgroups', 'customgroups_group']
            ),
        ];
    }

    /**
     * Define the restore log rules that will be applied
     * by the restore_logs_processor when restoring
     * customgroups logs. It must return one array
     * of restore_log_rule objects
     * @return array
     */
    public static function define_restore_log_rules() {
        return [];
    }

    /**
     * Define the restore log rules that will be applied
     * by the restore_logs_processor when restoring
     * course logs. It must return one array
     * of restore_log_rule objects
     *
     * Note this is only applied at course level. All activities
     * may define one array here.
     * @return array
     */
    public static function define_restore_log_rules_for_course() {
        return [];
    }
}
