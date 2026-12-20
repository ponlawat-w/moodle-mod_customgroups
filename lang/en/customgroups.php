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
 * Plugin strings are defined here.
 *
 * @package     mod_customgroups
 * @category    string
 * @copyright   2023 Ponlawat Weerapanpisit <ponlawat_w@outlook.co.th>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['activeuntil'] = 'Active until';
$string['activeuntil_help'] = 'If enabled, the ability to create or join groups will be deactived after a specfic time.';
$string['admin_defaultmaxmembers'] = 'Default maximum members per group';
$string['admin_defaultmaxmembers_description'] = 'This will be default settings for new module instances and can be overwritten in each module settings. 0 to be unlimited.';
$string['admin_defaultmaxmemberspercountry'] = 'Defaul maximum members per country per group';
$string['admin_defaultmaxmemberspercountry_description'] = 'This will be default settings for new module instances and can be overwritten in each module settings. 0 to be unlimited.';
$string['admin_defaultminmembers'] = 'Default minimum members per group';
$string['admin_defaultminmembers_description'] = 'This will be default settings for new module instances and can be overwritten in each module settings. 0 to be unlimited.';
$string['applied'] = 'Groups in this activity have been applied to the course.';
$string['applyfailed'] = 'Applying groups did not finish, so nothing was changed. Please try again, or contact your administrator if it keeps happening.';
$string['applygroups'] = 'Apply groups to course';
$string['applyinggroupssummary'] = '{$a->groups} group(s) with total {$a->members} member(s) will be applied to this course.';
$string['cannotcreategroup'] = 'Cannot create group';
$string['cannoteditgroup'] = 'Cannot edit group';
$string['cannotjoin_groupreachedmaxmembers'] = 'You cannot join this group because it already has members reaching the maximum of {$a}.';
$string['cannotjoin_groupreachedmaxmemberspercountry'] = 'You cannot join this group because it already has members from your country ({$a->country}) reaching the maximum of {$a->maxmembers}.';
$string['cannotjoingroup'] = 'Cannot join group.';
$string['confirm_applygroups'] = 'Are you sure you want to apply groups to course? The activity module will be deactivated after applying.';
$string['confirm_removegroup'] = 'Are you sure you want to remove group {$a}?';
$string['confirmation'] = 'Confirmation';
$string['createdgroup'] = 'Created Group';
$string['creategroup'] = 'Create a new group';
$string['customgroups:addinstance'] = 'Add a Module Instance';
$string['customgroups:applygroups'] = 'Apply Groups to Course';
$string['customgroups:creategroup'] = 'Create a New Group';
$string['customgroups:joingroup'] = 'Join a Group';
$string['customgroups:view'] = 'View Module Instance';
$string['defaultgrouping'] = 'Default Grouping';
$string['defaultgrouping_help'] = 'After applying students\' created groups to the course, all the groups will be in the selected grouping.';
$string['defaultgroupingnotfound'] = 'Unable to apply groups because the grouping selected in the module settings is not valid. Please select a valid grouping in the module settings.';
$string['deletegroup'] = 'Delete group';
$string['deletemodule'] = 'Delete Module';
$string['detail_fromcountry'] = '{$a->count} from {$a->country}';
$string['detail_member'] = '{$a} member';
$string['detail_members'] = '{$a} members';
$string['detail_needed'] = '{$a} needed';
$string['editgroup'] = 'Edit group';
$string['error_maxmemberslessthanmaxmemberspercountry'] = 'The maximum number of members must be greater than per country.';
$string['error_maxmemberslessthanminmembers'] = 'The maximum number of members must be greater than the minimum number.';
$string['eventgroupcreated'] = 'Custom group created';
$string['eventgroupdeleted'] = 'Custom group deleted';
$string['eventgroupjoined'] = 'Custom group joined';
$string['eventgroupleft'] = 'Custom group left';
$string['eventgroupsapplied'] = 'Custom groups applied';
$string['eventgroupupdated'] = 'Custom group updated';
$string['filter_alreadyjoined'] = 'You have already joined a group';
$string['filter_joinable'] = 'Joinable';
$string['filter_joiningdisabled'] = 'Joining groups is disabled';
$string['filter_minmembersnotmet'] = 'Minimum members not met';
$string['filter_nominmembers'] = 'No minimum members set';
$string['filter_search'] = 'Search by group name or description';
$string['groupconditions'] = 'Group Conditions';
$string['groupimage'] = 'Group Image';
$string['groupname'] = 'Group Name';
$string['groupnotfound'] = 'Group not found';
$string['inactive'] = 'This activity is no longer active.';
$string['inaplicablegroupssummary'] = '{$a->groups} group(s) with total {$a->members} member(s) cannot be applied to this course due to module conditions.';
$string['instancebusy'] = 'Request failed. Please try again shortly.';
$string['invalidaction'] = 'Invalid action.';
$string['invalidmethod'] = 'Invalid method';
$string['invalidparameters'] = 'Invalid parameters';
$string['join'] = 'Join this group';
$string['joined'] = 'You are member of this group.';
$string['joinedgroup'] = 'Joined Group';
$string['leave'] = 'Leave this group';
$string['linkcopied'] = 'Group link copied to clipboard';
$string['maxmembers'] = 'Maximum members';
$string['maxmembers_help'] = 'Maximum number of members per group, 0 for unlimited. Students will not be able to join groups that reached the maximum capacity.';
$string['maxmemberspercountry'] = 'Maximum members per country';
$string['maxmemberspercountry_help'] = 'Maximum number of members for each country in a group, 0 for unlimited. Students will not be able to join groups having the number of members from the same country reaching the maximum capacoty.';
$string['members'] = 'Joined Members';
$string['membersbycountry'] = 'Members by Country';
$string['minmembers'] = 'Minimum members';
$string['minmembers_help'] = 'Minimum number of members per group, 0 for unlimited. Groups that are not satisfied with this condition will not be created when module is applied to course.';
$string['minmembersnotsatisfied'] = 'This group needs to have at least {$a} members to be valid.';
$string['modulealreadyapplied'] = 'Module is already applied to course.';
$string['moduleinstancenotfound'] = 'Module instance not found';
$string['modulename'] = 'Students\' Custom Groups Module';
$string['modulenameplural'] = 'Students\' Custom Groups Modules';
$string['modulenotactive'] = 'Module is not active';
$string['nocountry'] = 'No country';
$string['nogrouping'] = 'No grouping';
$string['nogroupsmatch'] = 'No groups match your filters.';
$string['nogroupsyet'] = 'No groups have been created yet.';
$string['nopermissiontocreategroup'] = 'User does not have permission to create group or there is already a group created by this user in the module.';
$string['notenrolledmemberssummary'] = '{$a} of these member(s) will be skipped because they are not enrolled in this course.';
$string['notownercannotcreate'] = 'Cannot edit group because user is not group owner.';
$string['openforcreatingorjoining'] = 'Open for creating or joining groups';
$string['openforcreatingorjoining_help'] = 'If checked, students can create a new groups or join existing groups.';
$string['owner'] = 'Owner';
$string['pluginadministration'] = 'Students\' Custom Groups Module Administration';
$string['pluginname'] = 'Custom Groups by Students';
$string['privacy:metadata:customgroups_groups'] = 'Groups created by students.';
$string['privacy:metadata:customgroups_groups:course'] = 'Course that contains the group.';
$string['privacy:metadata:customgroups_groups:description'] = 'Group description.';
$string['privacy:metadata:customgroups_groups:module'] = 'Course module that contains the group.';
$string['privacy:metadata:customgroups_groups:name'] = 'Group name.';
$string['privacy:metadata:customgroups_groups:userid'] = 'ID of the user who created the group.';
$string['privacy:metadata:customgroups_joins'] = 'Group joining information.';
$string['privacy:metadata:customgroups_joins:groupid'] = 'Joined group ID.';
$string['privacy:metadata:customgroups_joins:userid'] = 'ID of the user who joined the group.';
$string['sharegroup'] = 'Share this group';
$string['status_available'] = 'Available';
$string['status_full'] = 'Full';
$string['status_joined'] = 'Joined';
$string['status_remaining'] = '{$a} remaining';
$string['timelinesettings'] = 'Timeline Settings';
$string['viewgroups'] = 'View Groups';
