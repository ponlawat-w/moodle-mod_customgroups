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
 * Library of interface functions and constants.
 *
 * @package     mod_customgroups
 * @copyright   2023 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../group/lib.php');

/** Ratio of members to capacity from which a group is considered nearly full */
define('CUSTOMGROUPS_NEARLYFULL_RATIO', 0.75);

/** Default number of groups per page in groups list */
define('CUSTOMGROUPS_DEFAULT_PERPAGE', 20);

/** Maximum length of a group name, same as the one of Moodle course groups */
define('CUSTOMGROUPS_GROUPNAME_MAXLENGTH', 254);

/** Seconds to wait for another change in the same module instance to finish */
define('CUSTOMGROUPS_LOCK_TIMEOUT', 10);

/**
 * Return if the plugin supports $feature.
 *
 * @param string $feature Constant representing the feature.
 * @return true | null True if the feature is supported, null otherwise.
 */
function customgroups_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
            return true;
        case FEATURE_BACKUP_MOODLE2:
            return true;
        default:
            return null;
    }
}

/**
 * Saves a new instance of the mod_customgroups into the database.
 *
 * Given an object containing all the necessary data, (defined by the form
 * in mod_form.php) this function will create a new instance and return the id
 * number of the instance.
 *
 * @param object $moduleinstance An object from the form.
 * @return int The id of the newly inserted record.
 */
function customgroups_add_instance($moduleinstance) {
    global $DB;

    $instance = new stdClass();
    $instance->course = $moduleinstance->course;
    $instance->name = $moduleinstance->name;
    $instance->active = isset($moduleinstance->active) ? ($moduleinstance->active ? 1 : 0) : 0;
    $instance->applied = 0;
    $instance->timecreated = time();
    $instance->timemodified = time();
    $instance->timedeactivated = isset($moduleinstance->timedeactivated) ? $moduleinstance->timedeactivated : null;
    $instance->intro = $moduleinstance->intro;
    $instance->introformat = $moduleinstance->introformat;
    $instance->defaultgrouping = $moduleinstance->defaultgrouping;
    $instance->minmembers = $moduleinstance->minmembers;
    $instance->maxmembers = $moduleinstance->maxmembers;
    $instance->maxmemberspercountry = $moduleinstance->maxmemberspercountry;

    $id = $DB->insert_record('customgroups', $instance);

    return $id;
}

/**
 * Updates an instance of the mod_customgroups in the database.
 *
 * Given an object containing all the necessary data (defined in mod_form.php),
 * this function will update an existing instance with new data.
 *
 * @param object $moduleinstance An object from the form in mod_form.php.
 * @return bool True if successful, false otherwise.
 */
function customgroups_update_instance($moduleinstance) {
    global $DB;

    $moduleinstancefromdb = $DB->get_record('customgroups', ['id' => $moduleinstance->id], '*', MUST_EXIST);

    $instance = new stdClass();
    $instance->id = $moduleinstance->id;
    $instance->course = $moduleinstance->course;
    $instance->name = $moduleinstance->name;
    $instance->intro = $moduleinstance->intro;
    $instance->introformat = $moduleinstance->introformat;
    $instance->timemodified = time();
    if (!$moduleinstancefromdb->applied) {
        $instance->active = isset($moduleinstance->active) ? ($moduleinstance->active ? 1 : 0) : 0;
        $instance->timedeactivated = isset($moduleinstance->timedeactivated) ? $moduleinstance->timedeactivated : null;
        $instance->defaultgrouping = $moduleinstance->defaultgrouping;
        $instance->minmembers = $moduleinstance->minmembers;
        $instance->maxmembers = $moduleinstance->maxmembers;
        $instance->maxmemberspercountry = $moduleinstance->maxmemberspercountry;
    }

    return $DB->update_record('customgroups', $instance);
}

/**
 * Removes an instance of the mod_customgroups from the database.
 *
 * @param int $id Id of the module instance.
 * @return bool True if successful, false on failure.
 */
function customgroups_delete_instance($id) {
    global $DB;

    // Already deleted (e.g. a retried deletion task), nothing left to remove.
    if (!$DB->record_exists('customgroups', ['id' => $id])) {
        return true;
    }

    $coursemodule = get_coursemodule_from_instance('customgroups', $id, 0, false, MUST_EXIST);
    $modulecontext = \core\context\module::instance($coursemodule->id);
    customgroups_deleteallgroups($modulecontext, $id);

    $fs = get_file_storage();
    $fs->delete_area_files($modulecontext->id, 'mod_customgroups');

    return $DB->delete_records('customgroups', ['id' => $id]);
}

/**
 * Delete all custom groups, including their members and images, in a module instance
 *
 * @param \core\context\module $modulecontext
 * @param int $instanceid
 * @return void
 */
function customgroups_deleteallgroups(\core\context\module $modulecontext, $instanceid) {
    global $DB;
    $groups = $DB->get_records('customgroups_groups', ['module' => $instanceid], '', 'id');
    foreach ($groups as $group) {
        customgroups_deletegroup($modulecontext, $group->id);
    }
}

