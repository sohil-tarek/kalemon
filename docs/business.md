# Kalemon (كَلِمُن) — Business Requirements for Database Design

> Source: review of the "كَلِمُن — لوحة تحكم المنصة" platform-admin prototype (all 24 screens).
> Purpose: describe the business domain, entities, attributes, relationships and rules so it can be turned into an ERD / database schema.
> Sample values in *italics* come straight from the prototype.

---

## 1. Product overview

Kalemon is a multi-tenant **Arabic-learning platform**. A central **platform team** builds courses once (under a brand, *"بارق / Bariq"*) and shares them with:

1. **Institutions (schools)**: these buy seats under a contract and switch courses on or off.
2. **Independent learners**: they sign up directly with the platform. A child has a guardian account. An adult has their own account.

The content model is fixed for every course:

```
Course → Division (level / grade / stage) → Unit → Lesson → Element
                                             │        │
                                     Unit Outcomes ← Lesson Outcomes  (each outcome belongs to one Axis)
```

Questions live in a **Question Bank** tied to lesson outcomes. **Exams** pull questions from the bank. Every change is written to an **Audit Log**.

### Screens reviewed
| Area | Screens |
|---|---|
| Platform | Home dashboard, Institutions (list + profile), New Institution wizard (5 steps), Independent Learners (list + profile + new) |
| Content | Courses (cards), New Course wizard (4 steps), Course page (versions, divisions, units), Course Axes, Unit page, Unit Learning Outcomes, Lesson Editor, Add Element modal (2 steps), Content Library, Question Bank + New Question, Exams list, Exam Builder, Content Types, Excel Course Import (4 steps) |
| Operations | School Requests |
| Admin | Platform Team, Audit Log, Login |
| Shared | Top bar (global search, notifications, user menu, logout), Sidebar |

---

## 2. Actors & roles

### 2.1 Platform team (`platform_users`)
| Role (AR) | Role key | Capabilities |
|---|---|---|
| مالكة المنصة | `owner` | Everything: institutions, courses, visibility, team, approving content types |
| محرر/محررة محتوى مركزي | `central_content_editor` | Build and edit courses, units, lessons, elements and questions. Upload Excel. Propose new content types |
| دعم فني | `technical_support` | Handle school requests, reset passwords. **Can see an individual student's data only through an open ticket** |
| إحصاءات المنصة | `platform_analytics` | Read-only statistics |

- Attributes: name, email (*@kalemon.app*), role, status (`active` / `suspended`), last_active_at.
- The owner invites members (*"دعوة عضو"*) and can suspend them (*"إيقاف"*).
- Platform roles are separate from school roles.

### 2.2 School-side users (managed by schools, referenced here)
- **School admin / principal (مدير المدرسة)**: the first one is created in the institution wizard. They get an invitation link valid for **7 days** and must turn on **2FA** at first login.
- **Teachers**: limited by teacher seats.
- **Students**: limited by student seats. They belong to **groups (المجموعات)**.
- The school sets the teaching mode per group: self-paced, in-class or hybrid (ذاتي / داخل الفصل / هجين).

### 2.3 Independent learners & guardians
- A learner belongs directly to the platform, with no school.
- A child learner is linked to a **guardian email** (*"1,104 أطفال بحساب ولي أمر"*).
- An adult learner has no guardian (*"بالغة"*).

---

## 3. Entities & attributes

> Types are suggestions. PK = `id` (UUID or bigint) unless stated. Every table also has `created_at`, `updated_at` and `created_by` where relevant.

### 3.1 Tenancy & organisation

#### `brands`
| Field | Type | Notes |
|---|---|---|
| name | varchar | *بارق* (courses are shown "تحت علامة بارق") |
| code | varchar | |

