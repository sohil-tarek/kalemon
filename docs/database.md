# Kalemon — Database Schema (v1)

> Built from `docs/business.md`. This file is the source of truth for the migrations.
> Stack: **Laravel 13 · PHP 8.3+ · MySQL 8 (Laragon) · Sanctum API tokens**.

---

## 0. Decisions (answers to business.md §8)

| # | Question | Decision |
|---|---|---|
| 1 | One learners table or two? | **One `learners` table** with a nullable `institution_id`. NULL means an independent learner. Enrollments, attempts and mastery all point to `learners.id`. |
| 2 | How is content versioned? | **Whole-course versions, copied when a draft starts.** Versioned content rows carry `course_version_id`. Starting a new draft copies the published tree into the new version. Every versioned row has a stable **`uid` (ULID)** that stays the same in every version. |
| 3 | Several brands? | Keep the `brands` table. Outcome codes use the brand prefix. |
| 4 | Do lessons and elements belong to a version? | Yes. This follows from #2. |
| 5 | Element payload | A MySQL `JSON` column (`lesson_elements.data`), checked against `content_type_fields` in a validator service. |
| 6 | Scope | The platform-admin API comes first. Learner-side tables (enrollments, groups, attempts, mastery) are created now because exams and mastery depend on them. |
| 7 | Outcomes per element | Exactly one (`lesson_outcome_id`). |
| 8 | Countries and timezones | A `countries` lookup table (ISO-2 primary key). Timezone is an IANA string column. |
| + | Authentication | **One `users` table** for every login, with a `type` column. Profile and role data live in linked tables. Child learners have no login; their guardian logs in. |

### Conventions
- Primary keys are `id` bigint unsigned auto-increment. Versioned content also has a `uid` char(26) ULID. The API can expose `uid` for content and `id` for everything else.
- **Enums are `varchar(32)` columns backed by PHP enums** (`app/Enums/*`), not MySQL `ENUM`. Adding a value then doesn't need a migration.
- Every table has `created_at` and `updated_at` unless noted. `created_by` is a nullable FK to `users`.
- **Nothing published is hard-deleted.** Content uses `status = archived`. Rows that exist only in a draft and were never published may be hard-deleted. No `softDeletes` on content tables.
- **Cross-version references use `*_uid`.** Within one version they use the numeric `*_id` FK. Anything that must survive a new version (questions, exams, enrollments, mastery) points to `uid`s.
- Foreign keys default to `restrictOnDelete`. Pivot tables use `cascadeOnDelete`.

---

## 1. Lookups & identity

### `countries`
| Column | Type | Notes |
|---|---|---|
| code | char(2) **PK** | ISO 3166-1 alpha-2 |
| name_ar | varchar(100) | |
| name_en | varchar(100) | |

### `users`
Every account that can log in: platform staff, school admins, teachers, students who log in, adult learners and guardians.

| Column | Type | Notes |
|---|---|---|
| id | bigint PK | |
| type | varchar(32) | `platform`, `school`, `learner`, `guardian` |
| name | varchar(150) nullable | Guardians may have no name |
| email | varchar(190) **unique** | |
| password | varchar nullable | NULL until the invitation is accepted |
| platform_role | varchar(32) nullable | Only when type = platform: `owner`, `central_content_editor`, `technical_support`, `platform_analytics` |
| status | varchar(32) | `invited`, `active`, `suspended` |
| two_factor_secret | text nullable | Encrypted |
| two_factor_recovery_codes | text nullable | Encrypted |
| two_factor_confirmed_at | timestamp nullable | Required for school admins (rule 13) |
| locale | varchar(5) default `ar` | |
| last_active_at | timestamp nullable | |
| remember_token, timestamps | | |

Index: `(type, status)`.
Also create Laravel's standard `password_reset_tokens`, `sessions` (optional for an API), and Sanctum's `personal_access_tokens`.

---

## 2. Tenancy & organisation

### `brands`
| Column | Type | Notes |
|---|---|---|
| name | varchar(100) | *بارق* |
| code | varchar(10) unique | *B*, used as the outcome-code prefix |