/**
 * Return true if module instance is active
 *
 * @param stdClass $instance
 * @return bool
 */
function customgroups_isactive($instance) {
    return $instance->active && (!$instance->timedeactivated || time() < $instance->timedeactivated);
}

/**
 * Run a callback while no other request can run one with the same lock name in the same module instance
 *
 * @param int $instanceid
 * @param callable $callback Receives the module instance as it is in the database once the lock is acquired
 * @param int $timeout Seconds to wait for the lock
 * @param string $name Lock name, by default the one for changing groups
 * @return mixed Return value of the callback
 */
function customgroups_runlocked($instanceid, callable $callback, $timeout = CUSTOMGROUPS_LOCK_TIMEOUT, $name = 'instance') {
    global $DB;

    $lock = \core\lock\lock_config::get_lock_factory('mod_customgroups')->get_lock("{$name}_{$instanceid}", $timeout);
    if (!$lock) {
        throw new \core\exception\moodle_exception(
            'instancebusy',
            'mod_customgroups',
            new \core\url('/mod/customgroups/view.php', ['instance' => $instanceid])
        );
    }
    try {
        return $callback($DB->get_record('customgroups', ['id' => $instanceid], '*', MUST_EXIST));
    } finally {
        $lock->release();
    }
}

/**
 * Run a callback under the lock of a module instance, only if the instance is still active by then
 *
 * @param int $instanceid
 * @param callable $callback Receives the module instance as it is in the database once the lock is acquired
 * @return mixed Return value of the callback
 */
function customgroups_runwhileactive($instanceid, callable $callback) {
    return customgroups_runlocked($instanceid, function ($instance) use ($callback) {
        if (!customgroups_isactive($instance)) {
            throw new \core\exception\moodle_exception(
                'modulenotactive',
                'mod_customgroups',
                new \core\url('/mod/customgroups/view.php', ['instance' => $instance->id])
            );
        }
        return $callback($instance);
    });
}

/**
 * Returns true if user can create a new group in a module instance
 *
 * @param \context $modcontext
 * @param int $instanceid
 * @param int $userid
 * @return bool
 */
function customgroups_cancreategroup($modcontext, $instanceid, $userid = 0) {
    global $DB, $USER;
    $user = $userid ? $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST) : $USER;
    if (!has_capability('mod/customgroups:creategroup', $modcontext, $user)) {
        return false;
    }
    if ($DB->count_records('customgroups_groups', ['module' => $instanceid, 'userid' => $user->id])) {
        return false;
    }
    if (customgroups_getjoinedgroupid($instanceid, $userid)) {
        return false;
    }
    return true;
}

/**
 * Create a new group from form data
 * THIS FUNCTION DOES NOT CHECK WHETHER MODULE IS ACTIVE OR NOT
 *
 * @param int $instance
 * @param int $courseid
 * @param object $data
 * @param \core\context\module $modcontext
 * @return int
 */
function customgroups_creategroupfromform($instance, $courseid, $data, $modcontext) {
    global $DB, $USER;

    $group = new stdClass();
    $group->module = $instance;
    $group->course = $courseid;
    $group->name = $data->name;
    $group->description = $data->description['text'];
    $group->descriptionformat = $data->description['format'];
    $group->userid = $USER->id;
    $group->timecreated = time();

    $id = $DB->insert_record('customgroups_groups', $group);
    \mod_customgroups\event\group_created::createfromid($id, $modcontext)->trigger();
    customgroups_joingroup($id, $modcontext);
    return $id;
}

/**
 * Check if user can join group
 *
 * @param int $groupid
 * @param \stdClass $instance
 * @param \context $modcontext
 * @param \stdClass $user
 * @return bool
 */
function customgroups_canjoingroup($groupid, $instance, $modcontext, $user = null) {
    global $DB, $USER;
    $user = $user ? $user : $USER;

    if (!customgroups_isactive($instance)) {
        return false;
    }
    if (!has_capability('mod/customgroups:joingroup', $modcontext, $user)) {
        return false;
    }
    if (customgroups_getjoinedgroupid($instance->id, $user->id)) {
        return false;
    }
    $joinscount = $DB->count_records('customgroups_joins', ['groupid' => $groupid]);
    if ($instance->maxmembers && $joinscount >= $instance->maxmembers) {
        return false;
    }
    $countrymemberscount = $DB->get_record_sql(
        <<<SQL
            SELECT COUNT(*) countrymemberscount
            FROM {customgroups_joins} j
                JOIN {user} u ON j.userid = u.id
            WHERE j.groupid = ?
                AND u.country = ?
        SQL,
        [$groupid, $user->country]
    )->countrymemberscount;
    return !customgroups_islimitreached($instance, $joinscount, $countrymemberscount);
}

