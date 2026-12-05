<?php

/*
| One readable sentence per audit action key, used by the audit-log screen and CSV export.
| :actor is the person who acted, :target is the row's target_label.
*/
return [
    'invitation.accepted' => ':actor accepted the invitation',
    'user.two_factor_enabled' => ':actor turned on two-factor authentication',
    'user.two_factor_disabled' => ':actor turned off two-factor authentication',
    'team.member_invited' => ':actor invited :target to the platform team',
    'team.member_updated' => ':actor updated :target',
    'team.member_role_changed' => ':actor changed the role of :target',
    'team.member_suspended' => ':actor suspended :target',
    'team.member_activated' => ':actor reactivated :target',
    'team.invitation_resent' => ':actor resent the invitation to :target',
    'institution.created' => ':actor created the institution :target',
    'institution.updated' => ':actor updated :target',
    'institution.suspended' => ':actor suspended :target',
    'institution.activated' => ':actor reactivated :target',
    'institution.course_enabled' => ':actor switched on a course: :target',
    'institution.course_disabled' => ':actor switched off a course: :target',
    'institution.admin_invited' => ':actor invited a school admin for :target',
    'institution.admin_invitation_resent' => ':actor resent a school-admin invitation for :target',
    'learner.created' => ':actor added the learner :target',
    'learner.updated' => ':actor updated :target',
    'learner.suspended' => ':actor suspended :target',
    'learner.activated' => ':actor reactivated :target',
    'learner.invitation_resent' => ':actor resent the invitation of :target',
    'learner.enrolled' => ':actor enrolled :target',
    'learner.unenrolled' => ':actor unenrolled :target',
    'learner.data_exported' => ':actor exported the data of :target',
    'course.created' => ':actor created the course :target',
    'course.updated' => ':actor updated the course :target',
    'course.visibility_changed' => ':actor changed the visibility of :target',
    'axis.created' => ':actor added the axis :target',
    'axis.updated' => ':actor updated the axis :target',
    'axis.archived' => ':actor archived the axis :target',
    'axis.restored' => ':actor restored the axis :target',
    'axis.deleted' => ':actor deleted the axis :target',
    'version.draft_started' => ':actor started the draft :target',
    'version.published' => ':actor published :target',
    'version.draft_discarded' => ':actor discarded the draft :target',
];