#### `institutions` (المؤسسات)
| Field | Type | Notes |
|---|---|---|
| name | varchar, required | *المدرسة الدولية* |
| country | varchar / FK countries | *الإمارات، ماليزيا، إندونيسيا* |
| timezone | varchar | *Asia/Dubai (UTC+4)* |
| status | enum | `active` (نشطة), `trial` (تجريبية), `suspended` (معلّقة) |
| trial_days / trial_ends_at | int / date | *"تجريبية · 30 يومًا"*. Optional 30-day trial before the contract starts |
| student_seats | int | *320* |
| teacher_seats | int | *20* |
| contract_start | date | *1 يناير 2027* |
| contract_end | date | *31 ديسمبر 2027* |

Derived values (not stored): used student seats (*286/320*), used teacher seats (*14/20*), group count (*12*).
Payment is **not** handled in Kalemon (*"الدفع لا يتم عبر كَلِمُن حاليًا"*).

#### `institution_courses` (the courses switched on for each institution) — M:N
| Field | Type | Notes |
|---|---|---|
| institution_id | FK | |
| course_id | FK | |
| is_enabled | bool | |
| enabled_at / disabled_at | timestamp | Turning off a course **archives** its students' progress. Nothing is deleted |

#### `institution_users` (school admins / teachers / students)
| Field | Type | Notes |
|---|---|---|
| institution_id | FK | |
| name, email | | |
| role | enum | `school_admin`, `teacher`, `student` |
| status | enum | `invited`, `active`, `suspended` |
| two_factor_enabled | bool | Required for admins |

#### `groups` (المجموعات)
| Field | Type | Notes |
|---|---|---|
| institution_id | FK | |
| name | | e.g. *الصف الرابع (أ)* |
| course_id | FK | |
| teaching_mode | enum | `self_paced`, `in_class`, `hybrid` |

`group_members` (group_id, institution_user_id) and `group_teachers` are M:N.

#### `invitations`
| Field | Type | Notes |
|---|---|---|
| email | | |
| invitee_type | enum | `platform_user`, `school_admin`, `independent_learner` / guardian |
| target_id | FK (polymorphic) | |
| token | | |
| expires_at | timestamp | created_at + 7 days |
| status | enum | `pending`, `accepted`, `expired`, `revoked` |
| resent_count | int | *"إعادة إرسال الدعوة"* |

### 3.2 Independent learners

#### `guardians`
| Field | Type |
|---|---|
| email (unique) | varchar |
| name | varchar (optional) |

#### `independent_learners` (المتعلمون المستقلون)
| Field | Type | Notes |
|---|---|---|
| name | required | *لينا حدّاد* |
| birth_year / age | int | *9 سنوات*. Null or "adult" means *بالغة* |
| is_adult | bool | |
| country | | *كندا، ألمانيا…* |
| guardian_id | FK nullable | Required when the learner is a minor |
| email | nullable | Used by adults |
| status | enum | `active` (نشط), `pending_invite` (لم يقبل الدعوة), `inactive` |
| last_active_at | timestamp | Used for the "active this month" count (*982*) |

#### `learner_enrollments` — M:N learner ↔ course
| Field | Type | Notes |
|---|---|---|
| learner_id | FK | Independent learner or school student (polymorphic, or two tables) |
| course_id | FK | The platform admin picks the courses when creating the account |
| current_division_id / current_unit_id | FK | *"L1 · الوحدة 4"، "الصف 3"* |
| progress_percent | decimal | |
| status | enum | `active`, `archived` |

Profile actions: resend invitation, export the learner's data (*تصدير بياناته*), which is a GDPR-style data export.

### 3.3 Course structure

#### `courses` (الكورسات)
| Field | Type | Notes |
|---|---|---|
| brand_id | FK | |
| name | required | *المستويات، K-12، نور، منابت* |
| code | varchar(5), unique | *MST, K12, NUR, MNB, HKY* |
| description | text | Short text shown to institutions |
| category | enum | e.g. `children_only` (أطفال فقط), `all_ages`, `adults` |
| content_language | enum | e.g. `arabic_with_learner_language_support` |
| division_type | enum | `levels` (مستويات L1–L6), `grades` (صفوف K1–G12), `stages` (مراحل), `custom` |
| division_count | int | *6, 14, 4* |
| status | enum | `available` (متاح), `under_construction` (قيد البناء) |
| visible_to_all_schools | bool | The *"ظاهر لكل المدارس"* toggle |
| current_published_version_id | FK course_versions | |