/**
 * True if a group has reached member limit, either total or by country of the user
 *
 * @param \stdClass $instance
 * @param int $joinscount Number of members in the group
 * @param int $countrycount Number of members in the group from the user's country
 * @return bool
 */
function customgroups_islimitreached($instance, $joinscount, $countrycount) {
    return ($instance->maxmembers && $joinscount >= $instance->maxmembers)
        || ($instance->maxmemberspercountry && $countrycount >= $instance->maxmemberspercountry);
}

/**
 * Get parameters of groups list from the current request, to be kept in links that lead back to the list
 *
 * @return array with keys being URL parameter names, parameters with default values are omitted
 */
function customgroups_getlistparams() {
    $params = [
        'search' => trim(preg_replace('/\s+/u', ' ', optional_param('search', '', PARAM_RAW_TRIMMED))),
        'joinable' => optional_param('joinable', 0, PARAM_BOOL),
        'minmembersnotmet' => optional_param('minmembersnotmet', 0, PARAM_BOOL),
        'page' => max(0, optional_param('page', 0, PARAM_INT)),
    ];
    $perpage = max(1, optional_param('perpage', CUSTOMGROUPS_DEFAULT_PERPAGE, PARAM_INT));
    if ($perpage != CUSTOMGROUPS_DEFAULT_PERPAGE) {
        $params['perpage'] = $perpage;
    }
    return array_filter($params, fn($value) => $value !== 0 && $value !== '');
}

/**
 * Convert text to the form used for comparing it with search keywords, ignoring letter case and accents of Latin letters
 *
 * @param string $text
 * @return string
 */
function customgroups_tosearchabletext($text) {
    return (string)transliterator_transliterate('NFC; Latin-ASCII; Lower', $text);
}

/**
 * Get IDs of groups that contain every keyword, either in their names or in the plain text of their descriptions
 *
 * @param \stdClass $instance
 * @param string $search Keywords separated by spaces
 * @return int[]
 */
function customgroups_getsearchedgroupids($instance, $search) {
    global $DB;
    $keywords = preg_split('/\s+/u', customgroups_tosearchabletext($search), -1, PREG_SPLIT_NO_EMPTY);
    $groups = $DB->get_records(
        'customgroups_groups',
        ['module' => $instance->id],
        '',
        'id, name, description, descriptionformat'
    );
    $groupids = [];
    foreach ($groups as $group) {
        $text = customgroups_tosearchabletext(
            $group->name . "\n" . content_to_text($group->description, $group->descriptionformat)
        );
        $missingkeywords = array_filter($keywords, fn($keyword) => !str_contains($text, $keyword));
        if (!$missingkeywords) {
            $groupids[] = $group->id;
        }
    }
    return $groupids;
}

/**
 * Get filters of groups list for the current user, filters that are not available are disabled and never checked
 *
 * @param \stdClass $instance
 * @param bool $canjoin True if the instance is active and the current user has capability to join groups
 * @param int|null $joinedgroupid Group ID the current user has joined in the instance
 * @param array $listparams Parameters from customgroups_getlistparams()
 * @return array of arrays with keys name, label, checked, disabled and message, indexed by filter name
 */
function customgroups_getfilters($instance, $canjoin, $joinedgroupid, array $listparams) {
    $joinablemessage = null;
    if ($joinedgroupid) {
        $joinablemessage = get_string('filter_alreadyjoined', 'mod_customgroups');
    } else if (!$canjoin) {
        $joinablemessage = get_string('filter_joiningdisabled', 'mod_customgroups');
    }
    $messages = [
        'joinable' => $joinablemessage,
        'minmembersnotmet' => $instance->minmembers ? null : get_string('filter_nominmembers', 'mod_customgroups'),
    ];
    $filters = [];
    foreach ($messages as $name => $message) {
        $filters[$name] = [
            'name' => $name,
            'label' => get_string("filter_{$name}", 'mod_customgroups'),
            'checked' => is_null($message) && !empty($listparams[$name]),
            'disabled' => !is_null($message),
            'message' => $message,
        ];
    }
    return $filters;
}

/**
 * Get a page of groups list for the current user
 * Joined group comes first; otherwise joinable groups come first, under the same conditions as customgroups_canjoingroup
 *
 * @param \stdClass $instance
 * @param bool $canjoin True if the instance is active and the current user has capability to join groups
 * @param int|null $joinedgroupid Group ID the current user has joined in the instance
 * @param array $filters Filters from customgroups_getfilters()
 * @param string $search Keywords separated by spaces, or empty string to not search
 * @param int $page
 * @param int $perpage
 * @return array [groups with fields id, name, joinscount and countrycount, total number of groups matching the filters]
 */