### `institutions`
| Column | Type | Notes |
|---|---|---|
| name | varchar(190) | |
| country_code | char(2) FK countries | |
| timezone | varchar(64) | IANA, e.g. `Asia/Dubai` |
| status | varchar(32) | `active`, `trial`, `suspended` |
| trial_ends_at | date nullable | Set when an optional 30-day trial starts (rule 14) |
| student_seats | int unsigned | |
| teacher_seats | int unsigned | |
| contract_start | date nullable | |
| contract_end | date nullable | Check: `contract_end >= contract_start` |
| created_by | FK users nullable | |

Index: `status`, `country_code`.
Derived (not stored): used seats, group count.

### `institution_members`
School admins and teachers. Students are `learners`.

| Column | Type | Notes |
|---|---|---|
| institution_id | FK institutions | |
| user_id | FK users | |
| role | varchar(32) | `school_admin`, `teacher` |
| status | varchar(32) | `invited`, `active`, `suspended` |

Unique `(institution_id, user_id)`. Index `(institution_id, role, status)`, which supports the teacher-seat check (rule 12).

### `invitations`
| Column | Type | Notes |
|---|---|---|
| email | varchar(190) | |
| invitee_type | varchar(32) | `platform_user`, `school_admin`, `teacher`, `learner`, `guardian` |
| invitable_type / invitable_id | morphs nullable | The user, membership or learner row that the invitation activates |
| institution_id | FK nullable | |
| token_hash | char(64) unique | SHA-256 of the token. The plain token is only sent by email |
| status | varchar(32) | `pending`, `accepted`, `expired`, `revoked` |
| expires_at | timestamp | created_at + 7 days (rule 13) |
| resent_count | smallint default 0 | |
| last_sent_at | timestamp | |
| accepted_at | timestamp nullable | |
| invited_by | FK users | |

Index `(email, status)`.

---

## 3. Learners

### `learners`
| Column | Type | Notes |
|---|---|---|
| user_id | FK users nullable, unique | Set only if the learner logs in (adults, students) |
| institution_id | FK institutions nullable | **NULL = independent learner** |
| guardian_id | FK users nullable | A user with type = guardian. Required when `is_adult = false` and `institution_id` is NULL |
| name | varchar(150) | |
| birth_year | smallint nullable | |
| is_adult | bool | |
| country_code | char(2) FK nullable | |
| status | varchar(32) | `active`, `pending_invite`, `inactive`, `suspended` |
| last_active_at | timestamp nullable | |

Index `(institution_id, status)` for the student-seat check, `guardian_id`, `last_active_at`.

### `learner_groups` (`GROUPS` is reserved in MySQL 8)
| Column | Type | Notes |
|---|---|---|
| institution_id | FK | |
| course_id | FK courses | |
| name | varchar(150) | |
| teaching_mode | varchar(32) | `self_paced`, `in_class`, `hybrid` |

### `learner_group_learner` (pivot)
`learner_group_id` FK cascade, `learner_id` FK cascade. Primary key `(learner_group_id, learner_id)`.

### `learner_group_teacher` (pivot)
`learner_group_id` FK cascade, `institution_member_id` FK cascade. Primary key `(learner_group_id, institution_member_id)`.

### `enrollments`
| Column | Type | Notes |
|---|---|---|
| learner_id | FK learners | |
| course_id | FK courses | |
| current_division_uid | char(26) nullable | Points across versions by uid |
| current_unit_uid | char(26) nullable | |
| progress_percent | decimal(5,2) default 0 | |
| status | varchar(32) | `active`, `archived` |
| archived_at | timestamp nullable | Set when a course is switched off for the institution (rule 11) |

Unique `(learner_id, course_id)`.

---

## 4. Courses & versions

### `courses`
| Column | Type | Notes |
|---|---|---|
| brand_id | FK brands | |
| name | varchar(150) | |
| code | varchar(5) **unique** | *MST, K12…* |
| description | text nullable | |
| category | varchar(32) | `children_only`, `all_ages`, `adults` |
| content_language | varchar(64) | e.g. `arabic_with_learner_language_support` |
| division_type | varchar(32) | `levels`, `grades`, `stages`, `custom` |
| status | varchar(32) | `available`, `under_construction` |
| visible_to_all_schools | bool default false | Rule 9 |
| published_version_id | FK course_versions nullable | Added in a later migration (circular FK) |
| draft_version_id | FK course_versions nullable | **At most one draft and one published version** (rule 6) is enforced through these two pointers |
| created_by | FK users | |

