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
 * Applied groups to the course
 *
 * @package     mod_customgroups
 * @copyright   2023 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/formslib.php');

$instance = required_param('instance', PARAM_INT);

$moduleinstance = $DB->get_record('customgroups', ['id' => $instance], '*', MUST_EXIST);
$course = $DB->get_record('course', ['id' => $moduleinstance->course], '*', MUST_EXIST);
$cm = get_coursemodule_from_instance('customgroups', $moduleinstance->id, $course->id, false, MUST_EXIST);

require_login($course, true, $cm);

$modulecontext = \core\context\module::instance($cm->id);
/** @var \context|false $modulecontext */
$modulecontext;
require_capability('mod/customgroups:applygroups', $modulecontext);

if ($moduleinstance->applied) {
    throw new \core\exception\moodle_exception('modulealreadyapplied', 'mod_customgroups');
}

$redirecturl = new \core\url('/mod/customgroups/view.php', ['instance' => $moduleinstance->id]);

$PAGE->set_url('/mod/customgroups/applygroups.php', ['instance' => $moduleinstance->id]);
$PAGE->set_title(format_string($course->fullname) . ': ' . get_string('applygroups', 'mod_customgroups'));
$PAGE->set_heading(get_string('applygroups', 'mod_customgroups'));
$PAGE->set_context($modulecontext);
$PAGE->navbar->add(get_string('applygroups', 'mod_customgroups'));

if (!customgroups_isgroupingvalid($moduleinstance)) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(
        get_string('defaultgroupingnotfound', 'mod_customgroups'),
        \core\output\notification::NOTIFY_ERROR,
        false
    );
    if (has_capability('moodle/course:manageactivities', $modulecontext)) {
        echo \core\output\html_writer::link(
            new \core\url('/course/modedit.php', ['update' => $cm->id, 'return' => 1]),
            get_string('editsettings'),
            ['class' => 'btn btn-primary me-2']
        );
    }
    echo \core\output\html_writer::link($redirecturl, get_string('back'), ['class' => 'btn btn-secondary']);
    echo $OUTPUT->footer();
    exit;
}

$groups = $DB->get_records('customgroups_groups', ['module' => $moduleinstance->id]);
$totalgroupscount = 0;
$totalmemberscount = 0;
$totalinaplicablegroupscount = 0;
$totalinaplicablememberscount = 0;
$applicablegroupids = [];

foreach ($groups as $group) {
    $joinscount = $DB->count_records('customgroups_joins', ['groupid' => $group->id]);
    if (customgroups_canapply($moduleinstance, $group->id)) {
        $totalgroupscount++;
        $totalmemberscount += $joinscount;
        $applicablegroupids[] = $group->id;
    } else {
        $totalinaplicablegroupscount++;
        $totalinaplicablememberscount += $joinscount;
    }
}

$message = \core\output\html_writer::tag('p', get_string('confirm_applygroups', 'mod_customgroups'));
$message .= \core\output\html_writer::start_tag('ul');
$message .= \core\output\html_writer::tag(
    'li',
    get_string('applyinggroupssummary', 'mod_customgroups', ['groups' => $totalgroupscount, 'members' => $totalmemberscount]),
    ['class' => 'text-primary']
);
$notenrolledmemberscount = customgroups_countnotenrolledmembers($moduleinstance, $applicablegroupids);
if ($notenrolledmemberscount > 0) {
    $message .= \core\output\html_writer::tag(
        'li',
        get_string('notenrolledmemberssummary', 'mod_customgroups', $notenrolledmemberscount),
        ['class' => 'text-danger']
    );
}
if ($totalinaplicablegroupscount > 0) {
    $message .= \core\output\html_writer::tag(
        'li',
        get_string(
            'inaplicablegroupssummary',
            'mod_customgroups',
            ['groups' => $totalinaplicablegroupscount, 'members' => $totalinaplicablememberscount]
        ),
        ['class' => 'text-danger']
    );
}
$message .= \core\output\html_writer::end_tag('ul');

$form = new \mod_customgroups\form\confirm_form(null, [
    'title' => get_string('applygroups', 'mod_customgroups'),
    'message' => $message,
    'instance' => $moduleinstance->id,
]);
if ($form->is_cancelled()) {
    redirect($redirecturl);
    exit;
}
if ($form->is_submitted()) {
    try {
        customgroups_applymodule($moduleinstance);
    } catch (\Throwable $exception) {
        $expectederrors = ['modulealreadyapplied', 'defaultgroupingnotfound', 'instancebusy'];
        if ($exception instanceof \core\exception\moodle_exception && in_array($exception->errorcode, $expectederrors)) {
            throw $exception;
        }
        $details = get_exception_info($exception);
        $debuginfo = "{$details->message} {$details->debuginfo}" . PHP_EOL . format_backtrace($details->backtrace, true);
        // phpcs:ignore moodle.PHP.ForbiddenFunctions.FoundWithAlternative
        error_log("mod_customgroups: applying instance {$moduleinstance->id} failed: {$debuginfo}");
        throw new \core\exception\moodle_exception('applyfailed', 'mod_customgroups', $redirecturl, null, $debuginfo);
    }
    redirect($redirecturl);
    exit;
}

echo $OUTPUT->header();

$form->display();

echo $OUTPUT->footer();