function customgroups_getgroupslist($instance, $canjoin, $joinedgroupid, array $filters, $search, $page, $perpage) {
    global $DB, $USER;

    $params = ['module' => $instance->id];
    $countryjoinsql = '';
    $countrycountsql = '0';
    if ($instance->maxmemberspercountry) {
        $countryjoinsql = 'LEFT JOIN {user} u ON j.userid = u.id AND u.country = :country';
        $countrycountsql = 'COUNT(u.id)';
        $params['country'] = $USER->country;
    }

    $searchsql = '';
    if ($search !== '') {
        [$searchidssql, $searchparams] = $DB->get_in_or_equal(
            customgroups_getsearchedgroupids($instance, $search),
            SQL_PARAMS_NAMED,
            'searchedgroupid',
            true,
            0
        );
        $searchsql = "AND g.id {$searchidssql}";
        $params += $searchparams;
    }

    $joinableconditions = [];
    $joinableparams = [];
    if ($instance->maxmembers) {
        $joinableconditions[] = 'COUNT(j.id) < :maxmembers';
        $joinableparams['maxmembers'] = $instance->maxmembers;
    }
    if ($instance->maxmemberspercountry) {
        $joinableconditions[] = "{$countrycountsql} < :maxmemberspercountry";
        $joinableparams['maxmemberspercountry'] = $instance->maxmemberspercountry;
    }

    $havingconditions = [];
    if ($filters['joinable']['checked']) {
        $havingconditions = $joinableconditions;
        $params += $joinableparams;
    }
    if ($filters['minmembersnotmet']['checked']) {
        $havingconditions[] = 'COUNT(j.id) < :minmembers';
        $params['minmembers'] = $instance->minmembers;
    }
    $havingsql = $havingconditions ? 'HAVING ' . implode(' AND ', $havingconditions) : '';

    $sorts = ['COUNT(j.id) ASC', 'g.name ASC', 'g.id ASC'];
    $sortparams = [];
    if ($joinedgroupid) {
        array_unshift($sorts, 'CASE WHEN g.id = :joinedgroupid THEN 0 ELSE 1 END');
        $sortparams['joinedgroupid'] = $joinedgroupid;
    } else if ($canjoin && $joinableconditions && !$filters['joinable']['checked']) {
        array_unshift($sorts, 'CASE WHEN ' . implode(' AND ', $joinableconditions) . ' THEN 0 ELSE 1 END');
        $sortparams = $joinableparams;
    }
    $sortsql = implode(', ', $sorts);

    $groupssql = <<<SQL
        SELECT g.id, g.name, COUNT(j.id) joinscount, {$countrycountsql} countrycount
        FROM {customgroups_groups} g
            LEFT JOIN {customgroups_joins} j ON j.groupid = g.id
            {$countryjoinsql}
        WHERE g.module = :module {$searchsql}
        GROUP BY g.id, g.name
        {$havingsql}
    SQL;
    $totalcount = $DB->count_records_sql("SELECT COUNT(1) FROM ({$groupssql}) filteredgroups", $params);
    $groups = $DB->get_records_sql(
        "{$groupssql} ORDER BY {$sortsql}",
        array_merge($params, $sortparams),
        $page * $perpage,
        $perpage
    );
    return [$groups, $totalcount];
}

/**
 * Get status badge of a group for the current user in groups list
 *
 * @param int $groupid
 * @param \stdClass $instance
 * @param bool $canjoin True if the instance is active and the current user has capability to join groups
 * @param int|null $joinedgroupid Group ID the current user has joined in the instance
 * @param int $joinscount Number of members in the group
 * @param int $countrycount Number of members in the group from the current user's country
 * @return array|null with keys text and class, or null if there is no status
 */
function customgroups_getgroupstatus($groupid, $instance, $canjoin, $joinedgroupid, $joinscount, $countrycount) {
    if ($joinedgroupid) {
        return $groupid == $joinedgroupid
            ? ['text' => get_string('status_joined', 'mod_customgroups'), 'class' => 'text-bg-primary']
            : null;
    }
    if (customgroups_islimitreached($instance, $joinscount, $countrycount)) {
        return ['text' => get_string('status_full', 'mod_customgroups'), 'class' => 'text-bg-danger'];
    }
    if ($instance->maxmembers && $joinscount >= $instance->maxmembers * CUSTOMGROUPS_NEARLYFULL_RATIO) {
        $remaining = $instance->maxmembers - $joinscount;
        if ($instance->maxmemberspercountry) {
            $remaining = min($remaining, $instance->maxmemberspercountry - $countrycount);
        }
        return [
            'text' => get_string('status_remaining', 'mod_customgroups', $remaining),
            'class' => 'text-bg-warning',
        ];
    }
    if ($canjoin) {
        return ['text' => get_string('status_available', 'mod_customgroups'), 'class' => 'text-bg-success'];
    }
    return null;
}

/**
 * Get detail texts of a group for the current user in groups list
 * Texts are highlighted only when the current user has not joined any group in the instance
 *
 * @param \stdClass $instance
 * @param int|null $joinedgroupid Group ID the current user has joined in the instance
 * @param int $joinscount Number of members in the group
 * @param int $countrycount Number of members in the group from the current user's country
 * @return array of arrays with keys text, class and first
 */