#### `course_versions` (النسخ)
| Field | Type | Notes |
|---|---|---|
| course_id | FK | |
| version_number | varchar | *0.9, 1.0, 1.1* |
| status | enum | `draft` (مسودة), `published` (منشور), `archived` (مؤرشف) |
| change_summary | text | *"تعديل 3 وحدات"* |
| published_by / published_at | FK / timestamp | |
| source | enum | `manual`, `excel_import` |

Only one draft and one published version can exist per course at a time. The UI supports "compare versions" and "publish version 1.1".

#### `axes` (المحاور)
| Field | Type | Notes |
|---|---|---|
| course_id | FK | Axes are defined once per course |
| code | char(1) | *L, P, R, W, I, T* |
| name | | الاستماع، النطق، القراءة، الكتابة، التفاعل، التذوّق |
| color | | |
| status | enum | `active`, `archived` |
| sort_order | int | |

Each axis becomes one row in the student report.

#### `divisions` (الأقسام: levels / grades / stages)
| Field | Type | Notes |
|---|---|---|
| course_id | FK | |
| code | varchar | *L1, KG1, G5, المرحلة 1* |
| name | | *المستوى الأول* |
| sort_order | int | |
| is_visible_to_students | bool | The per-division visibility chips (*"ظاهر 4 من 6"*). They apply to all schools |

#### `units` (الوحدات)
| Field | Type | Notes |
|---|---|---|
| division_id | FK | |
| code | varchar | *L1-01* |
| title | | *أصواتٌ وحروف* |
| dominant_axis_id | FK axes | *المحور الغالب: النطق* |
| sort_order | int | |
| status | enum | `draft`, `published`, `modified_in_draft` (*معدّل في 1.1*) |
| introduced_in_version_id | FK | |

#### `unit_outcomes` (نواتج تعلّم الوحدة)
| Field | Type | Notes |
|---|---|---|
| unit_id | FK | |
| axis_id | FK | |
| code | varchar, unique | *B-L1-01.L* = brand-division-unit.axis |
| text | text | |
| status | enum | `active`, `archived` |

**Unique (unit_id, axis_id)**: each unit has at most one outcome per axis, and every axis is optional.

#### `lessons` (الدروس)
| Field | Type | Notes |
|---|---|---|
| unit_id | FK | |
| code | varchar | |
| number / sort_order | int | |
| title | | *صَوْتُ «م»* |
| function | enum | `core` (أساسي), `enrichment` (توسيعي) |
| status | enum | `draft`, `published` (autosaved, *"حُفظ قبل ثوانٍ"*) |

#### `lesson_outcomes` (نواتج الدرس)
| Field | Type | Notes |
|---|---|---|
| lesson_id | FK | |
| number | int | ①, ② … |
| text | text | |
| unit_outcome_id | FK | **Feeds** a unit outcome. The axis comes from that unit outcome |

### 3.4 Content

#### `content_types` (أنواع المحتوى)
| Field | Type | Notes |
|---|---|---|
| name | | فيديو، مفردات، نمط لغوي، تدريب، تحدّث، اختبار، قصة مصوّرة |
| symbol | char(1) | ف، م، ن، ت، ح، خ، ق |
| is_core | bool | The 6 core types are fixed. Custom types are added by the owner |
| created_by | FK | *"أضافته سارة"* |

#### `content_type_fields`
| Field | Type | Notes |
|---|---|---|
| content_type_id | FK | |
| name | | *الصفحات، التسجيل الصوتي، أسئلة الفهم* |
| data_kind | enum | `url`, `text`, `rich_text`, `image`, `image_text`, `audio_file`, `transcript_file`, `duration`, `bank_items`, `number`, `language_list` |
| is_required | bool | مطلوب / اختياري |
| sort_order | int | |

#### `content_type_courses`: which content types each course may use (M:N)
Set in New Course step 4 and in the type editor's *"متاح في"* field.