`division_count` is derived (count of divisions in the version).

### `course_versions`
| Column | Type | Notes |
|---|---|---|
| course_id | FK courses | |
| version_number | varchar(10) | *0.1, 1.0, 1.1* |
| status | varchar(32) | `draft`, `published`, `archived` |
| based_on_version_id | FK self nullable | The version this draft was copied from |
| source | varchar(32) | `manual`, `excel_import` |
| change_summary | text nullable | |
| published_by | FK users nullable | |
| published_at | timestamp nullable | |
| created_by | FK users | |

Unique `(course_id, version_number)`. Index `(course_id, status)`.

**Publish flow** (one DB transaction): run the publish checks → set the old published version to `archived` → set the draft to `published` → update `courses.published_version_id` and clear `draft_version_id`.
**New draft flow**: copy every versioned row (divisions → units → unit_outcomes → lessons → lesson_outcomes → lesson_elements → vocabulary_items, element_vocabulary). Keep each row's `uid` and remap the numeric FKs.

### `institution_course` (pivot with data)
| Column | Type | Notes |
|---|---|---|
| institution_id | FK cascade | |
| course_id | FK | |
| is_enabled | bool | |
| enabled_at | timestamp nullable | |
| disabled_at | timestamp nullable | Turning a course off archives its enrollments; nothing is deleted |
| enabled_by | FK users nullable | |

Primary key `(institution_id, course_id)`.

### `axes` (per course, **not versioned**)
| Column | Type | Notes |
|---|---|---|
| course_id | FK | |
| code | char(1) | *L, P, R, W, I, T* |
| name | varchar(100) | |
| color | varchar(9) | Hex |
| sort_order | smallint | |
| status | varchar(32) | `active`, `archived`. An axis that is in use can only be archived (rule 5) |

Unique `(course_id, code)`.

---

## 5. Versioned content tree

Every table here has: `course_version_id` FK (cascade on delete of a **draft** version only — enforced in code), `uid` char(26), **unique `(course_version_id, uid)`**, and `status`.
`status`: `draft`, `published`, `archived`.
`change_state`: `unchanged`, `added`, `modified`. It is set while editing a draft and drives the *"معدّل في 1.1"* badge.

### `divisions`
| Column | Type | Notes |
|---|---|---|
| course_version_id, uid, status | | |
| code | varchar(20) | *L1, KG1, G5* |
| name | varchar(150) | |
| sort_order | smallint | |
| is_visible_to_students | bool default false | Applies to all schools (rule 9) |

Unique `(course_version_id, code)`.

### `units`
| Column | Type | Notes |
|---|---|---|
| course_version_id, uid, status, change_state | | |
| division_id | FK divisions | |
| code | varchar(20) | *L1-01* |
| title | varchar(190) | |
| dominant_axis_id | FK axes nullable | |
| sort_order | smallint | |
| introduced_in_version_id | FK course_versions | |

Unique `(course_version_id, code)`. Index `(division_id, sort_order)`.

### `unit_outcomes`
| Column | Type | Notes |
|---|---|---|
| course_version_id, uid, status | | |
| unit_id | FK units | |
| axis_id | FK axes | |
| code | varchar(40) | *B-L1-01.L* (brand-division-unit.axis) |
| text | text | |

**Unique `(unit_id, axis_id)`** (rule 2). Unique `(course_version_id, code)`.
A **gap** is a unit outcome with no lesson outcome feeding it (rule 3). It is computed with a `NOT EXISTS` query and is never stored.

### `lessons`
| Column | Type | Notes |
|---|---|---|
| course_version_id, uid, status, change_state | | |
| unit_id | FK units | |
| code | varchar(30) | |
| title | varchar(190) | |
| function | varchar(32) | `core`, `enrichment` |
| sort_order | smallint | |