function customgroups_getgroupdetails($instance, $joinedgroupid, $joinscount, $countrycount) {
    global $USER;

    $details = [[
        'text' => get_string($joinscount == 1 ? 'detail_member' : 'detail_members', 'mod_customgroups', $joinscount),
        'class' => 'text-muted',
    ]];
    if ($instance->minmembers && $joinscount < $instance->minmembers) {
        $details[] = [
            'text' => get_string('detail_needed', 'mod_customgroups', $instance->minmembers - $joinscount),
            'class' => 'text-warning',
        ];
    }
    if ($instance->maxmemberspercountry) {
        $details[] = [
            'text' => get_string('detail_fromcountry', 'mod_customgroups', [
                'count' => $countrycount,
                'country' => customgroups_getcountryname($USER->country),
            ]),
            'class' => $countrycount >= $instance->maxmemberspercountry ? 'text-danger' : 'text-muted',
        ];
    }
    foreach ($details as $i => $detail) {
        $details[$i]['first'] = $i == 0;
        if ($joinedgroupid) {
            $details[$i]['class'] = 'text-muted';
        }
    }
    return $details;
}

/**
 * True if user has joined any group in the given module instance ID
 *
 * @param int $instanceid
 * @param int $userid
 * @return bool
 */
function customgroups_isjoined($instanceid, $userid = 0) {
    global $DB, $USER;
    $userid = $userid ? $userid : $USER->id;
    return $DB->get_record_sql(
        <<<SQL
            SELECT COUNT(*) joinscount
            FROM {customgroups_joins} j
                JOIN {customgroups_groups} g ON j.groupid = g.id
            WHERE g.module = ?
                AND j.userid = ?
        SQL,
        [$instanceid, $userid]
    )->joinscount > 0;
}

/**
 * Get duser joined group ID
 *
 * @param int $instanceid
 * @param int $userid
 * @return int|null
 */
function customgroups_getjoinedgroupid($instanceid, $userid = 0) {
    global $DB, $USER;
    $userid = $userid ? $userid : $USER->id;
    $record = $DB->get_record_sql(
        <<<SQL
            SELECT j.groupid groupid
            FROM {customgroups_joins} j
                JOIN {customgroups_groups} g ON j.groupid = g.id
            WHERE g.module = ?
                AND j.userid = ?
        SQL,
        [$instanceid, $userid]
    );
    return $record ? $record->groupid : null;
}

/**
 * Join user to a group
 * THIS METHOD DOES NOT CHECK MODULE CONDITIONS
 *
 * @param int $groupid
 * @param \core\context\module $modcontext
 * @param int|null $userid
 * @return int
 */
function customgroups_joingroup($groupid, $modcontext, $userid = 0) {
    global $DB, $USER;
    /** @var \moodle_database $DB */
    $DB;

    $userid = $userid ? $userid : $USER->id;

    $record = new stdClass();
    $record->groupid = $groupid;
    $record->userid = $userid;
    $record->timejoined = time();

    $newid = $DB->insert_record('customgroups_joins', $record);
    \mod_customgroups\event\group_joined::createfromrecord($record, $newid, $modcontext)->trigger();
    return $newid;
}

/**
 * Join the current user to a group, only if module conditions still allow it once the lock is acquired
 * Nothing changes if the user is already in the group, e.g. when the join button is clicked twice
 *
 * @param int $groupid
 * @param int $instanceid
 * @param \core\context\module $modcontext
 * @return void
 */
function customgroups_joingroupifallowed($groupid, $instanceid, $modcontext) {
    customgroups_runwhileactive($instanceid, function ($instance) use ($groupid, $modcontext) {
        global $DB;
        if (!$DB->record_exists('customgroups_groups', ['id' => $groupid, 'module' => $instance->id])) {
            throw new \core\exception\moodle_exception('groupnotfound', 'mod_customgroups');
        }
        if (customgroups_getjoinedgroupid($instance->id) == $groupid) {
            return;
        }
        if (!customgroups_canjoingroup($groupid, $instance, $modcontext)) {
            throw new \core\exception\moodle_exception('cannotjoingroup', 'mod_customgroups');
        }
        customgroups_joingroup($groupid, $modcontext);
    });
}

/**
 * Leave user from a group
 *
 * @param int $groupid
 * @param \core\context\module $modcontext
 * @param int|null $userid
 * @return void
 */
function customgroups_leavegroup($groupid, $modcontext, $userid = 0) {
    global $DB, $USER;

    $userid = $userid ? $userid : $USER->id;

    $event = \mod_customgroups\event\group_left::createfromid($groupid, $userid, $modcontext);
    $DB->delete_records('customgroups_joins', ['groupid' => $groupid, 'userid' => $userid]);
    $event->trigger();
}

/**
 * Remove the current user from a group, and delete the group if nobody is left and it has no owner
 * Nothing changes if the user is not in the group, e.g. when the leave button is clicked twice
 *
 * @param int $groupid
 * @param int $instanceid
 * @param \core\context\module $modcontext
 * @return void
 */
