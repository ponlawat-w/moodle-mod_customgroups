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

/**
 * Unit tests for joining groups under limits, leaving groups and getting members of groups
 *
 * @package     mod_customgroups
 * @category    test
 * @copyright   2026 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_joingroupifallowed')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_leavegroupifjoined')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_canjoingroup')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_cancreategroup')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_getmembers')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_getmemberscountbycountry')]
final class join_test extends \advanced_testcase {
    /**
     * Create a module instance in a new course
     *
     * @param array $settings Module instance settings
     * @return \stdClass
     */
    private function create_instance(array $settings = []): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        return $this->get_generator()->create_instance($settings + ['course' => $course->id]);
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
     * Create a student in the course of a module instance
     *
     * @param \stdClass $instance
     * @param string $country
     * @param array $record Other user fields
     * @return \stdClass
     */
    private function create_student(\stdClass $instance, string $country = 'JP', array $record = []): \stdClass {
        return $this->getDataGenerator()->create_and_enrol(
            (object)['id' => $instance->course],
            'student',
            $record + ['country' => $country]
        );
    }

    /**
     * Create a group with one member from each of the given countries
     *
     * @param \stdClass $instance
     * @param string[] $countries The first one is of the owner
     * @return int Group ID
     */
    private function create_group(\stdClass $instance, array $countries = ['JP']): int {
        $userids = array_map(fn($country) => $this->create_student($instance, $country)->id, $countries);
        return $this->get_generator()->create_group($instance, $userids[0], array_slice($userids, 1));
    }

    /**
     * Join a user to a group in the same way as clicking the join button
     *
     * @param \stdClass $instance
     * @param int $groupid
     * @param \stdClass $user
     * @return string|null Error code, or null if there is no error
     */
    private function join(\stdClass $instance, int $groupid, \stdClass $user): ?string {
        $this->setUser($user);
        try {
            customgroups_joingroupifallowed($groupid, $instance->id, \core\context\module::instance($instance->cmid));
        } catch (\core\exception\moodle_exception $exception) {
            return $exception->errorcode;
        }
        return null;
    }

    /**
     * Assert IDs of the groups a user is in, with one ID for each join record
     *
     * @param int[] $expected
     * @param \stdClass $user
     * @return void
     */
    private function assert_joined(array $expected, \stdClass $user): void {
        global $DB;
        $groupids = $DB->get_fieldset_select('customgroups_joins', 'groupid', 'userid = ?', [$user->id]);
        $this->assertEqualsCanonicalizing($expected, array_map('intval', $groupids));
    }

    /**
     * Joining is allowed until the group reaches either limit
     *
     * @param array $settings
     * @param string[] $countries Countries of existing members
     * @param string $country Country of the joining user
     * @param string|null $expected Error code
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('limits_provider')]
    public function test_limits(array $settings, array $countries, string $country, ?string $expected): void {
        $this->resetAfterTest();
        $instance = $this->create_instance($settings);
        $groupid = $this->create_group($instance, $countries);
        $student = $this->create_student($instance, $country);

        $this->assertSame($expected, $this->join($instance, $groupid, $student));
        $this->assert_joined($expected ? [] : [$groupid], $student);
    }

    /**
     * Data provider for test_limits
     *
     * @return array[]
     */
    public static function limits_provider(): array {
        $both = ['maxmembers' => 3, 'maxmemberspercountry' => 2];
        return [
            'No limits' => [[], ['JP', 'JP', 'JP'], 'JP', null],
            'Last place' => [['maxmembers' => 3], ['JP', 'JP'], 'JP', null],
            'Full' => [['maxmembers' => 3], ['JP', 'JP', 'JP'], 'TH', 'cannotjoingroup'],
            'Last place of the country' => [['maxmemberspercountry' => 2], ['JP', 'TH', 'TH'], 'JP', null],
            'Country full' => [['maxmemberspercountry' => 2], ['JP', 'JP'], 'JP', 'cannotjoingroup'],
            'Another country full' => [['maxmemberspercountry' => 2], ['JP', 'JP'], 'TH', null],
            'No country full' => [['maxmemberspercountry' => 1], ['JP', ''], '', 'cannotjoingroup'],
            'Both limits, place left' => [$both, ['JP', 'TH'], 'JP', null],
            'Both limits, only country full' => [$both, ['JP', 'JP'], 'JP', 'cannotjoingroup'],
            'Both limits, only group full' => [$both, ['JP', 'JP', 'TH'], 'TH', 'cannotjoingroup'],
        ];
    }

    /**
     * The last place goes to the first student only, and is available again once that student leaves
     *
     * @param array $settings
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\TestWith([['maxmembers' => 2]])]
    #[\PHPUnit\Framework\Attributes\TestWith([['maxmemberspercountry' => 2]])]
    public function test_last_place(array $settings): void {
        $this->resetAfterTest();
        $instance = $this->create_instance($settings);
        $groupid = $this->create_group($instance);
        $first = $this->create_student($instance);
        $second = $this->create_student($instance);

        $this->assertNull($this->join($instance, $groupid, $first));
        $this->assertSame('cannotjoingroup', $this->join($instance, $groupid, $second));
        $this->assert_joined([], $second);

        customgroups_leavegroup($groupid, \core\context\module::instance($instance->cmid), $first->id);
        $this->assertNull($this->join($instance, $groupid, $second));
        $this->assert_joined([$groupid], $second);
    }

    /**
     * A student can be in one group per module instance, either by joining or creating it
     *
     * @return void
     */
    public function test_one_group_per_student(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $context = \core\context\module::instance($instance->cmid);
        $groupid = $this->create_group($instance);
        $othergroupid = $this->create_group($instance);
        $student = $this->create_student($instance);

        $this->setUser($student);
        $this->assertTrue(customgroups_cancreategroup($context, $instance->id));
        $this->assertNull($this->join($instance, $groupid, $student));
        $this->assertSame('cannotjoingroup', $this->join($instance, $othergroupid, $student));
        $this->assertFalse(customgroups_cancreategroup($context, $instance->id));
        $this->assert_joined([$groupid], $student);

        $creator = $this->create_student($instance);
        $this->setUser($creator);
        $data = (object)['name' => 'Created', 'description' => ['text' => '', 'format' => FORMAT_HTML]];
        $createdgroupid = customgroups_creategroupfromform($instance->id, $instance->course, $data, $context);
        $this->assertFalse(customgroups_cancreategroup($context, $instance->id));
        $this->assertSame('cannotjoingroup', $this->join($instance, $groupid, $creator));
        $this->assert_joined([$createdgroupid], $creator);
    }

    /**
     * Being in a group does not prevent joining a group of another module instance in the same course
     *
     * @return void
     */
    public function test_one_group_in_each_instance(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $otherinstance = $this->get_generator()->create_instance(['course' => $instance->course]);
        $groupid = $this->create_group($instance);
        $othergroupid = $this->create_group($otherinstance);
        $student = $this->create_student($instance);

        $this->assertNull($this->join($instance, $groupid, $student));
        $this->assertNull($this->join($otherinstance, $othergroupid, $student));
        $this->assert_joined([$groupid, $othergroupid], $student);
    }

    /**
     * Joining the same group again changes nothing and is not an error, even if the group has become full
     *
     * @return void
     */
    public function test_join_twice(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance(['maxmembers' => 2, 'maxmemberspercountry' => 2]);
        $groupid = $this->create_group($instance);
        $student = $this->create_student($instance);
        $sink = $this->redirectEvents();

        $this->assertNull($this->join($instance, $groupid, $student));
        $this->assertNull($this->join($instance, $groupid, $student));

        $events = array_filter($sink->get_events(), fn($event) => $event instanceof event\group_joined);
        $this->assertCount(1, $events);
        $this->assert_joined([$groupid], $student);
    }

    /**
     * Leaving again changes nothing and is not an error, even if the student has joined another group since
     *
     * @return void
     */
    public function test_leave_twice(): void {
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $context = \core\context\module::instance($instance->cmid);
        $groupid = $this->create_group($instance);
        $othergroupid = $this->create_group($instance);
        $student = $this->create_student($instance);
        $this->assertNull($this->join($instance, $groupid, $student));
        $sink = $this->redirectEvents();

        customgroups_leavegroupifjoined($groupid, $instance->id, $context);
        $this->assert_joined([], $student);
        customgroups_leavegroupifjoined($groupid, $instance->id, $context);
        $this->assertNull($this->join($instance, $othergroupid, $student));
        customgroups_leavegroupifjoined($groupid, $instance->id, $context);

        $events = array_filter($sink->get_events(), fn($event) => $event instanceof event\group_left);
        $this->assertCount(1, $events);
        $this->assert_joined([$othergroupid], $student);
        $this->assertCount(1, customgroups_getmembers($groupid));
    }

    /**
     * Leaving is refused when the module instance is not active
     *
     * @return void
     */
    public function test_leave_when_not_active(): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $groupid = $this->create_group($instance);
        $student = $this->create_student($instance);
        $this->assertNull($this->join($instance, $groupid, $student));
        $DB->set_field('customgroups', 'active', 0, ['id' => $instance->id]);

        try {
            customgroups_leavegroupifjoined($groupid, $instance->id, \core\context\module::instance($instance->cmid));
            $this->fail('Leaving should have been refused.');
        } catch (\core\exception\moodle_exception $exception) {
            $this->assertSame('modulenotactive', $exception->errorcode);
        }
        $this->assert_joined([$groupid], $student);
    }

    /**
     * Joining is refused when the group or the module instance is not available, or without capability
     *
     * @return void
     */
    public function test_refused(): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $otherinstance = $this->get_generator()->create_instance(['course' => $instance->course]);
        $groupid = $this->create_group($instance);
        $othergroupid = $this->create_group($otherinstance);
        $student = $this->create_student($instance);
        $teacher = $this->getDataGenerator()->create_and_enrol((object)['id' => $instance->course], 'editingteacher');

        $this->assertSame('groupnotfound', $this->join($instance, $othergroupid, $student));
        $this->assertSame('cannotjoingroup', $this->join($instance, $groupid, $teacher));

        $DB->set_field('customgroups', 'active', 0, ['id' => $instance->id]);
        $this->assertSame('modulenotactive', $this->join($instance, $groupid, $student));

        $DB->set_field('customgroups', 'active', 1, ['id' => $instance->id]);
        customgroups_deletegroup(\core\context\module::instance($instance->cmid), $groupid);
        $this->assertSame('groupnotfound', $this->join($instance, $groupid, $student));

        $this->assert_joined([], $student);
        $this->assert_joined([], $teacher);
    }

    /**
     * Members are in the order they joined, with names and countries, from one query for any group size
     *
     * @return void
     */
    public function test_members(): void {
        global $DB;
        $this->resetAfterTest();
        $instance = $this->create_instance();
        $owner = $this->create_student($instance, 'TH', ['firstname' => 'Zoe', 'lastname' => 'Owner']);
        $others = [
            $this->create_student($instance, 'JP', ['firstname' => 'Beth', 'lastname' => 'Second']),
            $this->create_student($instance, '', ['firstname' => 'Adam', 'lastname' => 'Third']),
            $this->create_student($instance, 'JP', ['firstname' => 'Carl', 'lastname' => 'Fourth']),
        ];
        $groupid = $this->get_generator()->create_group($instance, $owner->id, array_column($others, 'id'));
        $this->create_group($instance, ['FR']);

        $readscount = $DB->perf_get_reads();
        $members = customgroups_getmembers($groupid);
        $countries = customgroups_getmemberscountbycountry($members);
        $this->assertSame(1, $DB->perf_get_reads() - $readscount);

        $this->assertEquals([$owner->id, ...array_column($others, 'id')], array_column($members, 'userid'));
        $this->assertSame(
            ['Zoe Owner', 'Beth Second', 'Adam Third', 'Carl Fourth'],
            array_values(array_map(fn($member) => fullname($member), $members))
        );
        $this->assertDebuggingNotCalled();
        $this->assertSame(['' => 1, 'JP' => 2, 'TH' => 1], $countries);
    }

    /**
     * Group without members has no members and no countries
     *
     * @return void
     */
    public function test_members_empty(): void {
        global $DB;
        $this->resetAfterTest();
        $groupid = $this->create_group($this->create_instance());
        $DB->delete_records('customgroups_joins', ['groupid' => $groupid]);

        $members = customgroups_getmembers($groupid);
        $this->assertSame([], $members);
        $this->assertSame([], customgroups_getmemberscountbycountry($members));
    }
}