#### `content_type_proposals`
| Field | Type | Notes |
|---|---|---|
| proposed_by | FK platform_users | *منى، محررة مركزية* |
| name, description | | *بطاقات تكرار* |
| status | enum | `pending`, `approved`, `rejected` |
| review_note | text | *"رفض بملاحظة"* |
| reviewed_by / reviewed_at | | |

#### `lesson_elements` (عناصر الدرس / Content Library)
| Field | Type | Notes |
|---|---|---|
| lesson_id | FK | |
| content_type_id | FK | |
| lesson_outcome_id | FK | **Every element must be linked to an outcome** (this is a publish check) |
| title | | The title the student sees |
| phase | enum | `warm_up` (تمهيد), `presentation` (عرض), `practice` (تدريب), `application` (تطبيق), `closure` (ختام) |
| sort_order | int | Can be reordered by drag and drop |
| status | enum | `draft`, `published` |
| data | JSONB | Field values that match `content_type_fields` (video URL, transcript file, support languages *en, ms, id*…) |
| exam_id | FK nullable | Used by the quiz-type element *"اختبر نفسك"* |

> You can also normalise `data` into `element_field_values (element_id, field_id, value, media_id)`.

#### `media_assets`
file URL, type (image / audio / video / transcript / xlsx), size, uploaded_by. Videos come from YouTube or Vimeo links.

#### `vocabulary_items` (the level vocabulary list, *"المفردات من قائمة المستوى"*)
| Field | Notes |
|---|---|
| division_id | FK |
| word, word_vocalized (التشكيل) | |
| image_media_id, audio_media_id | |
| has_human_audio | bool. Publish check: *"صوت بشري لكل مفردة"* |

`element_vocabulary` is the M:N link between vocabulary elements and vocabulary items.

### 3.5 Assessment

#### `questions` (بنك الأسئلة)
| Field | Type | Notes |
|---|---|---|
| lesson_outcome_id | FK | Ties the question to course, division, unit, lesson and axis |
| type | enum | `multiple_choice` (اختيار من متعدد), `audio_discrimination` (تمييز سمعي), `true_false` (صح أو خطأ), `ordering` (ترتيب), `matching` (توصيل), `voice_recording` (تسجيل صوتي) |
| prompt | text | *اسمع، ثم اختر الكلمة التي تبدأ بصوت «م»* |
| prompt_audio_media_id | FK nullable | |
| status | enum | `draft`, `published` |

The UI also shows usage (*"اختباران"، "تدريب واحد"، "غير مستخدم"*). This is derived from the exam and practice links. *960 questions · 958 published · 2 draft.*

#### `question_options`
question_id, text, media_id, is_correct, sort_order (ordering and matching can use `correct_position` / `match_key`).

#### `exams` (الاختبارات)
| Field | Type | Notes |
|---|---|---|
| title | | *اختبار الوحدة · أصواتٌ وحروف* |
| scope | enum | `lesson`, `unit`, `division` (مستوى) |
| course_id, division_id, unit_id, lesson_id | FK (as the scope needs) | |
| selection_method | enum | `auto_by_outcomes` (سحب تلقائي), `manual` (اختيار يدوي) |
| pass_threshold | int % | 60 / 70 / 80 / 90 |
| max_attempts | int | *3* |
| time_limit_minutes | int nullable | *بلا مؤقت* |
| shuffle_questions | bool | |
| counts_toward_mastery | bool | *يُحتسب في إتقان نواتج الوحدة* |
| status | enum | `draft`, `published` |

Derived stats: question count, pass rate, average score. Exams can be duplicated (*نسخ*).

#### `exam_outcome_quotas` (auto mode)
exam_id, unit_outcome_id, question_count. Example: P=3, L=3, R=2, W=1, I=1, total 10.
The bank must hold enough published questions to draw a different set on every attempt. A *"جاهزية البنك"* warning appears when it does not.

#### `exam_questions` (manual mode)
exam_id, question_id, sort_order.