function customgroups_leavegroupifjoined($groupid, $instanceid, $modcontext) {
    customgroups_runwhileactive($instanceid, function ($instance) use ($groupid, $modcontext) {
        if (customgroups_getjoinedgroupid($instance->id) == $groupid) {
            customgroups_leavegroup($groupid, $modcontext);
            customgroups_deletegroupifabandoned($groupid, $modcontext);
        }
    });
}

/**
 * Remove a user who is no longer enrolled from groups, only in module instances that are not applied yet
 *
 * @param int $userid
 * @param int $courseid Course the user is no longer enrolled in, 0 for all courses
 * @return void
 */
function customgroups_removeunenrolleduser($userid, $courseid = 0) {
    global $DB;
    $coursesql = $courseid ? 'AND c.course = :courseid' : '';
    $instanceids = $DB->get_fieldset_sql(
        <<<SQL
            SELECT DISTINCT c.id
            FROM {customgroups} c
                JOIN {customgroups_groups} g ON g.module = c.id
                LEFT JOIN {customgroups_joins} j ON j.groupid = g.id AND j.userid = :memberid
            WHERE c.applied = 0 {$coursesql}
                AND (g.userid = :ownerid OR j.id IS NOT NULL)
        SQL,
        ['memberid' => $userid, 'ownerid' => $userid] + ($courseid ? ['courseid' => $courseid] : [])
    );
    foreach ($instanceids as $instanceid) {
        customgroups_runlocked($instanceid, function ($instance) use ($userid) {
            if (!$instance->applied) {
                customgroups_removeuserfrominstance($instance, $userid);
            }
        });
    }
}

/**
 * Get groups in a module instance that a user owns or is a member of
 *
 * @param int $instanceid
 * @param int $userid
 * @return stdClass[] with fields id, userid (owner) and joinscount (more than zero if the user is a member)
 */
function customgroups_getusergroups($instanceid, $userid) {
    global $DB;
    return $DB->get_records_sql(
        <<<SQL
            SELECT g.id, g.userid, COUNT(j.id) joinscount
            FROM {customgroups_groups} g
                LEFT JOIN {customgroups_joins} j ON j.groupid = g.id AND j.userid = :memberid
            WHERE g.module = :module
            GROUP BY g.id, g.userid
            HAVING g.userid = :ownerid OR COUNT(j.id) > 0
        SQL,
        ['memberid' => $userid, 'module' => $instanceid, 'ownerid' => $userid]
    );
}

/**
 * Remove a user from groups in a module instance
 * Groups created by the user are kept without an owner for the other members, or deleted if there are none
 * THIS FUNCTION DOES NOT CHECK WHETHER MODULE IS APPLIED OR NOT
 *
 * @param stdClass $instance
 * @param int $userid
 * @return void
 */
function customgroups_removeuserfrominstance($instance, $userid) {
    global $DB;
    $cm = get_coursemodule_from_instance('customgroups', $instance->id, $instance->course, false, MUST_EXIST);
    $modcontext = \core\context\module::instance($cm->id);
    foreach (customgroups_getusergroups($instance->id, $userid) as $group) {
        if ($group->joinscount) {
            customgroups_leavegroup($group->id, $modcontext, $userid);
        }
        if ($group->userid == $userid) {
            $DB->set_field('customgroups_groups', 'userid', 0, ['id' => $group->id]);
        }
        customgroups_deletegroupifabandoned($group->id, $modcontext);
    }
}

/**
 * Clear descriptions and images of groups owned by a user, only in module instances that are not applied yet
 *
 * @param int $userid
 * @return void
 */
function customgroups_clearownedgroups($userid) {
    global $DB;
    $groups = $DB->get_records_sql(
        <<<SQL
            SELECT g.id, cm.id cmid
            FROM {customgroups_groups} g
                JOIN {customgroups} c ON c.id = g.module
                JOIN {modules} m ON m.name = 'customgroups'
                JOIN {course_modules} cm ON cm.module = m.id AND cm.instance = c.id
            WHERE g.userid = ? AND c.applied = 0
        SQL,
        [$userid]
    );
    foreach ($groups as $group) {
        customgroups_cleargroupcontent($group->id, \core\context\module::instance($group->cmid));
    }
}

/**
 * Clear the description and the image of a group
 *
 * @param int $groupid
 * @param \core\context\module $modcontext
 * @return void
 */
function customgroups_cleargroupcontent($groupid, $modcontext) {
    global $DB;
    customgroups_deleteexistingimages($modcontext, $groupid);
    $DB->set_field('customgroups_groups', 'description', '', ['id' => $groupid]);
}

/**
 * Delete a group if it has neither an owner nor members
 *
 * @param int $groupid
 * @param \core\context\module $modcontext
 * @return void
 */