Index `(unit_id, sort_order)`.

### `lesson_outcomes`
| Column | Type | Notes |
|---|---|---|
| course_version_id, uid, status | | |
| lesson_id | FK lessons | |
| unit_outcome_id | FK unit_outcomes | "Feeds". The axis is read through this outcome |
| number | smallint | ①, ② … |
| text | text | |

Unique `(lesson_id, number)`.

### `lesson_elements`
| Column | Type | Notes |
|---|---|---|
| course_version_id, uid, status | | |
| lesson_id | FK lessons | |
| content_type_id | FK content_types | |
| lesson_outcome_id | FK lesson_outcomes nullable | Nullable while editing a draft. **Required before publishing** (rule 7) |
| title | varchar(190) | |
| phase | varchar(32) | `warm_up`, `presentation`, `practice`, `application`, `closure` |
| sort_order | smallint | |
| data | JSON | Values keyed by `content_type_fields.field_key` |
| exam_id | FK exams nullable | For the quiz element *اختبر نفسك* |

Index `(lesson_id, phase, sort_order)`.

### `vocabulary_items`
| Column | Type | Notes |
|---|---|---|
| course_version_id, uid, status | | |
| division_id | FK divisions | |
| word | varchar(100) | |
| word_vocalized | varchar(150) | |
| image_media_id | FK media_assets nullable | |
| audio_media_id | FK media_assets nullable | |
| has_human_audio | bool default false | A blocking publish check (rule 7) |

### `element_vocabulary` (pivot)
`lesson_element_id` FK cascade, `vocabulary_item_id` FK cascade, `sort_order`. Primary key on the two FKs.

---

## 6. Content types & media

### `content_types`
| Column | Type | Notes |
|---|---|---|
| name | varchar(100) | |
| symbol | varchar(2) unique | ف، م، ن … |
| is_core | bool | Core types can't be removed (rule 17) |
| status | varchar(32) | `active`, `archived` |
| created_by | FK users nullable | |

### `content_type_fields`
| Column | Type | Notes |
|---|---|---|
| content_type_id | FK cascade | |
| field_key | varchar(50) | Machine key used in `lesson_elements.data` (`KEY` is reserved in MySQL) |
| name | varchar(100) | Arabic label |
| data_kind | varchar(32) | `url`, `text`, `rich_text`, `image`, `image_text`, `audio_file`, `transcript_file`, `duration`, `bank_items`, `number`, `language_list` |
| is_required | bool | Rule 8 |
| sort_order | smallint | |

Unique `(content_type_id, field_key)`.

### `content_type_course` (pivot)
`content_type_id`, `course_id`. Primary key on both.

### `content_type_proposals`
| Column | Type | Notes |
|---|---|---|
| proposed_by | FK users | |
| name | varchar(100) | |
| description | text | |
| status | varchar(32) | `pending`, `approved`, `rejected` |
| review_note | text nullable | |
| reviewed_by | FK users nullable | |
| reviewed_at | timestamp nullable | |
| content_type_id | FK nullable | The type created when the proposal is approved |

### `media_assets`
| Column | Type | Notes |
|---|---|---|
| kind | varchar(32) | `image`, `audio`, `video`, `transcript`, `xlsx` |
| disk | varchar(32) nullable | Laravel filesystem disk |
| path | varchar(255) nullable | |
| external_url | varchar(500) nullable | YouTube / Vimeo links |
| external_provider | varchar(32) nullable | `youtube`, `vimeo` |
| mime_type | varchar(100) nullable | |
| size_bytes | bigint unsigned nullable | |
| duration_seconds | int unsigned nullable | |
| original_name | varchar(255) nullable | |
| uploaded_by | FK users | |

---

## 7. Assessment (version-independent)

