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
require_once($CFG->dirroot . '/mod/customgroups/db/upgradelib.php');
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Unit tests for members who are no longer in the course, and for groups left without an owner
 *
 * @package     mod_customgroups
 * @category    test
 * @copyright   2026 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_customgroups\observer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_customgroups\event\group_left::class)]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_removeunenrolleduser')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_removeuserfrominstance')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_getusergroups')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_deletegroupifabandoned')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_leavegroupifjoined')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_countnotenrolledmembers')]
#[\PHPUnit\Framework\Attributes\CoversFunction('mod_customgroups_upgrade_remove_unenrolled_users')]
final class unenrol_test extends \advanced_testcase {
    /**
     * Create a module instance
     *
     * @param int|null $courseid Course ID, or null to create a new course
     * @param array $settings Module instance settings
     * @return \stdClass
     */
    private function create_instance(?int $courseid = null, array $settings = []): \stdClass {
        $courseid ??= $this->getDataGenerator()->create_course()->id;
        return $this->get_generator()->create_instance($settings + ['course' => $courseid]);
    }

    /**
     * Get generator of the module
     *
     * @return \mod_customgroups_generator
     */
    private function get_generator(): \mod_customgroups_generator {
        /** @var \mod_customgroups_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_customgroups');
        return $generator;
    }

    /**
     * Create students in the course of a module instance
     *
     * @param \stdClass $instance
     * @param int $count
     * @return int[] User IDs
     */
    private function create_students(\stdClass $instance, int $count): array {
        $userids = [];
        for ($i = 0; $i < $count; $i++) {
            $userids[] = (int)$this->getDataGenerator()->create_and_enrol((object)['id' => $instance->course])->id;
        }
        return $userids;
    }

    /**
     * Unenrol a user from a course
     *
     * @param int $courseid
     * @param int $userid
     * @param string $method Enrolment method
     * @return void
     */
    private function unenrol(int $courseid, int $userid, string $method = 'manual'): void {
        global $DB;
        $enrolinstance = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => $method], '*', MUST_EXIST);
        enrol_get_plugin($method)->unenrol_user($enrolinstance, $userid);
    }

    /**
     * Remove every enrolment of a user without events, as if it had happened before this plugin handled them
     *
     * @param int $userid
     * @return void
     */
    private function unenrol_silently(int $userid): void {
        global $DB;
        $DB->delete_records('user_enrolments', ['userid' => $userid]);
    }

    /**
     * Assert the owner, the members and the image of a group
     *
     * @param \stdClass $instance
     * @param int $groupid
     * @param int $ownerid 0 for no owner
     * @param int[] $memberids
     * @param bool $hasimage
     * @return void
     */
    private function assert_group(
        \stdClass $instance,
        int $groupid,
        int $ownerid,
        array $memberids,
        bool $hasimage = true
    ): void {
        global $DB;
        $this->assertEquals($ownerid, $DB->get_field('customgroups_groups', 'userid', ['id' => $groupid], MUST_EXIST));
        $this->assertEquals($memberids, array_values(array_column(customgroups_getmembers($groupid), 'userid')));
        $this->assertSame($hasimage, $this->has_image($instance, $groupid));
    }

    /**
     * Assert that a group is deleted together with its members and its image
     *
     * @param \stdClass $instance
     * @param int $groupid
     * @return void
     */
    private function assert_group_deleted(\stdClass $instance, int $groupid): void {
        global $DB;
        $this->assertFalse($DB->record_exists('customgroups_groups', ['id' => $groupid]));
        $this->assertFalse($DB->record_exists('customgroups_joins', ['groupid' => $groupid]));
        $this->assertFalse($this->has_image($instance, $groupid));
    }

    /**
     * True if a group has an image
     *
     * @param \stdClass $instance
     * @param int $groupid
     * @return bool
     */
    private function has_image(\stdClass $instance, int $groupid): bool {
        $contextid = \core\context\module::instance($instance->cmid)->id;
        return !get_file_storage()->is_area_empty($contextid, 'mod_customgroups', 'groupimages', $groupid);
    }

    /**
     * A member who is unenrolled loses the place in the group, which can then be taken by another student
     *
     * @param int $active
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\TestWith([1])]
    #[\PHPUnit\Framework\Attributes\TestWith([0])]
    public function test_member_unenrolled(int $active): void {
        $this->resetAfterTest();
        $instance = $this->create_instance(null, ['active' => $active, 'maxmembers' => 2]);
        [$owner, $member, $student] = $this->create_students($instance, 3);
        $groupid = $this->get_generator()->create_group($instance, $owner, [$member]);
        $context = \core\context\module::instance($instance->cmid);
        $this->assertFalse(customgroups_canjoingroup($groupid, $instance, $context, \core_user::get_user($student)));

        $this->unenrol($instance->course, $member);

        $this->assert_group($instance, $groupid, $owner, [$owner]);
        $this->assertSame(
            (bool)$active,
            customgroups_canjoingroup($groupid, $instance, $context, \core_user::get_user($student))
        );
    }

    /**
     * A user stays in the group while there is still an enrolment, even if it is suspended
     *
     * @return void
     */
    public function test_not_last_enrolment(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        [$owner] = $this->create_students($instance, 1);
        $groupid = $this->get_generator()->create_group($instance, $owner);
        $generator = $this->getDataGenerator();
        $generator->enrol_user($owner, $instance->course, 'student', 'self', 0, 0, ENROL_USER_SUSPENDED);

        $this->unenrol($instance->course, $owner);
        $this->assert_group($instance, $groupid, $owner, [$owner]);

        $this->unenrol($instance->course, $owner, 'self');
        $this->assert_group_deleted($instance, $groupid);
    }

    /**
     * Only module instances that are not applied yet in the same course are changed
     *
     * @return void
     */
    public function test_other_instances(): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $sameinstance = $this->create_instance($instance->course);
        $appliedinstance = $this->create_instance($instance->course);
        $otherinstance = $this->create_instance();
        [$owner, $member] = $this->create_students($instance, 2);
        $this->getDataGenerator()->enrol_user($owner, $otherinstance->course);
        $groupids = [];
        foreach ([$instance, $sameinstance, $appliedinstance, $otherinstance] as $i => $eachinstance) {
            $groupids[$i] = $this->get_generator()->create_group($eachinstance, $owner, [$member]);
        }
        $DB->set_field('customgroups', 'applied', 1, ['id' => $appliedinstance->id]);

        $this->unenrol($instance->course, $owner);
        $this->assert_group($instance, $groupids[0], 0, [$member]);
        $this->assert_group($sameinstance, $groupids[1], 0, [$member]);
        $this->assert_group($appliedinstance, $groupids[2], $owner, [$owner, $member]);
        $this->assert_group($otherinstance, $groupids[3], $owner, [$owner, $member]);

        delete_user(\core_user::get_user($owner));
        $this->assert_group($appliedinstance, $groupids[2], $owner, [$owner, $member]);
        $this->assert_group($otherinstance, $groupids[3], 0, [$member], false);
    }

    /**
     * A deleted user is removed from groups even if the enrolment method is disabled
     *
     * @return void
     */
    public function test_user_deleted(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        [$owner, $member] = $this->create_students($instance, 2);
        $groupid = $this->get_generator()->create_group($instance, $owner, [$member]);
        set_config('enrol_plugins_enabled', '');

        delete_user(\core_user::get_user($member));
        $this->assert_group($instance, $groupid, $owner, [$owner]);

        delete_user(\core_user::get_user($owner));
        $this->assert_group_deleted($instance, $groupid);
    }

    /**
     * A group without an owner can still be joined and left, and is deleted when the last member leaves
     *
     * @return void
     */
    public function test_group_without_owner(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $context = \core\context\module::instance($instance->cmid);
        [$owner, $member, $student] = $this->create_students($instance, 3);
        $groupid = $this->get_generator()->create_group($instance, $owner, [$member]);
        $this->unenrol($instance->course, $owner);

        $this->setUser($student);
        customgroups_joingroupifallowed($groupid, $instance->id, $context);
        $this->assert_group($instance, $groupid, 0, [$member, $student]);
        customgroups_leavegroupifjoined($groupid, $instance->id, $context);
        $this->assert_group($instance, $groupid, 0, [$member]);

        $this->setUser($member);
        customgroups_leavegroupifjoined($groupid, $instance->id, $context);
        $this->assert_group_deleted($instance, $groupid);
        customgroups_leavegroupifjoined($groupid, $instance->id, $context);
        $this->assertTrue(customgroups_cancreategroup($context, $instance->id));
    }

    /**
     * A group without an owner is deleted when the last member is unenrolled
     *
     * @return void
     */
    public function test_last_member_unenrolled(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        [$owner, $member] = $this->create_students($instance, 2);
        $groupid = $this->get_generator()->create_group($instance, $owner, [$member]);

        $this->unenrol($instance->course, $owner);
        $this->assert_group($instance, $groupid, 0, [$member]);
        $this->unenrol($instance->course, $member);
        $this->assert_group_deleted($instance, $groupid);
    }

    /**
     * An owner who is enrolled again does not get the group back, and can join or create a group like any other student
     *
     * @return void
     */
    public function test_owner_enrolled_again(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $context = \core\context\module::instance($instance->cmid);
        [$owner, $member] = $this->create_students($instance, 2);
        $groupid = $this->get_generator()->create_group($instance, $owner, [$member]);
        $this->unenrol($instance->course, $owner);

        $this->getDataGenerator()->enrol_user($owner, $instance->course);
        $this->assert_group($instance, $groupid, 0, [$member]);
        $this->assertTrue(customgroups_cancreategroup($context, $instance->id, $owner));

        $this->setUser($owner);
        customgroups_joingroupifallowed($groupid, $instance->id, $context);
        $this->assert_group($instance, $groupid, 0, [$member, $owner]);
        customgroups_leavegroupifjoined($groupid, $instance->id, $context);
        $this->assert_group($instance, $groupid, 0, [$member]);
    }

    /**
     * Logs tell who was removed from the group, and who did it
     *
     * @return void
     */
    public function test_events(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        [$owner, $member, $student] = $this->create_students($instance, 3);
        $groupid = $this->get_generator()->create_group($instance, $owner, [$member, $student]);
        $teacher = $this->getDataGenerator()->create_and_enrol((object)['id' => $instance->course], 'editingteacher');
        $this->setUser($teacher);
        $sink = $this->redirectEvents();
        customgroups_removeunenrolleduser($member, $instance->course);
        $this->setUser($student);
        customgroups_leavegroupifjoined($groupid, $instance->id, \core\context\module::instance($instance->cmid));
        $events = $sink->get_events();

        $this->assertCount(2, $events);
        $this->assertContainsOnlyInstancesOf(event\group_left::class, $events);
        $this->assertEquals([$member, $student], array_map(fn($event) => $event->relateduserid, $events));
        $this->assertSame(
            "The user with the id '{$member}' was removed from a custom group with id {$groupid}"
                . " because of an action of the user with the id '{$teacher->id}'.",
            $events[0]->get_description()
        );
        $this->assertSame(
            "The user with the id '{$student}' left a custom group with id {$groupid}.",
            $events[1]->get_description()
        );
        $this->assertDebuggingNotCalled();
    }

    /**
     * A group without an owner is applied like any other
     *
     * @return void
     */
    public function test_apply_group_without_owner(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance(null, ['minmembers' => 2]);
        [$owner, $member, $student] = $this->create_students($instance, 3);
        $this->get_generator()->create_group($instance, $owner, [$member, $student]);
        $this->unenrol($instance->course, $owner);

        customgroups_applymodule($instance);

        $coursegroups = groups_get_all_groups($instance->course);
        $this->assertCount(1, $coursegroups);
        $this->assertEqualsCanonicalizing([$member, $student], array_keys(groups_get_members(reset($coursegroups)->id, 'u.id')));
    }

    /**
     * The number of members who are not enrolled is the number of members skipped when applying
     *
     * @return void
     */
    public function test_count_not_enrolled_members(): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        [$owner, $suspended, $unenrolled, $otherowner] = $this->create_students($instance, 4);
        $admin = get_admin()->id;
        $groupid = $this->get_generator()->create_group($instance, $owner, [$suspended, $unenrolled, $admin]);
        $othergroupid = $this->get_generator()->create_group($instance, $otherowner);
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $suspended]);
        $this->unenrol_silently($unenrolled);
        $this->unenrol_silently($otherowner);

        $this->assertSame(0, customgroups_countnotenrolledmembers($instance, []));
        $this->assertSame(2, customgroups_countnotenrolledmembers($instance, [$groupid]));
        $this->assertSame(3, customgroups_countnotenrolledmembers($instance, [$groupid, $othergroupid]));

        customgroups_applymodule($instance);
        $appliedcount = $DB->count_records_sql(
            'SELECT COUNT(1) FROM {groups_members} gm JOIN {groups} g ON g.id = gm.groupid WHERE g.courseid = ?',
            [$instance->course]
        );
        $this->assertSame(5 - 3, $appliedcount);
    }

    /**
     * Upgrading applies the same rules to users who left before, and upgrading again changes nothing more
     *
     * @return void
     */
    public function test_upgrade(): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $closedinstance = $this->create_instance($instance->course, ['active' => 0]);
        $appliedinstance = $this->create_instance($instance->course);
        $siteinstance = $this->create_instance(SITEID);
        $DB->set_field('customgroups', 'applied', 1, ['id' => $appliedinstance->id]);
        [$owner, $member, $suspended, $left, $deleted] = $this->create_students($instance, 5);
        $othercoursestudent = $this->getDataGenerator()->create_and_enrol($this->getDataGenerator()->create_course())->id;
        $admin = get_admin()->id;
        $generator = $this->get_generator();
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $suspended]);

        $kept = $generator->create_group($instance, $owner, [$suspended, $left, $othercoursestudent, $admin]);
        $withoutowner = $generator->create_group($closedinstance, $left, [$member, $deleted]);
        $abandoned = $generator->create_group($instance, $left, [$deleted]);
        $empty = $generator->create_group($closedinstance, $owner);
        $DB->delete_records('customgroups_joins', ['groupid' => $empty]);
        $applied = $generator->create_group($appliedinstance, $left, [$member, $deleted]);
        $site = $generator->create_group($siteinstance, $left, [$deleted]);
        $this->unenrol_silently($left);
        $this->unenrol_silently($deleted);
        $DB->set_field('user', 'deleted', 1, ['id' => $deleted]);

        for ($i = 0; $i < 2; $i++) {
            mod_customgroups_upgrade_remove_unenrolled_users();

            $this->assert_group($instance, $kept, $owner, [$owner, $suspended]);
            $this->assert_group($closedinstance, $withoutowner, 0, [$member]);
            $this->assert_group_deleted($instance, $abandoned);
            $this->assert_group($closedinstance, $empty, $owner, []);
            $this->assert_group($appliedinstance, $applied, $left, [$left, $member, $deleted]);
            $this->assert_group($siteinstance, $site, $left, [$left]);
        }
    }

    /**
     * Deleting a course still deletes everything
     *
     * @return void
     */
    public function test_delete_course(): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        [$owner, $member, $student] = $this->create_students($instance, 3);
        $this->get_generator()->create_group($instance, $owner, [$member]);
        $this->get_generator()->create_group($instance, $student);
        $this->unenrol($instance->course, $owner);

        delete_course($instance->course, false);

        foreach (['customgroups', 'customgroups_groups', 'customgroups_joins'] as $table) {
            $this->assertSame(0, $DB->count_records($table));
        }
        $this->assertDebuggingNotCalled();
    }
}