#### Learner results (implied by stats and mastery)
- `exam_attempts`: exam_id, learner_id, attempt_no, score, passed, started_at, submitted_at
- `attempt_answers`: attempt_id, question_id, answer, is_correct
- `outcome_mastery`: learner_id, unit_outcome_id, mastery_level, updated_at

### 3.6 Operations

#### `school_requests` (طلبات المدارس)
| Field | Type | Notes |
|---|---|---|
| institution_id | FK | |
| submitted_by | FK institution_users | *أحمد الكبيسي، مدير المدرسة الدولية* |
| type | enum | `content_report` (بلاغ محتوى), `seats` (مقاعد), `support` (دعم) |
| title, details | | |
| related_lesson_id / element_id | FK nullable | Used by content reports |
| requested_value | JSON nullable | e.g. teacher seats from 10 to 12 |
| status | enum | `open` (مفتوحة), `done` (منتهية), `rejected` |
| resolution_note | text | *رفض بملاحظة* |
| handled_by / handled_at | | *نفّذ* |

Rule: schools **cannot request content visibility** here. Visibility is set once for all schools on the Courses page.

#### `support_tickets` / `data_access_grants`
Technical support sees an individual student's data only through an open ticket (*"وصول طارئ لبيانات طالب بتذكرة #482"*). Fields: ticket_no, institution_id, student_id, granted_to, reason, opened_at, closed_at.

#### `excel_imports` (رفع كورس من إكسل)
| Field | Type | Notes |
|---|---|---|
| goal | enum | `create_course`, `update_course` |
| course_id | FK nullable | Required for an update |
| file_media_id | FK | .xlsx file, max 10 MB |
| status | enum | `uploaded`, `validated`, `failed_validation`, `imported` |
| validation_report | JSONB | Errors and warnings by sheet and row |
| resulting_version_id | FK | The import always lands in a **new draft version** |
| uploaded_by | FK | |

Template sheets (they map directly to tables):
| Sheet | Columns |
|---|---|
| الكورس | name, code, division type, category, content language |
| المحاور | code, name |
| الأقسام | code (L1, KG1…), name, order |
| الوحدات | unit code, division code, title, dominant axis |
| نواتج الوحدات | outcome code, unit code, axis, text |
| الدروس | lesson code, unit code, title, function (core / enrichment), order |
| نواتج الدروس | lesson code, outcome number, text, feeds (unit outcome code) |

An update **adds or changes rows and never deletes published content**.

#### `audit_logs` (سجل التدقيق) — append-only
| Field | Type | Notes |
|---|---|---|
| occurred_at | timestamp | |
| actor_id | FK platform_users | |
| action | varchar | *أنشأت مؤسسة، نشر درسًا، رفعت ملف إكسل، فعّلت كورسًا…* |
| target_type / target_id | polymorphic | |
| target_label | varchar | *المستويات › L1 › صوت الباء* |
| category | enum | `content`, `institutions`, `access` (وصول), `team` (فريق) |
| metadata | JSONB | ticket number, before and after values |

The log is read-only and can be exported to CSV.

#### `notifications`
recipient_id, type, title, link, read_at (the bell icon in the top bar).

---

## 4. Relationships (cardinality)

| From | To | Cardinality | Notes |
|---|---|---|---|
| brand | course | 1 : N | |
| institution | institution_courses | 1 : N | M:N institution ↔ course |
| institution | institution_users | 1 : N | |
| institution | groups | 1 : N | |
| group | students | M : N | |
| institution | school_requests | 1 : N | |
| guardian | independent_learners | 1 : N | |
| learner | learner_enrollments | 1 : N | M:N learner ↔ course |
| course | course_versions | 1 : N | |
| course | axes | 1 : N | |
| course | divisions | 1 : N | |
| course | content_types | M : N | via content_type_courses |
| division | units | 1 : N | |
| division | vocabulary_items | 1 : N | |
| unit | unit_outcomes | 1 : N (≤ 1 per axis) | |
| axis | unit_outcomes | 1 : N | |
| axis | units (dominant) | 1 : N | |
| unit | lessons | 1 : N | |
| lesson | lesson_outcomes | 1 : N | |
| unit_outcome | lesson_outcomes | 1 : N | "feeds" |
| lesson | lesson_elements | 1 : N | |
| content_type | lesson_elements | 1 : N | |
| content_type | content_type_fields | 1 : N | |
| lesson_outcome | lesson_elements | 1 : N | |
| lesson_outcome | questions | 1 : N | |
| question | question_options | 1 : N | |
| exam | exam_outcome_quotas | 1 : N | auto mode |
| exam | questions | M : N | via exam_questions (manual mode) |
| exam | exam_attempts | 1 : N | |
| platform_user | audit_logs | 1 : N | |
| course | excel_imports | 1 : N | |
| excel_import | course_version | 1 : 1 | |