### `questions`
| Column | Type | Notes |
|---|---|---|
| course_id | FK courses | |
| lesson_outcome_uid | char(26) | Links to the outcome in every version |
| unit_outcome_uid | char(26) | Copied from the lesson outcome, so auto exams can count questions per outcome quickly |
| axis_id | FK axes | Copied from the unit outcome, for filters |
| type | varchar(32) | `multiple_choice`, `audio_discrimination`, `true_false`, `ordering`, `matching`, `voice_recording` |
| mark | smallint unsigned default 1 | What the question is worth in an exam (1–100) |
| prompt | text | |
| prompt_audio_media_id | FK media_assets nullable | |
| status | varchar(32) | `draft`, `published`, `archived` |
| created_by | FK users | |

Index `(course_id, unit_outcome_uid, status)` for bank readiness (rule 15), and `lesson_outcome_uid`.

### `question_options`
| Column | Type | Notes |
|---|---|---|
| question_id | FK cascade | |
| text | varchar(500) nullable | |
| media_id | FK media_assets nullable | |
| is_correct | bool default false | |
| correct_position | smallint nullable | For `ordering` questions |
| match_key | varchar(20) nullable | For `matching` questions |
| sort_order | smallint | |

### `exams`
| Column | Type | Notes |
|---|---|---|
| course_id | FK | |
| title | varchar(190) | |
| scope | varchar(32) | `lesson`, `unit`, `division` |
| division_uid / unit_uid / lesson_uid | char(26) nullable | Filled to match the scope |
| selection_method | varchar(32) | `auto_by_outcomes`, `manual` |
| pass_threshold | tinyint unsigned | Percent |
| max_attempts | tinyint unsigned | |
| time_limit_minutes | smallint unsigned nullable | NULL = no timer |
| shuffle_questions | bool | |
| counts_toward_mastery | bool | |
| status | varchar(32) | `draft`, `published`, `archived` |
| duplicated_from_id | FK self nullable | |
| created_by | FK users | |

### `exam_outcome_quotas` (auto mode)
`exam_id` FK cascade, `unit_outcome_uid` char(26), `question_count` smallint. Unique `(exam_id, unit_outcome_uid)`.

### `exam_questions` (manual mode)
`exam_id` FK cascade, `question_id` FK, `sort_order`. Primary key `(exam_id, question_id)`.

### `exam_attempts`
| Column | Type | Notes |
|---|---|---|
| exam_id | FK | |
| learner_id | FK learners | |
| course_version_id | FK | The version the learner saw |
| attempt_no | tinyint unsigned | |
| score | decimal(5,2) nullable | |
| passed | bool nullable | |
| started_at | timestamp | |
| submitted_at | timestamp nullable | |

Unique `(exam_id, learner_id, attempt_no)`.

### `attempt_answers`
`exam_attempt_id` FK cascade, `question_id` FK, `sort_order`, `answer` JSON nullable, `is_correct` bool nullable, `answered_at`.
Unique `(exam_attempt_id, question_id)`.

### `outcome_mastery`
`learner_id` FK, `unit_outcome_uid` char(26), `mastery_level` decimal(5,2), `updated_at`. Written by `SkillMastery` after every exam, lesson quiz and teacher grade; `php artisan mastery:recalculate` works it all out again.
Unique `(learner_id, unit_outcome_uid)`.

---

## 8. Operations

### `school_requests`
| Column | Type | Notes |
|---|---|---|
| institution_id | FK | |
| submitted_by | FK users | |
| type | varchar(32) | `content_report`, `seats`, `support` |
| title | varchar(190) | |
| details | text | |
| related_lesson_uid | char(26) nullable | |
| related_element_uid | char(26) nullable | |
| requested_value | JSON nullable | e.g. `{"teacher_seats":{"from":10,"to":12}}` |
| status | varchar(32) | `open`, `done`, `rejected` |
| resolution_note | text nullable | |
| handled_by | FK users nullable | |
| handled_at | timestamp nullable | |

Index `(status, type)`.

### `support_tickets`
Holds both support tickets and access to student data (rule 18).

| Column | Type | Notes |
|---|---|---|
| ticket_no | int unsigned unique | *#482* |
| institution_id | FK nullable | |
| learner_id | FK learners nullable | The student whose data may be opened |
| school_request_id | FK nullable | |
| opened_by | FK users | |
| assigned_to | FK users nullable | A technical_support user |
| reason | text | |
| status | varchar(32) | `open`, `closed` |
| opened_at | timestamp | |
| closed_at | timestamp nullable | |