function customgroups_deletegroupifabandoned($groupid, $modcontext) {
    global $DB;
    if (
        $DB->record_exists('customgroups_groups', ['id' => $groupid, 'userid' => 0])
        && !$DB->record_exists('customgroups_joins', ['groupid' => $groupid])
    ) {
        customgroups_deletegroup($modcontext, $groupid);
    }
}

/**
 * Delete a custom group
 *
 * @param \core\context\module $modulecontext
 * @param int $groupid
 * @return void
 */
function customgroups_deletegroup($modulecontext, $groupid) {
    global $DB;
    customgroups_deleteexistingimages($modulecontext, $groupid);
    $DB->delete_records('customgroups_joins', ['groupid' => $groupid]);
    $DB->delete_records('customgroups_groups', ['id' => $groupid]);
    \mod_customgroups\event\group_deleted::createfromid($groupid, $modulecontext)->trigger();
}

/**
 * Test if group can be applied to course
 *
 * @param stdClass $moduleinstance
 * @param int $groupid
 * @return bool
 */
function customgroups_canapply($moduleinstance, $groupid) {
    global $DB;
    if (!$moduleinstance->minmembers) {
        return $DB->count_records('customgroups_joins', ['groupid' => $groupid]) > 0;
    }
    return $DB->count_records('customgroups_joins', ['groupid' => $groupid]) >= $moduleinstance->minmembers;
}

/**
 * Count members of groups who are not enrolled in the course, they will be skipped when applying
 *
 * @param stdClass $moduleinstance
 * @param int[] $groupids
 * @return int
 */
function customgroups_countnotenrolledmembers($moduleinstance, array $groupids) {
    global $DB;
    if (!$groupids) {
        return 0;
    }
    [$enrolledsql, $enrolledparams] = get_enrolled_sql(\core\context\course::instance($moduleinstance->course));
    [$groupidssql, $groupidsparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED);
    return $DB->count_records_select(
        'customgroups_joins',
        "groupid {$groupidssql} AND userid NOT IN ({$enrolledsql})",
        $groupidsparams + $enrolledparams
    );
}

/**
 * Test if the default grouping of a module instance can be used, either not set or existing in the same course
 *
 * @param stdClass $moduleinstance
 * @return bool
 */
function customgroups_isgroupingvalid($moduleinstance) {
    global $DB;
    return !$moduleinstance->defaultgrouping || $DB->record_exists('groupings', [
        'id' => $moduleinstance->defaultgrouping,
        'courseid' => $moduleinstance->course,
    ]);
}

/**
 * Apply group from module instance to course
 * THIS FUNCTION DOES NOT CHECK IF A GROUP CAN BE APPLIED UNDER MODULE CONDITIONS
 *
 * @param stdClass $moduleinstance
 * @param stdClass $group
 */
function customgroups_applygroup($moduleinstance, $group) {
    global $DB;
    $groupdata = new stdClass();
    $groupdata->courseid = $moduleinstance->course;
    $groupdata->name = core_text::substr($group->name, 0, CUSTOMGROUPS_GROUPNAME_MAXLENGTH);
    $newgroupid = groups_create_group($groupdata);
    if (!$newgroupid) {
        throw new \core\exception\moodle_exception('cannotcreategroup', 'mod_customgroups');
    }
    if ($moduleinstance->defaultgrouping) {
        groups_assign_grouping($moduleinstance->defaultgrouping, $newgroupid);
    }
    $joins = $DB->get_records('customgroups_joins', ['groupid' => $group->id]);
    foreach ($joins as $join) {
        groups_add_member($newgroupid, $join->userid);
    }
}

/**
 * Apply groups tha can be applied from module instance to course.
 * THIS FUNCTION DOES NOT DEACTIVATE THE MODULE
 *
 * @param stdClass $moduleinstance
 */
function customgroups_applygroups($moduleinstance) {
    global $DB;
    $groups = $DB->get_records('customgroups_groups', ['module' => $moduleinstance->id]);
    foreach ($groups as $group) {
        if (!customgroups_canapply($moduleinstance, $group->id)) {
            continue;
        }
        customgroups_applygroup($moduleinstance, $group);
    }
}

/**
 * Apply module instance groups to course and deactive the module, or change nothing if any of these fails
 * The module is already inactive while applying, so that changes of groups are refused without waiting
 *
 * @param stdClass $moduleinstance
 */