### Draft ERD (Mermaid)

```mermaid
erDiagram
  BRAND ||--o{ COURSE : owns
  INSTITUTION ||--o{ INSTITUTION_COURSE : enables
  COURSE ||--o{ INSTITUTION_COURSE : "enabled in"
  INSTITUTION ||--o{ INSTITUTION_USER : has
  INSTITUTION ||--o{ GROUP : has
  GROUP }o--o{ INSTITUTION_USER : members
  INSTITUTION ||--o{ SCHOOL_REQUEST : submits
  GUARDIAN ||--o{ INDEPENDENT_LEARNER : guards
  INDEPENDENT_LEARNER ||--o{ LEARNER_ENROLLMENT : has
  COURSE ||--o{ LEARNER_ENROLLMENT : "enrolled in"
  COURSE ||--o{ COURSE_VERSION : versions
  COURSE ||--o{ AXIS : defines
  COURSE ||--o{ DIVISION : "divided into"
  COURSE }o--o{ CONTENT_TYPE : allows
  DIVISION ||--o{ UNIT : contains
  DIVISION ||--o{ VOCABULARY_ITEM : lists
  UNIT ||--o{ UNIT_OUTCOME : has
  AXIS ||--o{ UNIT_OUTCOME : classifies
  UNIT ||--o{ LESSON : contains
  LESSON ||--o{ LESSON_OUTCOME : has
  UNIT_OUTCOME ||--o{ LESSON_OUTCOME : "fed by"
  LESSON ||--o{ LESSON_ELEMENT : contains
  CONTENT_TYPE ||--o{ LESSON_ELEMENT : typed
  CONTENT_TYPE ||--o{ CONTENT_TYPE_FIELD : defines
  LESSON_OUTCOME ||--o{ LESSON_ELEMENT : targets
  LESSON_OUTCOME ||--o{ QUESTION : assesses
  QUESTION ||--o{ QUESTION_OPTION : has
  EXAM ||--o{ EXAM_OUTCOME_QUOTA : "auto draws"
  UNIT_OUTCOME ||--o{ EXAM_OUTCOME_QUOTA : quota
  EXAM }o--o{ QUESTION : "manual picks"
  EXAM ||--o{ EXAM_ATTEMPT : attempts
  PLATFORM_USER ||--o{ AUDIT_LOG : performs
  PLATFORM_USER ||--o{ CONTENT_TYPE_PROPOSAL : proposes
  EXCEL_IMPORT ||--|| COURSE_VERSION : produces
```

---

## 5. Business rules (constraints & triggers)