A Policy only allows `technical_support` to read a learner's data while an **open** ticket for that learner is assigned to them. Every such read writes an audit row with `category = access`.

### `excel_imports`
| Column | Type | Notes |
|---|---|---|
| goal | varchar(32) | `create_course`, `update_course` |
| course_id | FK nullable | Required when goal = update |
| file_media_id | FK media_assets | .xlsx, at most 10 MB |
| status | varchar(32) | `uploaded`, `validated`, `failed_validation`, `imported` |
| validation_report | JSON nullable | Errors and warnings, grouped by sheet and row |
| resulting_version_id | FK course_versions nullable, unique | Always a **new draft** (rule 20) |
| uploaded_by | FK users | |

### `audit_logs` — append-only
| Column | Type | Notes |
|---|---|---|
| id | bigint PK | |
| occurred_at | timestamp(3) | No `updated_at` |
| actor_id | FK users nullable | NULL means the system did it |
| action | varchar(64) | A machine key, e.g. `institution.created`, `lesson.published` |
| category | varchar(32) | `content`, `institutions`, `access`, `team` |
| target_type / target_id | morphs nullable | |
| target_label | varchar(255) | *المستويات › L1 › صوت الباء* |
| metadata | JSON nullable | Before/after values, ticket number |
| ip_address | varchar(45) nullable | |

Index `(category, occurred_at)`, `(actor_id, occurred_at)`, `(target_type, target_id)`.
The model throws an error on update or delete (rule 19). Production can also add a MySQL trigger that blocks UPDATE and DELETE.

### `notifications`
Use Laravel's built-in table (`php artisan make:notifications-table`): uuid, type, notifiable morph, data JSON, read_at.

---

## 9. Migration order

1. countries, users, password_reset_tokens, personal_access_tokens

> Actual files: `database/migrations/0001_01_01_000000_create_users_table.php` + `2026_12_04_000100` … `000900` (one file per module, in this order).
2. brands, institutions, institution_members, invitations
3. courses (without the version pointers), course_versions, then a migration that adds `courses.published_version_id` / `draft_version_id`
4. axes, institution_course
5. media_assets, content_types, content_type_fields, content_type_course, content_type_proposals
6. divisions, units, unit_outcomes, lessons, lesson_outcomes, vocabulary_items
7. questions, question_options, exams, exam_outcome_quotas, exam_questions
8. lesson_elements (it depends on exams), element_vocabulary
9. learners, learner_groups, learner_group_learner, learner_group_teacher, enrollments
10. exam_attempts, attempt_answers, outcome_mastery
11. school_requests, support_tickets, excel_imports, audit_logs, notifications

---

## 10. Where the business rules are enforced

| Rule | Where |
|---|---|
| 2 One outcome per axis per unit | Unique index `unit_outcomes(unit_id, axis_id)` |
| 3 Outcome gaps | Query scope `UnitOutcome::gaps()` (warning only) |
| 4, 5 No hard deletes | `status = archived` + a `PreventsDeletingPublished` trait |
| 6 Versioning | `CourseVersionService::startDraft()`, `publish()` |
| 7, 8 Publish checks | `LessonPublishChecker`, which returns blocking errors and warnings |
| 9 Visibility | `courses.visible_to_all_schools` + `divisions.is_visible_to_students` only |
| 11 Turning a course off | `InstitutionCourseService::disable()`, which archives the enrollments |
| 12 Seats | `SeatGuard`, checked inside the transaction that adds a learner or teacher |
| 13 Invitations / 2FA | `invitations.expires_at` + middleware `EnsureTwoFactorForSchoolAdmins` |
| 15 Bank readiness | `ExamReadinessService`: compares the published question count per outcome with quota × max_attempts |
| 17 Core content types | `is_core` + a Policy |
| 18 Student-data privacy | `LearnerPolicy` + `support_tickets` + an `access` audit row |
| 19 Immutable audit log | Model guard (+ optional DB trigger) |
| 20 Excel import | `ExcelImportService`, which always creates a new draft version and never deletes rows |