function customgroups_applymodule($moduleinstance) {
    core_php_time_limit::raise();
    customgroups_runlocked($moduleinstance->id, function ($instance) {
        global $DB;
        $viewurl = new \core\url('/mod/customgroups/view.php', ['instance' => $instance->id]);
        if ($instance->applied) {
            throw new \core\exception\moodle_exception('modulealreadyapplied', 'mod_customgroups', $viewurl);
        }
        if (!customgroups_isgroupingvalid($instance)) {
            throw new \core\exception\moodle_exception('defaultgroupingnotfound', 'mod_customgroups', $viewurl);
        }

        customgroups_runlocked(
            $instance->id,
            fn($lockedinstance) => $DB->set_field('customgroups', 'active', 0, ['id' => $lockedinstance->id])
        );
        $isapplied = false;
        $transaction = $DB->start_delegated_transaction();
        try {
            customgroups_applygroups($instance);
            $DB->set_field('customgroups', 'applied', 1, ['id' => $instance->id]);
            \mod_customgroups\event\group_applied::createfrommoduleinstanceid($instance->id)->trigger();
            $transaction->allow_commit();
            $isapplied = true;
        } catch (\Throwable $exception) {
            if ($transaction->is_disposed()) {
                throw $exception;
            }
            $transaction->rollback($exception);
        } finally {
            if (!$isapplied) {
                $DB->set_field('customgroups', 'active', $instance->active, ['id' => $instance->id]);
            }
            customgroups_resetgroupcaches($instance->course);
        }
    }, 0, 'applying');
}

/**
 * Reset caches of course groups, as they may have been filled by other requests during a transaction
 *
 * @param int $courseid
 * @return void
 */
function customgroups_resetgroupcaches($courseid) {
    cache_helper::invalidate_by_definition('core', 'groupdata', [], [$courseid]);
    cache_helper::purge_by_definition('core', 'user_group_groupings');
}

/**
 * Get country name from country code, falls back to a string for no country when code is empty
 *
 * @param string|null $country
 * @return string
 */
function customgroups_getcountryname($country) {
    return $country ? get_string($country, 'countries') : get_string('nocountry', 'mod_customgroups');
}

/**
 * Get members of a group in the order they joined, with the fields needed for their names and countries
 *
 * @param int $groupid
 * @return stdClass[] with fields userid, country and all user name fields, indexed by join ID
 */
function customgroups_getmembers($groupid) {
    global $DB;
    $namefields = \core_user\fields::for_name()->get_sql('u')->selects;
    return $DB->get_records_sql(
        <<<SQL
            SELECT j.id, j.userid, u.country {$namefields}
            FROM {customgroups_joins} j
                JOIN {user} u ON j.userid = u.id
            WHERE j.groupid = ?
            ORDER BY j.id ASC
        SQL,
        [$groupid]
    );
}

/**
 * Get members count by country
 *
 * @param stdClass[] $members Members from customgroups_getmembers()
 * @return array with key being country and value being count, sorted by country
 */
function customgroups_getmemberscountbycountry(array $members) {
    $results = array_count_values(array_column($members, 'country'));
    ksort($results);
    return $results;
}

/**
 * Delete existing images
 *
 * @param \core\context\module $modulecontext
 * @param int $groupid
 * @return void
 */
function customgroups_deleteexistingimages(\core\context\module $modulecontext, $groupid) {
    $fs = get_file_storage();
    $fs->delete_area_files(
        $modulecontext->id,
        'mod_customgroups',
        'groupimages',
        $groupid
    );
}

/**
 * Get image URL
 *
 * @param \core\context\module $modulecontext
 * @param int $groupid
 * @return \core\url|null
 */
function customgroups_getimageurl(\core\context\module $modulecontext, $groupid) {
    return customgroups_getimageurls($modulecontext, [$groupid])[$groupid] ?? null;
}

/**
 * Get image URLs of multiple groups
 *
 * @param \core\context\module $modulecontext
 * @param int[] $groupids
 * @return \core\url[] with key being group ID, groups without image are omitted
 */
function customgroups_getimageurls(\core\context\module $modulecontext, array $groupids) {
    if (!$groupids) {
        return [];
    }
    $fs = get_file_storage();
    $files = $fs->get_area_files(
        $modulecontext->id,
        'mod_customgroups',
        'groupimages',
        $groupids,
        'itemid, filepath, filename',
        false
    );
    $results = [];
    foreach ($files as $file) {
        if (isset($results[$file->get_itemid()])) {
            continue;
        }
        $results[$file->get_itemid()] = \core\url::make_pluginfile_url(
            $modulecontext->id,
            'mod_customgroups',
            'groupimages',
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename()
        );
    }
    return $results;
}

/**
 * Serve the requested file for the customgroups plugin.
 *
 * @param stdClass $course the course object
 * @param stdClass $cm the course module object
 * @param \core\context $context the context
 * @param string $filearea the name of the file area
 * @param array $args extra arguments (itemid, path)
 * @param bool $forcedownload whether or not force download
 * @param array $options additional options affecting the file serving
 * @return bool false if the file not found, just send the file otherwise and do not return anything
 */
function customgroups_pluginfile(
    $course,
    $cm,
    $context,
    string $filearea,
    array $args,
    bool $forcedownload,
    array $options
) {
    if ($filearea != 'groupimages') {
        return false;
    }
    require_login($course, false, $cm);

    if ($context->contextlevel != CONTEXT_MODULE) {
        return false;
    }

    [$itemid, $filename] = $args;

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'mod_customgroups', $filearea, $itemid, '/', $filename);
    send_stored_file($file, DAYMINS, 0, $forcedownload, $options);
}
