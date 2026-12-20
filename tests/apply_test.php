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
require_once($CFG->libdir . '/formslib.php');

/**
 * Unit tests for applying groups to course and for the lock of module instances
 *
 * @package     mod_customgroups
 * @category    test
 * @copyright   2026 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_applymodule')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_applygroups')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_applygroup')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_canapply')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_isgroupingvalid')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_resetgroupcaches')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_runlocked')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_runwhileactive')]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_customgroups\form\editgroup_form::class)]
final class apply_test extends \advanced_testcase {
    /**
     * Create a course with a module instance containing groups of the given sizes
     *
     * @param int[] $groupsizes Number of members by group name
     * @param array $settings Module instance settings
     * @return array [$instance, $memberids] Module instance record and sorted user IDs by group name
     */
    private function create_instance_with_groups(array $groupsizes, array $settings = []): array {
        global $DB;
        $generator = $this->getDataGenerator();
        /** @var \mod_customgroups_generator $modgenerator */
        $modgenerator = $generator->get_plugin_generator('mod_customgroups');
        $courseid = $settings['course'] ?? $generator->create_course()->id;
        $instance = $modgenerator->create_instance($settings + ['course' => $courseid]);

        $memberids = [];
        foreach ($groupsizes as $name => $size) {
            $userids = [];
            for ($i = 0; $i < max($size, 1); $i++) {
                $userids[] = (int)$generator->create_and_enrol((object)['id' => $courseid])->id;
            }
            $groupid = $modgenerator->create_group($instance, $userids[0], array_slice($userids, 1));
            $DB->set_field('customgroups_groups', 'name', $name, ['id' => $groupid]);
            if (!$size) {
                $DB->delete_records('customgroups_joins', ['groupid' => $groupid]);
                $userids = [];
            }
            $memberids[$name] = $userids;
        }

        return [$DB->get_record('customgroups', ['id' => $instance->id], '*', MUST_EXIST), $memberids];
    }

    /**
     * Get sorted user IDs by name of all groups in a course
     *
     * @param int $courseid
     * @return array
     */
    private function get_course_groups(int $courseid): array {
        $memberids = [];
        foreach (groups_get_all_groups($courseid) as $group) {
            $this->assertArrayNotHasKey($group->name, $memberids);
            $userids = array_map('intval', array_keys(groups_get_members($group->id, 'u.id')));
            sort($userids);
            $memberids[$group->name] = $userids;
        }
        ksort($memberids);
        return $memberids;
    }

    /**
     * Assert that applying a module instance is refused with an error code
     *
     * @param \stdClass $instance
     * @param string $errorcode
     * @return void
     */
    private function assert_apply_refused(\stdClass $instance, string $errorcode): void {
        try {
            customgroups_applymodule($instance);
            $this->fail('Applying should have been refused.');
        } catch (\core\exception\moodle_exception $exception) {
            $this->assertSame($errorcode, $exception->errorcode);
        }
    }

    /**
     * Groups that reach the minimum are created in the grouping with their members, then the instance is closed
     *
     * @param int $minmembers
     * @param string[] $expectednames
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('apply_provider')]
    public function test_apply(int $minmembers, array $expectednames): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $grouping = $this->getDataGenerator()->create_grouping(['courseid' => $course->id]);
        [$instance, $memberids] = $this->create_instance_with_groups(
            ['Alpha' => 3, 'Beta' => 1, 'Empty' => 0, 'Gamma' => 2],
            ['course' => $course->id, 'defaultgrouping' => $grouping->id, 'minmembers' => $minmembers]
        );
        $sink = $this->redirectEvents();

        customgroups_applymodule($instance);

        $expected = array_intersect_key($memberids, array_flip($expectednames));
        $this->assertSame($expected, $this->get_course_groups($course->id));
        $this->assertCount(count($expectednames), groups_get_all_groups($course->id, 0, $grouping->id));
        $applied = $DB->get_record('customgroups', ['id' => $instance->id]);
        $this->assertEquals(1, $applied->applied);
        $this->assertEquals(0, $applied->active);
        $events = array_filter($sink->get_events(), fn($event) => $event instanceof \mod_customgroups\event\group_applied);
        $this->assertCount(1, $events);
    }

    /**
     * Data provider for test_apply
     *
     * @return array
     */
    public static function apply_provider(): array {
        return [
            'no minimum skips empty groups only' => [0, ['Alpha', 'Beta', 'Gamma']],
            'minimum skips smaller groups' => [2, ['Alpha', 'Gamma']],
            'minimum not reached by any group' => [4, []],
        ];
    }

    /**
     * An error halfway leaves nothing behind, and applying again creates each group once
     *
     * @return void
     */
    public function test_apply_again_after_failure(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $course = $this->getDataGenerator()->create_course();
        $grouping = $this->getDataGenerator()->create_grouping(['courseid' => $course->id]);
        [$instance, $memberids] = $this->create_instance_with_groups(
            ['Alpha' => 2, 'Beta' => 1, 'Gamma' => 2],
            ['course' => $course->id, 'defaultgrouping' => $grouping->id]
        );
        $failing = true;
        $createdcount = 0;
        $this->redirectHook(
            \core_group\hook\after_group_created::class,
            function () use (&$failing, &$createdcount): void {
                $createdcount++;
                if ($failing && $createdcount == 2) {
                    throw new \RuntimeException('Failed halfway');
                }
            }
        );

        try {
            customgroups_applymodule($instance);
            $this->fail('Applying should have failed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Failed halfway', $exception->getMessage());
        }

        $this->assertSame(2, $createdcount);
        $this->assertFalse($DB->is_transaction_started());
        $this->assertSame([], $this->get_course_groups($course->id));
        $this->assertSame(0, $DB->count_records('groups', ['courseid' => $course->id]));
        $this->assertSame(0, $DB->count_records('groups_members'));
        $this->assertSame(0, $DB->count_records('groupings_groups', ['groupingid' => $grouping->id]));
        $this->assertEquals($instance, $DB->get_record('customgroups', ['id' => $instance->id]));

        $failing = false;
        customgroups_applymodule($instance);

        $this->assertSame($memberids, $this->get_course_groups($course->id));
        $this->assertEquals(1, $DB->get_field('customgroups', 'applied', ['id' => $instance->id]));
    }

    /**
     * While groups are being applied, changes by students and applying again are refused without waiting
     *
     * @return void
     */
    public function test_refused_while_applying(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        [$instance, $memberids] = $this->create_instance_with_groups(['Alpha' => 2]);
        $errorcodes = [];
        $this->redirectHook(
            \core_group\hook\after_group_created::class,
            function () use ($instance, &$errorcodes): void {
                $attempts = [
                    fn() => customgroups_runwhileactive($instance->id, fn() => $this->fail('The change should have been refused.')),
                    fn() => customgroups_applymodule($instance),
                ];
                foreach ($attempts as $attempt) {
                    try {
                        $attempt();
                    } catch (\core\exception\moodle_exception $exception) {
                        $errorcodes[] = $exception->errorcode;
                    }
                }
            }
        );

        customgroups_applymodule($instance);

        $this->assertSame(['modulenotactive', 'instancebusy'], $errorcodes);
        $this->assertSame($memberids, $this->get_course_groups($instance->course));
    }

    /**
     * Applying twice creates nothing the second time, even with a record read before the first time
     *
     * @return void
     */
    public function test_apply_already_applied(): void {
        $this->resetAfterTest();
        [$instance, $memberids] = $this->create_instance_with_groups(['Alpha' => 2]);
        $this->assertEquals(0, $instance->applied);

        customgroups_applymodule(clone $instance);
        $this->assert_apply_refused($instance, 'modulealreadyapplied');

        $this->assertSame($memberids, $this->get_course_groups($instance->course));
    }

    /**
     * A default grouping that is deleted or belongs to another course is refused before creating any groups
     *
     * @param bool $isothercourse
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('apply_grouping_not_found_provider')]
    public function test_apply_grouping_not_found(bool $isothercourse): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $groupingcourse = $isothercourse ? $generator->create_course() : $course;
        $grouping = $generator->create_grouping(['courseid' => $groupingcourse->id]);
        [$instance, $memberids] = $this->create_instance_with_groups(
            ['Alpha' => 2],
            ['course' => $course->id, 'defaultgrouping' => $grouping->id]
        );
        if (!$isothercourse) {
            $this->assertTrue(customgroups_isgroupingvalid($instance));
            groups_delete_grouping($grouping->id);
        }

        $this->assertFalse(customgroups_isgroupingvalid($instance));
        $this->assert_apply_refused($instance, 'defaultgroupingnotfound');
        $this->assertSame([], $this->get_course_groups($course->id));
        $this->assertSame(0, $DB->count_records('groupings_groups'));
        $this->assertEquals($instance, $DB->get_record('customgroups', ['id' => $instance->id]));

        $DB->set_field('customgroups', 'defaultgrouping', 0, ['id' => $instance->id]);
        customgroups_applymodule($instance);
        $this->assertSame($memberids, $this->get_course_groups($course->id));
    }

    /**
     * Data provider for test_apply_grouping_not_found
     *
     * @return array
     */
    public static function apply_grouping_not_found_provider(): array {
        return [
            'deleted' => [false],
            'in another course' => [true],
        ];
    }

    /**
     * A name longer than the limit of course groups is shortened by characters, not bytes
     *
     * @return void
     */
    public function test_apply_long_name(): void {
        $this->resetAfterTest();
        $longname = str_repeat('é', CUSTOMGROUPS_GROUPNAME_MAXLENGTH + 1);
        [$instance, $memberids] = $this->create_instance_with_groups([$longname => 1, 'Short' => 1]);

        customgroups_applymodule($instance);

        $this->assertSame([
            'Short' => $memberids['Short'],
            str_repeat('é', CUSTOMGROUPS_GROUPNAME_MAXLENGTH) => $memberids[$longname],
        ], $this->get_course_groups($instance->course));
    }

    /**
     * The form accepts names up to the limit of course groups
     *
     * @param int $length
     * @param bool $expected
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('group_name_length_provider')]
    public function test_group_name_length(int $length, bool $expected): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        form\editgroup_form::mock_submit([
            'instance' => 1,
            'name' => str_repeat('é', $length),
            'description' => ['text' => 'Description', 'format' => FORMAT_HTML],
        ]);
        $this->assertSame($expected, (new form\editgroup_form(null, ['instance' => 1]))->is_validated());
    }

    /**
     * Data provider for test_group_name_length
     *
     * @return array
     */
    public static function group_name_length_provider(): array {
        return [
            'at the limit' => [254, true],
            'over the limit' => [255, false],
        ];
    }

    /**
     * Only one change at a time can run in an instance, without blocking other instances
     *
     * @return void
     */
    public function test_lock(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        [$instance] = $this->create_instance_with_groups(['Alpha' => 1]);
        [$otherinstance] = $this->create_instance_with_groups(['Beta' => 1]);
        $getid = fn($lockedinstance) => $lockedinstance->id;

        customgroups_runlocked($instance->id, function () use ($instance, $otherinstance, $getid): void {
            $this->assertSame($otherinstance->id, customgroups_runlocked($otherinstance->id, $getid, 0));
            try {
                customgroups_runlocked($instance->id, $getid, 0);
                $this->fail('The instance should have been locked.');
            } catch (\core\exception\moodle_exception $exception) {
                $this->assertSame('instancebusy', $exception->errorcode);
            }
        });
        $this->assertSame($instance->id, customgroups_runlocked($instance->id, $getid, 0));

        try {
            customgroups_runlocked($instance->id, fn() => throw new \RuntimeException('Failed inside the lock'));
            $this->fail('The exception should have been thrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Failed inside the lock', $exception->getMessage());
        }
        $this->assertSame($instance->id, customgroups_runlocked($instance->id, $getid, 0));
    }

    /**
     * Changes by students are refused once the groups are applied
     *
     * @return void
     */
    public function test_run_while_active(): void {
        $this->resetAfterTest();
        [$instance] = $this->create_instance_with_groups(['Alpha' => 1]);
        $runscount = 0;
        $callback = function ($activeinstance) use (&$runscount) {
            $runscount++;
            return $activeinstance->id;
        };

        $this->assertSame($instance->id, customgroups_runwhileactive($instance->id, $callback));
        customgroups_applymodule($instance);
        try {
            customgroups_runwhileactive($instance->id, $callback);
            $this->fail('The change should have been refused.');
        } catch (\core\exception\moodle_exception $exception) {
            $this->assertSame('modulenotactive', $exception->errorcode);
        }
        $this->assertSame(1, $runscount);
    }
}
