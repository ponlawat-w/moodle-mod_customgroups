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

namespace mod_customgroups;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/customgroups/lib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/backup/moodle2/backup_plan_builder.class.php');
require_once($CFG->dirroot . '/backup/moodle2/restore_plan_builder.class.php');

/**
 * Unit tests for backup, restore and duplication of module instances
 *
 * @package     mod_customgroups
 * @category    test
 * @copyright   2026 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\backup_customgroups_activity_task::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\backup_customgroups_activity_structure_step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_customgroups_activity_task::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_customgroups_activity_structure_step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_customgroups\event\group_applied::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_customgroups\event\group_created::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_customgroups\event\group_deleted::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_customgroups\event\group_joined::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_customgroups\event\group_left::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_customgroups\event\group_updated::class)]
final class restore_test extends \advanced_testcase {
    /** @var int Start date of the original course */
    private const ORIGINAL_STARTDATE = 1_767_225_600;

    /** @var int Start date of the restored course */
    private const RESTORED_STARTDATE = self::ORIGINAL_STARTDATE + 30 * DAYSECS;

    /** @var string[] Settings that are restored without any change */
    private const UNCHANGED_FIELDS = [
        'name',
        'active',
        'introformat',
        'timecreated',
        'timemodified',
        'minmembers',
        'maxmembers',
        'maxmemberspercountry',
    ];

    /**
     * Create a course with a grouping and a module instance, whose every setting is different from its default
     *
     * @param array $settings Module instance settings to override
     * @return \stdClass Module instance record with an additional field cmid
     */
    private function create_instance(array $settings = []): \stdClass {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['startdate' => self::ORIGINAL_STARTDATE]);
        $grouping = $generator->create_grouping(['courseid' => $course->id, 'name' => 'Project groups']);
        $instance = $generator->create_module('customgroups', $settings + [
            'course' => $course->id,
            'name' => 'Find your team',
            'introformat' => FORMAT_HTML,
            'timedeactivated' => self::ORIGINAL_STARTDATE + 10 * DAYSECS,
            'defaultgrouping' => $grouping->id,
            'minmembers' => 2,
            'maxmembers' => 5,
            'maxmemberspercountry' => 3,
        ]);
        $DB->update_record('customgroups', [
            'id' => $instance->id,
            'intro' => '<img src="@@PLUGINFILE@@/intro.png" alt="Intro">' . $this->get_link($instance->cmid),
            'timecreated' => self::ORIGINAL_STARTDATE + 1,
            'timemodified' => self::ORIGINAL_STARTDATE + 2,
        ]);
        get_file_storage()->create_file_from_string([
            'contextid' => \core\context\module::instance($instance->cmid)->id,
            'component' => 'mod_customgroups',
            'filearea' => 'intro',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'intro.png',
        ], 'intro image');
        return $this->get_instance($course->id);
    }

    /**
     * Create a group with two members, an image, and a description linking to the group itself
     *
     * @param \stdClass $instance
     * @param string $name
     * @return int Group ID
     */
    private function create_group(\stdClass $instance, string $name): int {
        global $DB;
        $generator = $this->getDataGenerator();
        $creator = $generator->create_and_enrol((object)['id' => $instance->course]);
        $member = $generator->create_and_enrol((object)['id' => $instance->course]);
        /** @var \mod_customgroups_generator $modgenerator */
        $modgenerator = $generator->get_plugin_generator('mod_customgroups');
        $groupid = $modgenerator->create_group($instance, $creator->id, [$member->id]);
        $DB->update_record('customgroups_groups', [
            'id' => $groupid,
            'name' => $name,
            'description' => $this->get_link($instance->cmid, $groupid),
            'timecreated' => self::ORIGINAL_STARTDATE + 3,
        ]);
        $DB->set_field('customgroups_joins', 'timejoined', self::ORIGINAL_STARTDATE + 4, ['groupid' => $groupid]);
        return $groupid;
    }

    /**
     * Get HTML of a link to a module instance or to one of its groups
     *
     * @param int $cmid
     * @param int|null $groupid
     * @return string
     */
    private function get_link(int $cmid, ?int $groupid = null): string {
        $url = new \core\url('/mod/customgroups/view.php', ['id' => $cmid] + ($groupid ? ['g' => $groupid] : []));
        return '<a href="' . $url->out() . '">Link</a>';
    }

    /**
     * Get the only module instance in a course
     *
     * @param int $courseid
     * @return \stdClass Module instance record with an additional field cmid
     */
    private function get_instance(int $courseid): \stdClass {
        global $DB;
        $instance = $DB->get_record('customgroups', ['course' => $courseid], '*', MUST_EXIST);
        $instance->cmid = get_coursemodule_from_instance('customgroups', $instance->id, $courseid, false, MUST_EXIST)->id;
        return $instance;
    }

    /**
     * Get groups of a module instance by name, with user IDs and times of their joins
     *
     * @param int $instanceid
     * @return \stdClass[]
     */
    private function get_groups(int $instanceid): array {
        global $DB;
        $groups = [];
        foreach ($DB->get_records('customgroups_groups', ['module' => $instanceid], 'name') as $group) {
            $group->joins = $DB->get_records_menu(
                'customgroups_joins',
                ['groupid' => $group->id],
                'userid',
                'userid, timejoined'
            );
            $groups[$group->name] = $group;
        }
        return $groups;
    }

    /**
     * Get contents of files in a file area
     *
     * @param int $cmid
     * @param string $filearea
     * @return string[] indexed by item ID and file name
     */
    private function get_files(int $cmid, string $filearea): array {
        $files = get_file_storage()->get_area_files(
            \core\context\module::instance($cmid)->id,
            'mod_customgroups',
            $filearea,
            false,
            'itemid',
            false
        );
        $contents = [];
        foreach ($files as $file) {
            $contents["{$file->get_itemid()}/{$file->get_filename()}"] = $file->get_content();
        }
        return $contents;
    }

    /**
     * Back up a course and restore it to a new course
     *
     * @param int $courseid
     * @param array $backupsettings Values of backup settings by name
     * @param array $restoresettings Values of restore settings by name
     * @return int New course ID
     */
    private function backup_and_restore(int $courseid, array $backupsettings = [], array $restoresettings = []): int {
        global $CFG, $USER;
        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $backup = new \backup_controller(
            \backup::TYPE_1COURSE,
            $courseid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        foreach (array_merge(['users' => true], $backupsettings) as $name => $value) {
            $backup->get_plan()->get_setting($name)->set_value($value);
        }
        $backup->execute_plan();
        $directory = "customgroups_{$courseid}";
        $backup->get_results()['backup_destination']->extract_to_pathname(
            get_file_packer('application/vnd.moodle.backup'),
            make_backup_temp_directory($directory)
        );
        $backup->destroy();

        $newcourseid = \restore_dbops::create_new_course('Restored', "restored{$courseid}", get_course($courseid)->category);
        $restore = new \restore_controller(
            $directory,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        foreach ($restoresettings + ['course_startdate' => self::RESTORED_STARTDATE] as $name => $value) {
            $restore->get_plan()->get_setting($name)->set_value($value);
        }
        $this->assertTrue($restore->execute_precheck());
        $restore->execute_plan();
        $restore->destroy();

        return $newcourseid;
    }

    /**
     * Assert that settings of a module instance are restored, except the applied status
     *
     * @param \stdClass $original
     * @param \stdClass $restored
     * @return void
     */
    private function assert_settings_restored(\stdClass $original, \stdClass $restored): void {
        global $DB;
        $this->assertNotEquals($original->id, $restored->id);
        foreach (self::UNCHANGED_FIELDS as $field) {
            $this->assertSame($original->$field, $restored->$field, $field);
        }
        $this->assertEquals(
            str_replace($this->get_link($original->cmid), $this->get_link($restored->cmid), $original->intro),
            $restored->intro
        );
        $this->assertSame(['0/intro.png' => 'intro image'], $this->get_files($restored->cmid, 'intro'));
        $this->assertEquals(self::RESTORED_STARTDATE + 10 * DAYSECS, $restored->timedeactivated);
        $this->assertNotEquals($original->defaultgrouping, $restored->defaultgrouping);
        $this->assertEquals(
            $DB->get_field('groupings', 'id', ['courseid' => $restored->course, 'name' => 'Project groups']),
            $restored->defaultgrouping
        );
    }

    /**
     * Everything is restored with user data
     *
     * @param int $applied
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('restore_with_user_data_provider')]
    public function test_restore_with_user_data(int $applied): void {
        global $DB;
        $original = $this->create_instance(['active' => 1 - $applied]);
        $this->create_group($original, 'Alpha');
        $this->create_group($original, 'Beta');
        $DB->set_field('customgroups', 'applied', $applied, ['id' => $original->id]);

        $restored = $this->get_instance($this->backup_and_restore($original->course));

        $this->assert_settings_restored($original, $restored);
        $this->assertEquals($applied, $restored->applied);
        $originalgroups = $this->get_groups($original->id);
        $restoredgroups = $this->get_groups($restored->id);
        $this->assertSame(['Alpha', 'Beta'], array_keys($restoredgroups));
        $expectedimages = [];
        foreach ($restoredgroups as $name => $group) {
            $this->assertEquals($restored->course, $group->course);
            $this->assertEquals($this->get_link($restored->cmid, $group->id), $group->description);
            $this->assertCount(2, $group->joins);
            foreach (['descriptionformat', 'userid', 'timecreated', 'joins'] as $field) {
                $this->assertEquals($originalgroups[$name]->$field, $group->$field, $field);
            }
            $expectedimages["{$group->id}/image.png"] = 'image';
        }
        $this->assertEquals($expectedimages, $this->get_files($restored->cmid, 'groupimages'));
    }

    /**
     * A group without an owner is restored without an owner, and with its members
     *
     * @return void
     */
    public function test_restore_group_without_owner(): void {
        global $DB;
        $original = $this->create_instance();
        $groupid = $this->create_group($original, 'Alpha');
        $ownerid = $DB->get_field('customgroups_groups', 'userid', ['id' => $groupid], MUST_EXIST);
        customgroups_removeuserfrominstance($original, $ownerid);

        $restored = $this->get_instance($this->backup_and_restore($original->course));

        $originalgroup = $this->get_groups($original->id)['Alpha'];
        $restoredgroup = $this->get_groups($restored->id)['Alpha'];
        $this->assertEquals(0, $restoredgroup->userid);
        $this->assertCount(1, $restoredgroup->joins);
        $this->assertEquals($originalgroup->joins, $restoredgroup->joins);
        $this->assertSame(["{$restoredgroup->id}/image.png" => 'image'], $this->get_files($restored->cmid, 'groupimages'));
    }

    /**
     * Links to groups still lead to the right groups in a copy of a copy
     *
     * @return void
     */
    public function test_restore_twice(): void {
        $original = $this->create_instance();
        $this->create_group($original, 'Alpha');

        $restored = $this->get_instance($this->backup_and_restore($this->backup_and_restore($original->course)));

        $group = $this->get_groups($restored->id)['Alpha'];
        $this->assertEquals($this->get_link($restored->cmid, $group->id), $group->description);
    }

    /**
     * Data provider for test_restore_with_user_data
     *
     * @return array
     */
    public static function restore_with_user_data_provider(): array {
        return [
            'not applied' => [0],
            'already applied' => [1],
        ];
    }

    /**
     * Groups are left out without user data, and the restored instance can be applied even if the original already was
     *
     * @param array $backupsettings
     * @param array $restoresettings
     * @param bool $isactivityonly True to exclude user data of the module instance only
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('restore_without_user_data_provider')]
    public function test_restore_without_user_data(
        array $backupsettings,
        array $restoresettings,
        bool $isactivityonly = false
    ): void {
        global $DB;
        $original = $this->create_instance();
        $this->create_group($original, 'Alpha');
        $DB->set_field('customgroups', 'applied', 1, ['id' => $original->id]);
        if ($isactivityonly) {
            $backupsettings["customgroups_{$original->cmid}_userinfo"] = false;
        }

        $restored = $this->get_instance($this->backup_and_restore($original->course, $backupsettings, $restoresettings));

        $this->assert_settings_restored($original, $restored);
        $this->assertEquals(0, $restored->applied);
        $this->assertSame([], $this->get_groups($restored->id));
        $this->assertSame([], $this->get_files($restored->cmid, 'groupimages'));
        $this->assertEquals(1, $DB->count_records('customgroups_groups'));
        $this->assertEquals(2, $DB->count_records('customgroups_joins'));
    }

    /**
     * Data provider for test_restore_without_user_data
     *
     * @return array
     */
    public static function restore_without_user_data_provider(): array {
        return [
            'excluded from the backup' => [['users' => false], []],
            'excluded from the backup for this activity only' => [[], [], true],
            'excluded when restoring' => [[], ['users' => false]],
        ];
    }

    /**
     * Settings that are not set stay not set
     *
     * @return void
     */
    public function test_restore_empty_settings(): void {
        $original = $this->create_instance(['timedeactivated' => null, 'defaultgrouping' => 0]);

        $restored = $this->get_instance($this->backup_and_restore($original->course));

        $this->assertNull($restored->timedeactivated);
        $this->assertEquals(0, $restored->defaultgrouping);
    }

    /**
     * The grouping is not set when the backup does not include it
     *
     * @return void
     */
    public function test_restore_without_groupings(): void {
        $original = $this->create_instance();

        $restored = $this->get_instance($this->backup_and_restore($original->course, ['groups' => false]));

        $this->assertNotEquals(0, $original->defaultgrouping);
        $this->assertEquals(0, $restored->defaultgrouping);
    }

    /**
     * Applying a restored instance creates groups in the grouping of its own course only
     *
     * @return void
     */
    public function test_apply_restored_instance(): void {
        global $DB;
        $original = $this->create_instance();
        $this->create_group($original, 'Alpha');

        $restored = $this->get_instance($this->backup_and_restore($original->course));
        customgroups_applymodule($restored);

        $this->assertCount(1, groups_get_all_groups($restored->course, 0, $restored->defaultgrouping));
        $this->assertCount(0, groups_get_all_groups($original->course));
        $this->assertEquals(0, $DB->count_records('groupings_groups', ['groupingid' => $original->defaultgrouping]));
        $this->assertEquals(0, $DB->get_field('customgroups', 'applied', ['id' => $original->id]));
    }

    /**
     * A custom group with the same ID as a course group does not change where content of other activities is restored
     *
     * @return void
     */
    public function test_restore_keeps_course_groups_of_other_activities(): void {
        global $DB, $USER;
        $original = $this->create_instance();
        $generator = $this->getDataGenerator();
        $coursegroup = $generator->create_group(['courseid' => $original->course, 'name' => 'Course group']);
        $DB->import_record('customgroups_groups', [
            'id' => $coursegroup->id,
            'module' => $original->id,
            'course' => $original->course,
            'name' => 'Alpha',
            'description' => '',
            'descriptionformat' => FORMAT_HTML,
            'userid' => $USER->id,
            'timecreated' => time(),
        ]);
        $forum = $generator->create_module('forum', ['course' => $original->course]);
        $generator->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $original->course,
            'forum' => $forum->id,
            'userid' => $USER->id,
            'groupid' => $coursegroup->id,
        ]);

        $restoredcourseid = $this->backup_and_restore($original->course);

        $this->assertEquals(
            $DB->get_field('groups', 'id', ['courseid' => $restoredcourseid, 'name' => 'Course group']),
            $DB->get_field('forum_discussions', 'groupid', ['course' => $restoredcourseid])
        );
    }

    /**
     * Duplicating in the same course keeps the settings and the grouping, without groups
     *
     * @return void
     */
    public function test_duplicate(): void {
        global $DB;
        $original = $this->create_instance();
        $this->create_group($original, 'Alpha');
        $DB->set_field('customgroups', 'applied', 1, ['id' => $original->id]);

        $cm = get_fast_modinfo($original->course)->get_cm($original->cmid);
        $duplicatedcm = duplicate_module(get_course($original->course), $cm);

        $duplicated = $DB->get_record('customgroups', ['id' => $duplicatedcm->instance], '*', MUST_EXIST);
        $this->assertEquals($original->defaultgrouping, $duplicated->defaultgrouping);
        $this->assertEquals($original->timedeactivated, $duplicated->timedeactivated);
        foreach (['active', 'minmembers', 'maxmembers', 'maxmemberspercountry'] as $field) {
            $this->assertSame($original->$field, $duplicated->$field, $field);
        }
        $this->assertEquals(0, $duplicated->applied);
        $this->assertSame([], $this->get_groups($duplicated->id));
        $this->assertSame(['0/intro.png' => 'intro image'], $this->get_files($duplicatedcm->id, 'intro'));
    }

    /**
     * Restored logs refer to the restored records, and to nothing for records that no longer exist
     *
     * @return void
     */
    public function test_restore_logs(): void {
        global $DB;
        $this->preventResetByRollback();
        $original = $this->create_instance();
        $this->create_group($original, 'Alpha');
        $group = $DB->get_record('customgroups_groups', ['module' => $original->id], '*', MUST_EXIST);
        $leaver = $this->getDataGenerator()->create_and_enrol((object)['id' => $original->course]);
        $context = \core\context\module::instance($original->cmid);
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
        $deletedgroupid = $this->create_group($original, 'Deleted');

        $this->setUser($group->userid);
        \mod_customgroups\event\group_created::createfromid($group->id, $context)->trigger();
        \mod_customgroups\event\group_updated::createfromrecord($group, $context)->trigger();
        $join = $DB->get_record('customgroups_joins', ['groupid' => $group->id, 'userid' => $group->userid], '*', MUST_EXIST);
        \mod_customgroups\event\group_joined::createfromrecord($join, $join->id, $context)->trigger();
        customgroups_joingroup($group->id, $context, $leaver->id);
        customgroups_leavegroup($group->id, $context, $leaver->id);
        customgroups_deletegroup($context, $deletedgroupid);
        \mod_customgroups\event\group_applied::createfrommoduleinstanceid($original->id)->trigger();
        $this->setAdminUser();
        $this->assertEquals(7, $DB->count_records('logstore_standard_log', ['component' => 'mod_customgroups']));

        $restored = $this->get_instance($this->backup_and_restore($original->course, ['logs' => true], ['logs' => true]));

        $restoredgroup = $this->get_groups($restored->id)['Alpha'];
        $restoredjoinid = $DB->get_field(
            'customgroups_joins',
            'id',
            ['groupid' => $restoredgroup->id, 'userid' => $join->userid],
            MUST_EXIST
        );
        $notfound = \core\event\base::NOT_FOUND;
        $expected = [
            ['group_created', $restoredgroup->id, null],
            ['group_updated', $restoredgroup->id, null],
            ['group_joined', $restoredjoinid, $restoredgroup->id],
            ['group_joined', $notfound, $restoredgroup->id],
            ['group_left', $notfound, $restoredgroup->id],
            ['group_deleted', $notfound, null],
            ['group_applied', $restored->id, null],
        ];
        $logs = $DB->get_records(
            'logstore_standard_log',
            ['component' => 'mod_customgroups', 'courseid' => $restored->course],
            'id'
        );
        $actual = [];
        foreach ($logs as $log) {
            $other = \tool_log\local\privacy\helper::decode_other($log->other);
            $actual[] = [substr(strrchr($log->eventname, '\\'), 1), $log->objectid, $other['groupid'] ?? null];
        }
        $this->assertEquals($expected, $actual);
        $this->assertDebuggingNotCalled();
    }
}
