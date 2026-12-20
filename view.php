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
 * Prints an instance of mod_customgroups.
 *
 * @package     mod_customgroups
 * @copyright   2023 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

// Course module id.
$id = optional_param('id', 0, PARAM_INT);

// Activity instance id.
$instance = optional_param('instance', 0, PARAM_INT);

$groupid = optional_param('g', null, PARAM_INT);

// Groups list filters and pagination.
$listparams = customgroups_getlistparams();
$search = $listparams['search'] ?? '';
$page = $listparams['page'] ?? 0;
$perpage = $listparams['perpage'] ?? CUSTOMGROUPS_DEFAULT_PERPAGE;

if ($id) {
    $cm = get_coursemodule_from_id('customgroups', $id, 0, false, MUST_EXIST);
    $course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
    $moduleinstance = $DB->get_record('customgroups', ['id' => $cm->instance], '*', MUST_EXIST);
} else {
    $moduleinstance = $DB->get_record('customgroups', ['id' => $instance], '*', MUST_EXIST);
    $course = $DB->get_record('course', ['id' => $moduleinstance->course], '*', MUST_EXIST);
    $cm = get_coursemodule_from_instance('customgroups', $moduleinstance->id, $course->id, false, MUST_EXIST);
}

require_login($course, true, $cm);

/** @var \context $modulecontext */
$modulecontext = \core\context\module::instance($cm->id);
require_capability('mod/customgroups:view', $modulecontext);

$event = \mod_customgroups\event\course_module_viewed::create([
    'context' => $modulecontext,
    'objectid' => $moduleinstance->id,
]);
$event->add_record_snapshot('course_modules', $cm);
$event->add_record_snapshot('course', $course);
$event->add_record_snapshot('customgroups', $moduleinstance);
$event->trigger();

$active = customgroups_isactive($moduleinstance);