1. **Fixed hierarchy:** Division → Unit → Lesson → Element → Learning outcomes, the same in every course.
2. **One outcome per axis per unit.** Axes are optional for each unit.
3. **Outcome gap (فجوة):** a unit outcome that no lesson outcome feeds. It shows a warning but **does not block publishing**. Gap counts appear for each unit and course (*"14 فجوة في نواتج الوحدات"*).
4. **No hard deletes once students exist.** Published content (axes, outcomes, units, lessons) is **archived** (`archived`), never deleted. Items added only in the draft and never published *can* be deleted. Use soft-delete / status columns.
5. **An axis linked to outcomes or lessons** can only be archived.
6. **Versioning:** edits go to a draft version (*1.1*). Publishing promotes it, and the old published version becomes archived. Units show "modified in 1.1".
7. **Lesson publish checks:** every element is linked to an outcome, vocabulary comes from the level list, every video has a transcript, every vocabulary item has human audio (**blocking**), and every outcome has enough bank items (warning). A lesson cannot be published while a blocking check fails.
8. **Required element fields** are set in `content_type_fields.is_required`. For example, a video's transcript is required before publishing.
9. **Visibility:** visibility is set once per course and per division for **all** schools. It is not set per school, and schools cannot request it.
10. **A new course** is created as draft *0.1*. It is not visible to any institution until its first version is published and switched on for that institution.
11. **Turning off a course for an institution** archives student progress and deletes nothing.
12. **Seats:** active students must not exceed `student_seats`, and active teachers must not exceed `teacher_seats`. Schools ask for changes through a school request.
13. **Invitations** expire after 7 days. School admins must turn on 2FA at first login.
14. **Trial:** an optional 30-day trial before `contract_start`. The institution status is `trial`.
15. **Exam bank readiness:** in auto mode, each outcome needs at least as many published questions as its quota multiplied by the attempts, so every attempt gets a different set.
16. **Exam scope:** lesson exams (*اختبر نفسك*), unit exams and division (level) exams all draw from the question bank.
17. **Core content types** (6) cannot be removed. Custom types need owner approval when an editor proposes them.
18. **Privacy:** platform staff cannot see individual student data unless technical support has an open ticket. Every such access is logged with the category `access`.
19. **The audit log is immutable**: no update and no delete.
20. **Excel import** always creates a new draft version. An update never deletes published rows.

---

## 6. Enumerations (summary)

| Enum | Values |
|---|---|
| institution_status | active, trial, suspended |
| platform_role | owner, central_content_editor, technical_support, platform_analytics |
| user_status | invited, active, suspended |
| learner_status | active, pending_invite, inactive |
| course_status | available, under_construction |
| division_type | levels, grades, stages, custom |
| course_category | children_only, all_ages, adults |
| version_status | draft, published, archived |
| content_status | draft, published, archived |
| lesson_function | core, enrichment |
| element_phase | warm_up, presentation, practice, application, closure |
| question_type | multiple_choice, audio_discrimination, true_false, ordering, matching, voice_recording |
| exam_scope | lesson, unit, division |
| exam_selection | auto_by_outcomes, manual |
| request_type | content_report, seats, support |
| request_status | open, done, rejected |
| teaching_mode | self_paced, in_class, hybrid |
| audit_category | content, institutions, access, team |
| import_goal | create_course, update_course |
| import_status | uploaded, validated, failed_validation, imported |

---

## 7. Dashboard metrics (derived, for views or materialised tables)

- Active institutions (*2 of 3, 1 trial*), course count, published lessons (*260*), independent learners (*1,240*), active this month (*982*), pending invitations (*37*), children with a guardian (*1,104*).
- **Course health** for each course: number of divisions, published lessons / total (*164 of 210*), outcome gaps, number of institutions.
- **Decision queue** (*يحتاج قرارك*): pending Excel imports, open school requests, pending content-type proposals, outcome gaps.
- Recent activity: the latest audit log rows.

---

## 8. Open questions to confirm before finalising the ERD

1. Should school students and independent learners share one `learners` table with a nullable `institution_id`, or stay as two tables?
2. Is content versioned **per row** (each unit or lesson has its own version rows) or as **whole-course snapshots**? This decides between temporal tables and copy-on-publish.
3. Is there more than one brand? If not, the `brands` table can be dropped.
4. Do lessons and elements belong to a version (`version_id` FK) or only to the course?
5. Element payload: keep JSONB, or normalise into `element_field_values`?
6. Is the student-facing / school-admin portal in scope for this database (attempts, progress, groups), or only the platform admin side?
7. Can an element target more than one lesson outcome? The UI shows one.
8. Should countries and timezones be lookup tables?
