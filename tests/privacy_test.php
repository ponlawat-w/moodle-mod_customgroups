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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_customgroups\privacy\provider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/customgroups/lib.php');

/**
 * Unit tests for the privacy provider, and for personal content of deleted accounts
 *
 * @package     mod_customgroups
 * @category    test
 * @copyright   2026 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(hook_callbacks::class)]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_clearownedgroups')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_cleargroupcontent')]
final class privacy_test extends \core_privacy\tests\provider_testcase {
    /** @var string Description of every group */
    private const DESCRIPTION = 'Write to the owner';

    /** @var string Delete the data of each user separately, as for a request from the user */
    private const FOR_USER = 'for_user';

    /** @var string Delete the data of many users at once, as for expired data */
    private const FOR_USERS = 'for_users';

    /**
     * Create a module instance
     *
     * @param int|null $courseid Course ID, or null to create a new course
     * @return \stdClass
     */
    private function create_instance(?int $courseid = null): \stdClass {
        $courseid ??= $this->getDataGenerator()->create_course()->id;
        return $this->get_generator()->create_instance(['course' => $courseid]);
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
     * Create a group with a description and an image
     *
     * @param \stdClass $instance
     * @param int $ownerid 0 for no owner
     * @param int[] $memberids Other members' user IDs
     * @return int Group ID
     */
    private function create_group(\stdClass $instance, int $ownerid, array $memberids = []): int {
        global $DB;
        $groupid = $this->get_generator()->create_group($instance, $ownerid, $memberids);
        $DB->set_field('customgroups_groups', 'description', self::DESCRIPTION, ['id' => $groupid]);
        $DB->delete_records('customgroups_joins', ['userid' => 0]);
        return $groupid;
    }

    /**
     * Delete data of users in module instances
     *
     * @param string $method
     * @param \stdClass[] $instances
     * @param int[] $userids
     * @return void
     */
    private function delete_data(string $method, array $instances, array $userids): void {
        $contexts = array_map(fn($instance) => \core\context\module::instance($instance->cmid), $instances);
        if ($method == self::FOR_USER) {
            foreach ($userids as $userid) {
                provider::delete_data_for_user(new approved_contextlist(
                    \core_user::get_user($userid),
                    'mod_customgroups',
                    array_column($contexts, 'id')
                ));
            }
            return;
        }
        foreach ($contexts as $context) {
            provider::delete_data_for_users(new approved_userlist($context, 'mod_customgroups', $userids));
        }
    }

    /**
     * Assert the owner, the members, the description and the image of a group, whose name is always kept
     *
     * @param \stdClass $instance
     * @param int $groupid
     * @param int $ownerid 0 for no owner
     * @param int[] $memberids
     * @param bool $iscontentkept True if the description and the image are kept
     * @return void
     */
    private function assert_group(
        \stdClass $instance,
        int $groupid,
        int $ownerid,
        array $memberids,
        bool $iscontentkept = true
    ): void {
        global $DB;
        $group = $DB->get_record('customgroups_groups', ['id' => $groupid], '*', MUST_EXIST);
        $this->assertEquals($ownerid, $group->userid);
        $this->assertStringStartsWith('Custom group', $group->name);
        $this->assertSame($iscontentkept ? self::DESCRIPTION : '', $group->description);
        $this->assertSame($iscontentkept, $this->has_image($instance, $groupid));
        $this->assertEquals($memberids, array_values(array_column(customgroups_getmembers($groupid), 'userid')));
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
     * Contexts of a user are those of module instances where the user owns or is in a group
     *
     * @return void
     */
    public function test_get_contexts_for_userid(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $otherinstance = $this->create_instance($instance->course);
        $this->create_instance($instance->course);
        [$user, $other] = $this->create_students($instance, 2);
        $this->create_group($instance, $user);
        $this->create_group($otherinstance, $other, [$user]);

        $this->assertEqualsCanonicalizing(
            [\core\context\module::instance($instance->cmid)->id, \core\context\module::instance($otherinstance->cmid)->id],
            provider::get_contexts_for_userid($user)->get_contextids()
        );
        $this->assertEquals(
            [\core\context\module::instance($otherinstance->cmid)->id],
            provider::get_contexts_for_userid($other)->get_contextids()
        );
    }

    /**
     * Users in a module instance are owners and members of its groups, and nobody in any other context
     *
     * @return void
     */
    public function test_get_users_in_context(): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $otherinstance = $this->create_instance($instance->course);
        [$owner, $member, $ownernotmember, $lonelymember, $other] = $this->create_students($instance, 5);
        $this->create_group($instance, $owner, [$member]);
        $DB->delete_records('customgroups_joins', ['groupid' => $this->create_group($instance, $ownernotmember)]);
        $this->create_group($instance, 0, [$lonelymember]);
        $this->create_group($otherinstance, $other);

        $userlist = new userlist(\core\context\module::instance($instance->cmid), 'mod_customgroups');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$owner, $member, $ownernotmember, $lonelymember], $userlist->get_userids());

        $userlist = new userlist(\core\context\course::instance($instance->course), 'mod_customgroups');
        provider::get_users_in_context($userlist);
        $this->assertSame([], $userlist->get_userids());
    }

    /**
     * Deleting data of an owner keeps the group for the other members, without what the owner wrote and uploaded
     *
     * @param string $method
     * @param int $applied
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USER, 0])]
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USER, 1])]
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USERS, 0])]
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USERS, 1])]
    public function test_delete_owner(string $method, int $applied): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $DB->set_field('customgroups', 'applied', $applied, ['id' => $instance->id]);
        [$owner, $member, $otherowner] = $this->create_students($instance, 3);
        $groupid = $this->create_group($instance, $owner, [$member]);
        $othergroupid = $this->create_group($instance, $otherowner);

        $this->delete_data($method, [$instance], [$owner]);
        $this->assert_group($instance, $groupid, 0, [$member], false);
        $this->assert_group($instance, $othergroupid, $otherowner, [$otherowner]);

        $this->delete_data($method, [$instance], [$member]);
        $this->assert_group_deleted($instance, $groupid);
        $this->assert_group($instance, $othergroupid, $otherowner, [$otherowner]);
    }

    /**
     * Deleting data of a member removes the member only
     *
     * @param string $method
     * @param int $applied
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USER, 0])]
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USER, 1])]
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USERS, 0])]
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USERS, 1])]
    public function test_delete_member(string $method, int $applied): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $DB->set_field('customgroups', 'applied', $applied, ['id' => $instance->id]);
        [$owner, $member, $othermember] = $this->create_students($instance, 3);
        $groupid = $this->create_group($instance, $owner, [$member, $othermember]);

        $this->delete_data($method, [$instance], [$member]);

        $this->assert_group($instance, $groupid, $owner, [$owner, $othermember]);
    }

    /**
     * Data of several users is deleted only in the given module instances, and groups with nobody left are deleted
     *
     * @param string $method
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USER])]
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USERS])]
    public function test_delete_several_users(string $method): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $secondinstance = $this->create_instance($instance->course);
        $otherinstance = $this->create_instance($instance->course);
        [$owner, $member, $kept] = $this->create_students($instance, 3);
        $deletedgroupid = $this->create_group($instance, $owner, [$member]);
        $withoutownerid = $this->create_group($instance, 0, [$kept]);
        $secondgroupid = $this->create_group($secondinstance, $member, [$owner, $kept]);
        $othergroupid = $this->create_group($otherinstance, $owner, [$member]);

        $this->delete_data($method, [$instance, $secondinstance], [$owner, $member]);

        $this->assert_group_deleted($instance, $deletedgroupid);
        $this->assert_group($instance, $withoutownerid, 0, [$kept]);
        $this->assert_group($secondinstance, $secondgroupid, 0, [$kept], false);
        $this->assert_group($otherinstance, $othergroupid, $owner, [$owner, $member]);
    }

    /**
     * Deleting data does not write the deleted user to the logs again
     *
     * @param string $method
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USER])]
    #[\PHPUnit\Framework\Attributes\TestWith([self::FOR_USERS])]
    public function test_delete_without_logging_user(string $method): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        [$owner, $member] = $this->create_students($instance, 2);
        $this->create_group($instance, $owner);
        $this->create_group($instance, 0, [$member]);
        $this->setAdminUser();
        $sink = $this->redirectEvents();

        $this->delete_data($method, [$instance], [$owner, $member]);

        $events = $sink->get_events();
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertInstanceOf(event\group_deleted::class, $event);
            $this->assertEquals(get_admin()->id, $event->userid);
            $this->assertNull($event->relateduserid);
        }
    }

    /**
     * Deleting an account clears groups of the owner, except in applied module instances, where deleting the data still can
     *
     * @param string $enrolplugins Enabled enrolment methods
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['manual'])]
    #[\PHPUnit\Framework\Attributes\TestWith([''])]
    public function test_delete_account(string $enrolplugins): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $closedinstance = $this->create_instance($instance->course);
        $appliedinstance = $this->create_instance($instance->course);
        $otherinstance = $this->create_instance();
        $DB->set_field('customgroups', 'active', 0, ['id' => $closedinstance->id]);
        $DB->set_field('customgroups', 'applied', 1, ['id' => $appliedinstance->id]);
        [$user, $member, $otherowner] = $this->create_students($instance, 3);
        $this->getDataGenerator()->enrol_user($user, $otherinstance->course);
        $groupid = $this->create_group($instance, $user, [$member]);
        $othergroupid = $this->create_group($instance, $otherowner);
        $closedgroupid = $this->create_group($closedinstance, $user, [$member]);
        $appliedgroupid = $this->create_group($appliedinstance, $user, [$member]);
        $joinedgroupid = $this->create_group($otherinstance, $otherowner, [$user]);
        $lonelygroupid = $this->create_group($this->create_instance($instance->course), $user);
        set_config('enrol_plugins_enabled', $enrolplugins);

        delete_user(\core_user::get_user($user));

        $this->assert_group($instance, $groupid, 0, [$member], false);
        $this->assert_group($instance, $othergroupid, $otherowner, [$otherowner]);
        $this->assert_group($closedinstance, $closedgroupid, 0, [$member], false);
        $this->assert_group($appliedinstance, $appliedgroupid, $user, [$user, $member]);
        $this->assert_group($otherinstance, $joinedgroupid, $otherowner, [$otherowner]);
        $this->assertFalse($DB->record_exists('customgroups_groups', ['id' => $lonelygroupid]));

        $this->delete_data(self::FOR_USER, [$appliedinstance], [$user]);
        $this->assert_group($appliedinstance, $appliedgroupid, 0, [$member], false);
    }

    /**
     * Unenrolling an owner keeps the description and the image for the other members
     *
     * @return void
     */
    public function test_unenrolling_keeps_content(): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        [$owner, $member] = $this->create_students($instance, 2);
        $groupid = $this->create_group($instance, $owner, [$member]);

        $enrolinstance = $DB->get_record('enrol', ['courseid' => $instance->course, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($enrolinstance, $owner);

        $this->assert_group($instance, $groupid, 0, [$member]);
    }

    /**
     * An account can still be deleted when the course module of an owned group is missing
     *
     * @return void
     */
    public function test_delete_account_without_course_module(): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        [$owner] = $this->create_students($instance, 1);
        $this->create_group($instance, $owner);
        $DB->delete_records('course_modules', ['id' => $instance->cmid]);

        $this->assertTrue(delete_user(\core_user::get_user($owner)));
        $this->assertDebuggingCalledCount(2);
    }

    /**
     * Deleting data of everyone in a module instance deletes all of its groups, including those without an owner
     *
     * @return void
     */
    public function test_delete_all_users(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $otherinstance = $this->create_instance($instance->course);
        [$owner, $member] = $this->create_students($instance, 2);
        $groupid = $this->create_group($instance, $owner);
        $withoutownerid = $this->create_group($instance, 0, [$member]);
        $othergroupid = $this->create_group($otherinstance, $owner, [$member]);

        provider::delete_data_for_all_users_in_context(\core\context\module::instance($instance->cmid));

        $this->assert_group_deleted($instance, $groupid);
        $this->assert_group_deleted($instance, $withoutownerid);
        $this->assert_group($otherinstance, $othergroupid, $owner, [$owner, $member]);
    }

    /**
     * Owners get their groups and everyone gets the groups they are in
     *
     * @return void
     */
    public function test_export(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        [$owner, $member] = $this->create_students($instance, 2);
        $groupid = $this->create_group($instance, $owner, [$member]);
        $context = \core\context\module::instance($instance->cmid);
        $created = get_string('createdgroup', 'mod_customgroups');
        $joined = get_string('joinedgroup', 'mod_customgroups');
        $image = get_string('groupimage', 'mod_customgroups');

        $this->export_context_data_for_user($owner, $context, 'mod_customgroups');
        $writer = writer::with_context($context);
        $this->assertSame(self::DESCRIPTION, $writer->get_data([$created])->description);
        $this->assertCount(1, $writer->get_files([$created, $image]));
        $this->assertEquals($groupid, $writer->get_data([$joined])->groupid);

        writer::reset();
        $this->export_context_data_for_user($member, $context, 'mod_customgroups');
        $writer = writer::with_context($context);
        $this->assertEmpty($writer->get_data([$created]));
        $this->assertEquals($groupid, $writer->get_data([$joined])->groupid);
    }
}
