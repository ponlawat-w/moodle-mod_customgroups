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

/**
 * Unit tests for mod_customgroups lib
 *
 * @package     mod_customgroups
 * @category    test
 * @copyright   2023 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_delete_instance')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_deleteallgroups')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_getlistparams')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_getfilters')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_getsearchedgroupids')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_tosearchabletext')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_getgroupslist')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_getgroupstatus')]
#[\PHPUnit\Framework\Attributes\CoversFunction('customgroups_getgroupdetails')]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_customgroups\privacy\provider::class)]
final class lib_test extends \advanced_testcase {
    /**
     * Create a course with a module instance containing two groups
     *
     * @return array [$course, $instance, $otherinstance]
     */
    private function create_instance_with_groups(): array {
        $generator = $this->getDataGenerator();
        /** @var \mod_customgroups_generator $modgenerator */
        $modgenerator = $generator->get_plugin_generator('mod_customgroups');

        $course = $generator->create_course();
        $user1 = $generator->create_and_enrol($course);
        $user2 = $generator->create_and_enrol($course);
        $user3 = $generator->create_and_enrol($course);

        $instance = $modgenerator->create_instance(['course' => $course->id]);
        $modgenerator->create_group($instance, $user1->id, [$user2->id]);
        $modgenerator->create_group($instance, $user3->id);

        $otherinstance = $modgenerator->create_instance(['course' => $course->id]);
        $modgenerator->create_group($otherinstance, $user1->id);

        return [$course, $instance, $otherinstance];
    }

    /**
     * Assert whether a module instance still has any groups, joins or group images
     *
     * @param \stdClass $instance
     * @param bool $expected
     * @return void
     */
    private function assert_has_groups(\stdClass $instance, bool $expected): void {
        global $DB;
        $contextid = \core\context\module::instance($instance->cmid)->id;
        $joins = $DB->count_records_sql(
            'SELECT COUNT(*) FROM {customgroups_joins} j JOIN {customgroups_groups} g ON g.id = j.groupid WHERE g.module = ?',
            [$instance->id]
        );
        $images = get_file_storage()->get_area_files($contextid, 'mod_customgroups', 'groupimages', false, 'itemid', false);
        $this->assertSame($expected, $DB->record_exists('customgroups_groups', ['module' => $instance->id]));
        $this->assertSame($expected, $joins > 0);
        $this->assertSame($expected, count($images) > 0);
    }

    /**
     * Deleting an instance with groups succeeds and removes its groups only
     *
     * @return void
     */
    public function test_delete_instance_with_groups(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $otherinstance] = $this->create_instance_with_groups();

        $this->assertTrue(customgroups_delete_instance($instance->id));

        $this->assertFalse($DB->record_exists('customgroups', ['id' => $instance->id]));
        $this->assert_has_groups($instance, false);
        $this->assertTrue($DB->record_exists('customgroups', ['id' => $otherinstance->id]));
        $this->assert_has_groups($otherinstance, true);
    }

    /**
     * Deleting an instance that no longer exists succeeds so that retried deletions can complete
     *
     * @return void
     */
    public function test_delete_instance_already_deleted(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance] = $this->create_instance_with_groups();

        $this->assertTrue(customgroups_delete_instance($instance->id));
        $this->assertTrue(customgroups_delete_instance($instance->id));
        $this->assertFalse($DB->record_exists('customgroups', ['id' => $instance->id]));
    }

    /**
     * Deleting the course module with groups through course_delete_module() does not throw
     *
     * @return void
     */
    public function test_course_delete_module_with_groups(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance] = $this->create_instance_with_groups();

        course_delete_module($instance->cmid);

        $this->assertFalse($DB->record_exists('course_modules', ['id' => $instance->cmid]));
        $this->assertFalse($DB->record_exists('customgroups', ['id' => $instance->id]));
        $this->assertFalse($DB->record_exists('customgroups_groups', ['module' => $instance->id]));
    }

    /**
     * Deleting all user data in a module context keeps the module instance
     *
     * @return void
     */
    public function test_privacy_delete_data_in_module_context(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $otherinstance] = $this->create_instance_with_groups();

        privacy\provider::delete_data_for_all_users_in_context(\core\context\module::instance($instance->cmid));

        $this->assertTrue($DB->record_exists('customgroups', ['id' => $instance->id]));
        $this->assert_has_groups($instance, false);
        $this->assert_has_groups($otherinstance, true);

        // The activity can still be deleted afterwards.
        course_delete_module($instance->cmid);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $instance->cmid]));
    }

    /**
     * Deleting all user data in a course context keeps the module instances
     *
     * @return void
     */
    public function test_privacy_delete_data_in_course_context(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $otherinstance] = $this->create_instance_with_groups();

        privacy\provider::delete_data_for_all_users_in_context(\core\context\course::instance($course->id));

        foreach ([$instance, $otherinstance] as $moduleinstance) {
            $this->assertTrue($DB->record_exists('customgroups', ['id' => $moduleinstance->id]));
            $this->assert_has_groups($moduleinstance, false);
        }
    }

    /**
     * Create an instance with groups in different states, and log in as a user from Thailand who has not joined any group
     *
     * @param array $settings Module instance settings
     * @return array [$instance, group IDs indexed by almostempty, countryfull, half and full]
     */
    private function create_filterable_groups(array $settings = []): array {
        $generator = $this->getDataGenerator();
        /** @var \mod_customgroups_generator $modgenerator */
        $modgenerator = $generator->get_plugin_generator('mod_customgroups');
        $course = $generator->create_course();
        $instance = $modgenerator->create_instance($settings + [
            'course' => $course->id,
            'minmembers' => 3,
            'maxmembers' => 4,
            'maxmemberspercountry' => 2,
        ]);
        $groupcountries = [
            'almostempty' => ['JP'],
            'countryfull' => ['TH', 'TH'],
            'half' => ['JP', 'JP', 'TH'],
            'full' => ['JP', 'JP', 'FR', 'FR'],
        ];
        $groupids = [];
        foreach ($groupcountries as $name => $countries) {
            $userids = array_map(
                fn($country) => $generator->create_and_enrol($course, 'student', ['country' => $country])->id,
                $countries
            );
            $groupids[$name] = $modgenerator->create_group($instance, array_shift($userids), $userids);
        }
        $this->setUser($generator->create_and_enrol($course, 'student', ['country' => 'TH']));
        return [$instance, $groupids];
    }

    /**
     * Get names of listed groups in order, and the total count
     *
     * @param \stdClass $instance
     * @param int[] $groupids Group IDs indexed by name
     * @param array $listparams
     * @param bool $canjoin
     * @param int $page
     * @param int $perpage
     * @return array [$names, $totalcount]
     */
    private function get_listed_names(
        \stdClass $instance,
        array $groupids,
        array $listparams = [],
        bool $canjoin = true,
        int $page = 0,
        int $perpage = 20
    ): array {
        $joinedgroupid = customgroups_getjoinedgroupid($instance->id);
        $filters = customgroups_getfilters($instance, $canjoin, $joinedgroupid, $listparams);
        [$groups, $totalcount] = customgroups_getgroupslist(
            $instance,
            $canjoin,
            $joinedgroupid,
            $filters,
            $listparams['search'] ?? '',
            $page,
            $perpage
        );
        $names = array_flip($groupids);
        return [array_map(fn($id) => $names[$id], array_keys($groups)), $totalcount];
    }

    /**
     * Groups list is filtered by each filter and by their combination
     *
     * @param array $listparams
     * @param string[] $expected
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('filter_provider')]
    public function test_groups_list_filters(array $listparams, array $expected): void {
        $this->resetAfterTest();
        [$instance, $groupids] = $this->create_filterable_groups();

        $this->assertSame([$expected, count($expected)], $this->get_listed_names($instance, $groupids, $listparams));
    }

    /**
     * Data provider for test_groups_list_filters
     *
     * @return array
     */
    public static function filter_provider(): array {
        return [
            'No filters' => [[], ['almostempty', 'half', 'countryfull', 'full']],
            'Joinable' => [['joinable' => 1], ['almostempty', 'half']],
            'Minimum members not met' => [['minmembersnotmet' => 1], ['almostempty', 'countryfull']],
            'Both' => [['joinable' => 1, 'minmembersnotmet' => 1], ['almostempty']],
        ];
    }

    /**
     * Joinable filter lists exactly the groups that the user can join, including for users without country
     *
     * @param string $country
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['TH'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['JP'])]
    #[\PHPUnit\Framework\Attributes\TestWith([''])]
    public function test_joinable_filter_matches_canjoingroup(string $country): void {
        global $DB, $USER;
        $this->resetAfterTest();
        [$instance, $groupids] = $this->create_filterable_groups();
        $DB->set_field('user', 'country', '', ['country' => 'FR']);
        $USER->country = $country;

        $context = \core\context\module::instance($instance->cmid);
        $expected = array_keys(array_filter(
            $groupids,
            fn($groupid) => customgroups_canjoingroup($groupid, $instance, $context)
        ));
        [$names, $totalcount] = $this->get_listed_names($instance, $groupids, ['joinable' => 1]);

        $this->assertEqualsCanonicalizing($expected, $names);
        $this->assertSame(count($expected), $totalcount);
    }

    /**
     * Total count covers matching groups in all pages
     *
     * @return void
     */
    public function test_groups_list_pagination(): void {
        $this->resetAfterTest();
        [$instance, $groupids] = $this->create_filterable_groups();

        $listparams = ['joinable' => 1];
        $this->assertSame([['almostempty'], 2], $this->get_listed_names($instance, $groupids, $listparams, true, 0, 1));
        $this->assertSame([['half'], 2], $this->get_listed_names($instance, $groupids, $listparams, true, 1, 1));
    }

    /**
     * Joinable filter has no effect when there are no limits
     *
     * @return void
     */
    public function test_joinable_filter_without_limits(): void {
        $this->resetAfterTest();
        [$instance, $groupids] = $this->create_filterable_groups(['maxmembers' => 0, 'maxmemberspercountry' => 0]);

        $filters = customgroups_getfilters($instance, true, null, ['joinable' => 1]);
        $this->assertTrue($filters['joinable']['checked']);
        $this->assertFalse($filters['joinable']['disabled']);
        $this->assertSame(
            $this->get_listed_names($instance, $groupids),
            $this->get_listed_names($instance, $groupids, ['joinable' => 1])
        );
    }

    /**
     * Joinable filter is disabled and ignored when the user has already joined a group
     *
     * @return void
     */
    public function test_joinable_filter_when_joined(): void {
        global $USER;
        $this->resetAfterTest();
        [$instance, $groupids] = $this->create_filterable_groups();
        customgroups_joingroup($groupids['half'], \core\context\module::instance($instance->cmid), $USER->id);

        foreach ([true, false] as $canjoin) {
            $filter = customgroups_getfilters($instance, $canjoin, $groupids['half'], ['joinable' => 1])['joinable'];
            $this->assertFalse($filter['checked']);
            $this->assertTrue($filter['disabled']);
            $this->assertSame(get_string('filter_alreadyjoined', 'mod_customgroups'), $filter['message']);
        }
        $this->assertSame(
            [['half', 'almostempty', 'countryfull', 'full'], 4],
            $this->get_listed_names($instance, $groupids, ['joinable' => 1])
        );
    }

    /**
     * Joinable filter is disabled and ignored when the user cannot join groups
     *
     * @return void
     */
    public function test_joinable_filter_when_joining_disabled(): void {
        $this->resetAfterTest();
        [$instance, $groupids] = $this->create_filterable_groups();

        $filter = customgroups_getfilters($instance, false, null, ['joinable' => 1])['joinable'];
        $this->assertFalse($filter['checked']);
        $this->assertTrue($filter['disabled']);
        $this->assertSame(get_string('filter_joiningdisabled', 'mod_customgroups'), $filter['message']);
        $this->assertSame(
            [['almostempty', 'countryfull', 'half', 'full'], 4],
            $this->get_listed_names($instance, $groupids, ['joinable' => 1], false)
        );
    }

    /**
     * Minimum members filter is disabled and ignored when there is no minimum
     *
     * @return void
     */
    public function test_minmembers_filter_without_minimum(): void {
        $this->resetAfterTest();
        [$instance, $groupids] = $this->create_filterable_groups(['minmembers' => 0]);

        $filter = customgroups_getfilters($instance, true, null, ['minmembersnotmet' => 1])['minmembersnotmet'];
        $this->assertFalse($filter['checked']);
        $this->assertTrue($filter['disabled']);
        $this->assertSame(get_string('filter_nominmembers', 'mod_customgroups'), $filter['message']);
        $this->assertSame(4, $this->get_listed_names($instance, $groupids, ['minmembersnotmet' => 1])[1]);
    }

    /**
     * Set names and descriptions of the groups from create_filterable_groups()
     *
     * @param int[] $groupids Group IDs indexed by name
     * @return void
     */
    private function set_searchable_texts(array $groupids): void {
        global $DB;
        $texts = [
            'almostempty' => ['Bold Ramen', '<p class="lead">Street art &amp; <strong>photo</strong>graphy</p>'],
            'countryfull' => ['Café Łódź', '<p>We like ramen, 100% of us</p>'],
            'half' => ['กลุ่มน้ำ', '<p>東京 <a href="https://example.com/hidden">link</a></p>'],
            'full' => ['Team 0', '<p>snake_case</p>'],
        ];
        foreach ($texts as $key => [$name, $description]) {
            $DB->update_record('customgroups_groups', [
                'id' => $groupids[$key],
                'name' => $name,
                'description' => $description,
                'descriptionformat' => FORMAT_HTML,
            ]);
        }
    }

    /**
     * Groups list is searched by names and plain texts of descriptions
     *
     * @param array $listparams
     * @param string[] $expected
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('search_provider')]
    public function test_groups_list_search(array $listparams, array $expected): void {
        $this->resetAfterTest();
        [$instance, $groupids] = $this->create_filterable_groups();
        $this->set_searchable_texts($groupids);

        $this->assertSame([$expected, count($expected)], $this->get_listed_names($instance, $groupids, $listparams));
    }

    /**
     * Data provider for test_groups_list_search
     *
     * @return array
     */
    public static function search_provider(): array {
        return [
            'No keyword' => [['search' => ''], ['almostempty', 'half', 'countryfull', 'full']],
            'Name or description' => [['search' => 'ramen'], ['almostempty', 'countryfull']],
            'Part of a word in another case' => [['search' => 'RAM'], ['almostempty', 'countryfull']],
            'Keywords in any order' => [['search' => 'ramen bold'], ['almostempty']],
            'Keywords across name and description' => [['search' => 'bold street'], ['almostempty']],
            'One keyword missing' => [['search' => 'bold snake'], []],
            'Word partly formatted' => [['search' => 'photography'], ['almostempty']],
            'HTML entity' => [['search' => '&'], ['almostempty']],
            'HTML entity source' => [['search' => 'amp;'], []],
            'HTML tag' => [['search' => 'strong'], []],
            'HTML attribute' => [['search' => 'lead'], []],
            'Link address' => [['search' => 'hidden'], []],
            'Without accents' => [['search' => 'cafe lodz'], ['countryfull']],
            'With accents' => [['search' => 'CAFÉ'], ['countryfull']],
            'Accents as separate characters' => [['search' => "Cafe\u{301}"], ['countryfull']],
            'Accents on plain text' => [['search' => 'rámen'], ['almostempty', 'countryfull']],
            'Thai' => [['search' => 'น้ำ'], ['half']],
            'Thai without tone mark' => [['search' => 'นำ'], []],
            'Thai is not romanised' => [['search' => 'klum'], []],
            'Japanese' => [['search' => '東京'], ['half']],
            'Percent sign' => [['search' => '%'], ['countryfull']],
            'Underscore' => [['search' => '_'], ['full']],
            'Zero' => [['search' => 'team 0'], ['full']],
            'With joinable' => [['search' => 'ramen', 'joinable' => 1], ['almostempty']],
            'With all filters and no matches' => [
                ['search' => 'team', 'joinable' => 1, 'minmembersnotmet' => 1],
                [],
            ],
        ];
    }

    /**
     * Total count covers groups matching the keyword in all pages, and excludes the joined group if it does not match
     *
     * @return void
     */
    public function test_groups_list_search_pagination_when_joined(): void {
        global $USER;
        $this->resetAfterTest();
        [$instance, $groupids] = $this->create_filterable_groups();
        $this->set_searchable_texts($groupids);
        customgroups_joingroup($groupids['half'], \core\context\module::instance($instance->cmid), $USER->id);

        $listparams = ['search' => 'ramen'];
        $this->assertSame([['almostempty'], 2], $this->get_listed_names($instance, $groupids, $listparams, true, 0, 1));
        $this->assertSame([['countryfull'], 2], $this->get_listed_names($instance, $groupids, $listparams, true, 1, 1));
    }

    /**
     * Search does not include groups from other instances
     *
     * @return void
     */
    public function test_search_within_instance(): void {
        $this->resetAfterTest();
        [$instance, $groupids] = $this->create_filterable_groups();
        [$otherinstance, $othergroupids] = $this->create_filterable_groups();
        $this->set_searchable_texts($groupids);
        $this->set_searchable_texts($othergroupids);

        $this->assertEquals([$groupids['almostempty']], customgroups_getsearchedgroupids($instance, 'bold'));
        $this->assertEquals([$othergroupids['almostempty']], customgroups_getsearchedgroupids($otherinstance, 'bold'));
    }

    /**
     * Keyword is kept in list parameters only when it is not empty
     *
     * @param string $search
     * @param array $expected
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['', []])]
    #[\PHPUnit\Framework\Attributes\TestWith(['   ', []])]
    #[\PHPUnit\Framework\Attributes\TestWith(["\u{3000}", []])]
    #[\PHPUnit\Framework\Attributes\TestWith(['0', ['search' => '0']])]
    #[\PHPUnit\Framework\Attributes\TestWith([" bold \u{3000} ramen ", ['search' => 'bold ramen']])]
    public function test_search_list_param(string $search, array $expected): void {
        $_GET['search'] = $search;
        $params = customgroups_getlistparams();
        unset($_GET['search']);

        $this->assertSame($expected, $params);
    }

    /**
     * Status and details reflect the limit per country for users without country
     *
     * @return void
     */
    public function test_status_and_details_without_country(): void {
        global $USER;
        $this->resetAfterTest();
        [$instance] = $this->create_filterable_groups();
        $USER->country = '';

        $full = customgroups_getgroupstatus(1, $instance, true, null, 2, 2);
        $this->assertSame(get_string('status_full', 'mod_customgroups'), $full['text']);
        $remaining = customgroups_getgroupstatus(1, $instance, true, null, 3, 1);
        $this->assertSame(get_string('status_remaining', 'mod_customgroups', 1), $remaining['text']);

        $details = customgroups_getgroupdetails($instance, null, 2, 2);
        $this->assertSame('2 from No country', end($details)['text']);
        $this->assertSame('text-danger', end($details)['class']);
    }
}