$PAGE->set_url('/mod/customgroups/view.php', array_merge(
    ['id' => $cm->id],
    is_null($groupid) ? [] : ['g' => $groupid],
    $listparams
));
$PAGE->set_title(format_string($moduleinstance->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($modulecontext);

$data = [];
$data['active'] = $active;
$data['groupview'] = !is_null($groupid);
$data['actionurl'] = new \core\url('/mod/customgroups/groupaction.php');
$data['groupurl'] = new \core\url('/mod/customgroups/view.php', ['instance' => $moduleinstance->id] + $listparams);
$data['sesskey'] = sesskey();
$data['applied'] = $moduleinstance->applied;
$data['minmembers'] = $moduleinstance->minmembers;
$data['maxmembers'] = $moduleinstance->maxmembers;
$data['maxmemberspercountry'] = $moduleinstance->maxmemberspercountry;
$data['cancreategroup'] = customgroups_cancreategroup($modulecontext, $moduleinstance->id);
/** @var \context|false $modulecontext */
$modulecontext;
$data['hasapplycap'] = $modulecontext ? has_capability('mod/customgroups:applygroups', $modulecontext) : false;
$data['canapplygroups'] = !$moduleinstance->applied && $data['hasapplycap'];
$data['creategroupurl'] = new \core\url('/mod/customgroups/editgroup.php', ['instance' => $moduleinstance->id]);
$data['applygroupsurl'] = new \core\url('/mod/customgroups/applygroups.php', ['instance' => $moduleinstance->id]);
$data['viewgroupurl'] = $moduleinstance->applied ? new \core\url('/group/index.php', ['id' => $course->id]) : null;

if (is_null($groupid)) {
    $joinedgroupid = customgroups_getjoinedgroupid($moduleinstance->id);
    $canjoin = $active && has_capability('mod/customgroups:joingroup', $modulecontext);
    $filters = customgroups_getfilters($moduleinstance, $canjoin, $joinedgroupid, $listparams);
    [$groups, $totalcount] = customgroups_getgroupslist(
        $moduleinstance,
        $canjoin,
        $joinedgroupid,
        $filters,
        $search,
        $page,
        $perpage
    );
    /** @var \core\context\module $modulecontext */
    $modulecontext;
    $imageurls = customgroups_getimageurls($modulecontext, array_keys($groups));
    $data['groups'] = [];
    foreach ($groups as $group) {
        $data['groups'][] = [
            'name' => $group->name,
            'viewurl' => new \core\url(
                '/mod/customgroups/view.php',
                ['instance' => $moduleinstance->id, 'g' => $group->id] + $listparams
            ),
            'image' => $imageurls[$group->id] ?? null,
            'status' => customgroups_getgroupstatus(
                $group->id,
                $moduleinstance,
                $canjoin,
                $joinedgroupid,
                $group->joinscount,
                $group->countrycount
            ),
            'details' => customgroups_getgroupdetails($moduleinstance, $joinedgroupid, $group->joinscount, $group->countrycount),
        ];
    }
    $listurl = new \core\url('/mod/customgroups/view.php', ['id' => $cm->id] + $listparams);
    $listurl->remove_params('page');
    $clearurl = new \core\url($listurl);
    $clearurl->remove_params(['search', ...array_keys($filters)]);
    $data['filter'] = [
        'actionurl' => $clearurl->out_omit_querystring(),
        'clearurl' => $clearurl,
        'expanded' => $search !== '' || in_array(true, array_column($filters, 'checked'), true),
        'params' => $clearurl->export_params_for_template(),
        'search' => $search,
        'filters' => array_values($filters),
    ];
    $data['hasgroups'] = $totalcount > 0;
    $data['hasnomatches'] = !$totalcount
        && $DB->record_exists('customgroups_groups', ['module' => $moduleinstance->id]);
    $data['pagingbar'] = $OUTPUT->paging_bar(
        $totalcount,
        $page,
        $perpage,
        $listurl
    );
} else {
    $group = $DB->get_record('customgroups_groups', ['id' => $groupid, 'module' => $moduleinstance->id]);
    if (!$group) {
        throw new \core\exception\moodle_exception('groupnotfound', 'mod_customgroups');
    }
    $joinedgroupid = customgroups_getjoinedgroupid($moduleinstance->id);
    $joins = $DB->get_records('customgroups_joins', ['groupid' => $group->id]);
    $users = [];
    foreach ($joins as $join) {
        $users[] = [
            'url' => new \core\url('/user/view.php', ['id' => $join->userid, 'course' => $course->id]),
            'name' => fullname($DB->get_record('user', ['id' => $join->userid], '*', MUST_EXIST)),
            'owner' => $join->userid == $group->userid,
        ];
    }
    $joinscount = count($joins);
    $countries = null;
    $countpercountries = [];
    if ($moduleinstance->maxmemberspercountry) {
        $countries = [];
        $countpercountries = customgroups_getmemberscountbycountry($group->id);
        foreach ($countpercountries as $country => $count) {
            $countries[] = [
                'name' => customgroups_getcountryname($country),
                'count' => $count,
                'class' => $country == $USER->country && $count >= $moduleinstance->maxmemberspercountry ? 'text-danger' : '',
            ];
        }
    }
    $warningtexts = [];
    if (!$joinedgroupid) {
        if ($moduleinstance->maxmembers && $joinscount >= $moduleinstance->maxmembers) {
            $warningtexts[] = [
                'text' => get_string('cannotjoin_groupreachedmaxmembers', 'mod_customgroups', $moduleinstance->maxmembers),
            ];
        }
        if (
            $moduleinstance->maxmemberspercountry
            && isset($countpercountries[$USER->country])
            && $countpercountries[$USER->country] >= $moduleinstance->maxmemberspercountry
        ) {
            $warningtexts[] = ['text' =>
                get_string(
                    'cannotjoin_groupreachedmaxmemberspercountry',
                    'mod_customgroups',
                    [
                        'country' => customgroups_getcountryname($USER->country),
                        'maxmembers' => $moduleinstance->maxmemberspercountry,
                    ]
                ),
            ];
        }
    }
    if ($moduleinstance->minmembers && $joinscount < $moduleinstance->minmembers) {
        $warningtexts[] = ['text' => get_string('minmembersnotsatisfied', 'mod_customgroups', $moduleinstance->minmembers)];
    }
    /** @var \core\context\module $modulecontext */
    $modulecontext;
    $data['listparams'] = (new \core\url('/mod/customgroups/view.php', $listparams))->export_params_for_template();
    $data['group'] = [
        'id' => $group->id,
        'name' => $group->name,
        'description' => format_text($group->description, $group->descriptionformat, ['context' => $modulecontext]),
        'joinscount' => $joinscount,
        'joined' => $group->id == $joinedgroupid,
        'joinable' => customgroups_canjoingroup($group->id, $moduleinstance, $modulecontext),
        'leaveable' => $active && ($joinedgroupid == $group->id && $group->userid != $USER->id),
        'editable' => $active && ($group->userid == $USER->id),
        'editurl' => new \core\url('/mod/customgroups/editgroup.php', ['id' => $group->id]),
        'removeurl' => new \core\url('/mod/customgroups/editgroup.php', ['action' => 'remove', 'id' => $group->id]),
        'shareurl' => new \core\url('/mod/customgroups/view.php', ['instance' => $moduleinstance->id, 'g' => $group->id]),
        'image' => customgroups_getimageurl($modulecontext, $group->id),
        'users' => $users,
        'countries' => $countries,
        'warningtexts' => $warningtexts,
    ];
    $PAGE->requires->js_call_amd('mod_customgroups/share', 'init');
}

echo $OUTPUT->header();

echo $OUTPUT->render_from_template('mod_customgroups/view', $data);

echo $OUTPUT->footer();
