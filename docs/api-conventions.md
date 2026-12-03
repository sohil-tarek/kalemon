# Kalemon — API Conventions (v1)

> Every endpoint follows these rules. Read together with `docs/business.md` and `docs/database.md`.
> Stack: **Laravel 13 · PHP 8.3+ · MySQL 8 · Sanctum · JSON:API resources (built in to Laravel 13)**.

---

## 1. Base

| Item | Rule |
|---|---|
| Base path | `/api/v1` |
| Audiences | `/api/v1/platform/*` for the platform admin (built first). Later: `/api/v1/school/*` and `/api/v1/learner/*`. `/api/v1/auth/*` is shared |
| Response format | **JSON:API**. `Content-Type: application/vnd.api+json` |
| Request body | **Plain JSON** (`Content-Type: application/json`) with flat attributes. See §5 |
| Language | `Accept-Language: ar` (default) or `en`. Messages and enum labels are translated. Stored content is never translated |
| Dates | ISO-8601 in **UTC**, e.g. `2027-01-01T08:00:00Z`. Date-only fields use `YYYY-MM-DD`. The client converts to the institution's or user's timezone |
| Naming | URLs use plural kebab-case (`/school-requests`). JSON keys use `snake_case`. JSON:API `type` is plural snake_case (`school_requests`) |

---

## 2. Authentication

- **Sanctum personal access tokens**, sent as `Authorization: Bearer <token>`. No cookies or sessions in the API.
- Each token carries an **ability** for its audience: `platform`, `school` or `learner`. Route groups check it with `abilities:platform` and similar. A school token can never call a `/platform` route.

| Method & path | Purpose |
|---|---|
| `POST /auth/login` | email + password. Returns `{token, user}`, or `{two_factor_required: true, challenge_token}` |
| `POST /auth/two-factor/challenge` | challenge_token + code (TOTP or a recovery code). Returns `{token, user}` |
| `POST /auth/two-factor/enable` · `confirm` · `DELETE` | 2FA setup. School admins **must** finish it at their first login (rule 13) |
| `POST /auth/logout` | Revokes the current token |
| `GET /auth/me` | The current user, role and abilities |
| `POST /auth/invitations/{token}/accept` | Sets the name and password from an invitation link. The link is valid for 7 days |
| `POST /auth/forgot-password` · `reset-password` | Standard Laravel password reset |

Rate limits: `auth` routes allow 5 requests per minute per IP + email. Other routes allow 120 per minute per token.
Suspended users get `403 ACCOUNT_SUSPENDED`, and their tokens are revoked when they are suspended.

---

## 3. URLs & HTTP methods

| Action | Method & path | Success |
|---|---|---|
| List | `GET /platform/institutions` | 200 |
| Show | `GET /platform/institutions/{id}` | 200 |
| Create | `POST /platform/institutions` | 201 + the resource |
| Update | `PATCH /platform/institutions/{id}` (partial update) | 200 + the resource |
| Delete | `DELETE …/{id}` — **only** for rows that exist only in a draft (rule 4) | 204 |
| Domain action | `POST …/{id}/{verb}` | 200 + the resource, or 202 |

- **Domain actions are named verbs, not a status PATCH.** For example: `POST /courses/{id}/versions/{v}/publish`, `POST /lessons/{uid}/archive`, `POST /institutions/{id}/suspend`, `POST /school-requests/{id}/resolve`. Each action has its own Policy check, validation and audit row.
- Nest at most one level: `/courses/{course}/axes`. Deeper items get their own top-level route: `/units/{uid}`, not `/courses/1/divisions/2/units/3`.
- `PUT` is not used.

### Versioned content in URLs
Content routes go through a version:
```
GET   /platform/courses/{course}/versions/{version}/divisions
GET   /platform/versions/{version}/units/{uid}
PATCH /platform/versions/{version}/lessons/{uid}
```
- `{version}` can be a numeric id, or one of the keywords **`draft`** or **`published`**, which point to that course's current draft or published version.
- Only the **draft** version can be changed. Changing a published or archived version returns `409 VERSION_NOT_EDITABLE`.
- The first edit when no draft exists does **not** create one automatically. The client calls `POST /courses/{id}/versions` (start a draft) on purpose.

---

## 4. Responses (JSON:API)

Resources extend `Illuminate\Http\Resources\JsonApi\JsonApiResource` and are generated with `php artisan make:resource XResource --json-api`.

### Single resource
```json
{
  "data": {
    "type": "institutions",
    "id": "12",
    "attributes": {
      "name": "المدرسة الدولية",
      "status": "active",
      "status_label": "نشطة",
      "student_seats": 320,
      "used_student_seats": 286,
      "contract_start": "2027-01-01"
    },
    "relationships": {
      "country": { "data": { "type": "countries", "id": "AE" } }
    }
  },
  "included": [ { "type": "countries", "id": "AE", "attributes": { "name": "الإمارات" } } ]
}
```

Rules:
- **`id`** is the numeric id. **Versioned content uses `uid` as its `id`** (override `toId()`), so the id stays the same in every version. The numeric id is never exposed for content.
- **Every enum** is returned twice: the key (`status`), which the client should use in logic, and a translated label (`status_label`), which is for display only.
- **Derived values** (used seats, gap counts, question usage) are attributes, computed with a closure so they only run when asked for, or with `withCount`.
- **Includes:** `?include=country,courses`. Each resource allows a fixed list of includes, and the maximum depth is set with `JsonApiResource::maxRelationshipDepth(3)`.
- **Sparse fieldsets:** `?fields[institutions]=name,status`.
- **Permissions in `meta`:** each resource returns `meta.can` (e.g. `{"update": true, "archive": false}`) worked out from its Policy, so the UI can hide buttons without copying the rules.

### Collection
```json
{
  "data": [ … ],
  "links": { "first": "…?page[number]=1", "prev": null, "next": "…?page[number]=2", "last": "…" },
  "meta":  { "current_page": 1, "per_page": 25, "total": 1240, "last_page": 50 }
}
```

---

## 5. Requests

Write requests are **plain JSON**, not JSON:API documents. This keeps the frontend simple:
```json
POST /api/v1/platform/institutions
{
  "name": "المدرسة الدولية",
  "country_code": "AE",
  "timezone": "Asia/Dubai",
  "student_seats": 320,
  "teacher_seats": 20,
  "contract_start": "2027-01-01",
  "contract_end": "2027-12-31",
  "trial": { "enabled": true, "days": 30 },
  "course_ids": [1, 3],
  "school_admin": { "name": "أحمد الكبيسي", "email": "ahmed@school.ae" }
}
```
- Relationships are sent as `xxx_id`, `xxx_uid` or `xxx_ids`.
- Every write uses a **FormRequest** (`app/Http/Requests/Platform/...`). Validation messages come from `lang/ar/validation.php` and `lang/en/validation.php`.
- A multi-step wizard (new institution, new course, Excel import) sends **one request at the end**. Each wizard step can be checked first with `POST …/validate?step=2`, which saves nothing.
- File uploads use `multipart/form-data` on `POST /platform/media`, which returns a `media_assets` resource. Other requests then send its `media_id`.

---

## 6. Lists: pagination, filters, sorting, search

| Parameter | Example | Notes |
|---|---|---|
| `page[number]`, `page[size]` | `page[size]=50` | Default 25, maximum 100 |
| `filter[x]` | `filter[status]=active&filter[country_code]=AE` | Each list allows a fixed set of filters. Comma-separated values mean OR: `filter[status]=active,trial` |
| `filter[search]` | `filter[search]=لينا` | Free text over the main text columns |
| `sort` | `sort=-created_at,name` | A leading `-` means descending. Each list allows a fixed set of sort fields |

Use the package **`spatie/laravel-query-builder`** (`allowedFilters`, `allowedSorts`, `allowedIncludes`) so that filtering, sorting and includes follow the same rules everywhere.

The audit log is append-only and large, so it uses **cursor pagination** (`page[cursor]`) instead of page numbers.

---

## 7. Errors

Every error uses the JSON:API `errors` format:
```json
{
  "errors": [
    {
      "status": "422",
      "code": "VALIDATION_FAILED",
      "title": "البيانات غير صالحة",
      "detail": "حقل البريد الإلكتروني مطلوب.",
      "source": { "pointer": "/school_admin/email" }
    }
  ]
}
```
Each validation error gets its own entry, and `source.pointer` points to the field that failed.

| HTTP | `code` | When |
|---|---|---|
| 400 | `BAD_REQUEST` | Malformed JSON, or a filter, sort or include that isn't allowed |
| 401 | `UNAUTHENTICATED` | Missing or invalid token |
| 403 | `FORBIDDEN` / `ACCOUNT_SUSPENDED` / `TWO_FACTOR_REQUIRED` | Blocked by a Policy, a suspended account, or a school admin without 2FA |
| 404 | `NOT_FOUND` | Also returned when the user may not even know the record exists (privacy, rule 18) |
| 409 | `CONFLICT` + a specific code | A business rule blocks the action (list below) |
| 422 | `VALIDATION_FAILED` | FormRequest validation failed |
| 422 | `PUBLISH_CHECKS_FAILED` | Blocking publish checks failed. `meta.checks` lists them |
| 429 | `TOO_MANY_REQUESTS` | Rate limit reached |
| 500 | `SERVER_ERROR` | Never shows internal details in production |

### Business-rule error codes (409)
| Code | Rule |
|---|---|
| `VERSION_NOT_EDITABLE` | 6: only the draft version can be changed |
| `DRAFT_ALREADY_EXISTS` | 6: one draft per course |
| `CANNOT_DELETE_PUBLISHED` | 4, 5: archive it instead |
| `OUTCOME_AXIS_TAKEN` | 2: this unit already has an outcome for that axis |
| `SEATS_EXCEEDED` | 12 |
| `INVITATION_EXPIRED` / `INVITATION_USED` (status 410) | 13 |
| `INVALID_CREDENTIALS` (422), `ACCOUNT_NOT_ACTIVATED` (403) | Login |
| `INVALID_TWO_FACTOR_CODE` (422), `TWO_FACTOR_CHALLENGE_EXPIRED` (422), `TWO_FACTOR_ALREADY_ENABLED`, `TWO_FACTOR_NOT_STARTED`, `TWO_FACTOR_MANDATORY` | 2FA (rule 13) |
| `INVALID_RESET_TOKEN` (422) | Password reset |
| `CORE_CONTENT_TYPE_LOCKED` | 17 |
| `DATA_ACCESS_REQUIRES_TICKET` | 18 |
| `BANK_NOT_READY` | 15: blocks **publishing an exam** only. While editing it is a warning |

Business errors are thrown as `App\Exceptions\BusinessRuleException::make($code, $status)` and turned into this format in one place: `App\Exceptions\ApiExceptionRenderer`, registered in `bootstrap/app.php`. Messages live in `lang/{ar,en}/errors.php`.

---

## 8. Warnings & checks

Warnings that don't block the action (outcome gaps, bank readiness while editing) are returned in **`meta.warnings`** on a successful response:
```json
"meta": { "warnings": [ { "code": "OUTCOME_GAP", "detail": "…", "target": "unit_outcomes/01HX…" } ] }
```
Publishing has a dry-run endpoint that returns every check without publishing:
`GET /platform/versions/{v}/lessons/{uid}/publish-checks` returns `{blocking: [...], warnings: [...]}`.

---

## 9. Deleting vs archiving

- Published content is **never** deleted. Use `POST …/archive`. Archived rows are hidden from lists unless you pass `filter[status]=archived`.
- `DELETE` works only on rows that exist only in a draft and were never published. Otherwise it returns `409 CANNOT_DELETE_PUBLISHED`.
- Accounts and institutions are **suspended** with `POST …/suspend` / `…/activate`. They are never deleted.
- Exporting a learner's data (GDPR) uses `POST /platform/learners/{id}/export`, which returns `202` and a job id (§11).

---

## 10. Authorization

- **Every model has a Policy.** Controllers declare it with Laravel 13 attributes:
  ```php
  #[Middleware(['auth:sanctum', 'abilities:platform'])]
  class InstitutionController
  {
      #[Authorize('update', 'institution')]
      public function update(UpdateInstitutionRequest $request, Institution $institution) { … }
  }
  ```
- Platform role matrix (from business.md §2.1):

| Area | owner | central_content_editor | technical_support | platform_analytics |
|---|---|---|---|---|
| Institutions and learners: write | ✅ | — | Reset password only | — |
| Courses and content: write | ✅ | ✅ | — | — |
| Course visibility, publishing a version | ✅ | — | — | — |
| Content types: approve | ✅ | Propose only | — | — |
| Platform team | ✅ | — | — | — |
| School requests | ✅ | Content reports | ✅ | — |
| Individual student data | — | — | With an open ticket only | — |
| Statistics, dashboards (read) | ✅ | ✅ | ✅ | ✅ |
| Audit log (read, export) | ✅ | — | — | — |

> ⚠️ Confirm before building: business.md doesn't say whether **publishing a version** belongs to the owner only or also to editors. The matrix above assumes the owner only.

---

## 11. Long-running jobs (Excel import, exports)

- The request returns **`202 Accepted`** with a `jobs` resource: `{id, kind, status: queued|running|succeeded|failed, progress, result_url}`.
- The client checks `GET /platform/jobs/{id}`, or waits for a notification.
- Excel import steps:
  1. `POST /platform/excel-imports` (multipart) → validate (async) → `validated` or `failed_validation` with `validation_report`.
  2. `POST /platform/excel-imports/{id}/commit` → creates a new draft version (rule 20).
- Queue driver: `database` (good enough on Laragon). Use Redis later in production.

---

## 12. Audit logging

- **Every write** is logged in `audit_logs`, inside the same DB transaction as the change.
- This is done in **Action classes** (`app/Actions/...`) by calling `Audit::record('lesson.published', $lesson, label: …, meta: […])`, not with model observers. Observers can't tell the business action apart from a plain field update.
- Action keys use `entity.verb` in the past tense: `institution.created`, `course.enabled_for_institution`, `version.published`, `learner_data.accessed`.
- Each action key has a translated Arabic sentence (`lang/ar/audit.php`), which the audit-log UI and the CSV export use.

---

## 13. Code layout

```
app/
  Actions/{Domain}/            CreateInstitution, PublishVersion, StartDraft … (one public handle())
  Enums/                       InstitutionStatus, PlatformRole, … (backed enums + label())
  Exceptions/DomainException.php
  Http/
    Controllers/Api/V1/Platform/   Thin: authorize → validate → call an Action → return a Resource
    Controllers/Api/V1/Auth/
    Requests/Platform/
    Resources/                 JsonApiResource classes
  Models/                      Eloquent models + query scopes (UnitOutcome::gaps())
  Policies/
  Services/                    CourseVersionService, LessonPublishChecker, SeatGuard, ExamReadinessService, ExcelImportService
  Support/Audit.php
routes/
  api.php                      Loads api/v1/*.php
  api/v1/auth.php
  api/v1/platform.php
lang/ar, lang/en
```
Controllers contain **no business logic**. Actions and Services hold it, so Excel import, the API and later the school portal all share the same logic.

---

## 14. Testing & docs

- **PHPUnit** feature tests (Laravel Boost convention) for every endpoint: the success case, each Policy denial, and each business-rule error code.
- Factories for every model. `DatabaseSeeder` loads the sample data from the prototype (brand بارق, course المستويات MST with the axes L/P/R/W/I/T, 2 institutions, the platform team).
- API docs: **Swagger UI** at `/docs`, built from the hand-written OpenAPI 3.1 spec `docs/openapi.yaml` (also served raw at `/docs/openapi.yaml`). **Every new endpoint must be added to `docs/openapi.yaml` in the same change** — `tests/Feature/Docs/OpenApiSpecTest` fails if a route under `/api/v1` is missing from the spec or the spec lists a route that does not exist. Set `API_DOCS_ENABLED=true` to show the docs in production.
- Postman/Insomnia/Bruno: import `/docs/openapi.yaml` directly.

---

## 15. Platform endpoint map (first release)

| Module | Endpoints |
|---|---|
| Auth | §2 |
| Team | `GET/POST /team`, `PATCH /team/{id}`, `POST /team/{id}/suspend` · `activate` · `resend-invitation` |
| Institutions | CRUD (no delete), `suspend`/`activate`, `GET/POST /institutions/{id}/courses` (switch a course on or off), `POST /institutions/{id}/admins/{id}/resend-invitation` |
| Independent learners | CRUD (no delete), `resend-invitation`, `export`, `GET /learners/{id}/enrollments` |
| Courses | CRUD, `PATCH /courses/{id}/visibility`, `GET/POST /courses/{id}/versions`, `POST …/versions/{v}/publish`, `GET …/versions/compare?from=&to=` |
| Axes | `/courses/{id}/axes` CRUD + `archive` |
| Content tree | `/versions/{v}/divisions` · `units` · `unit-outcomes` · `lessons` · `lesson-outcomes` · `elements` CRUD + `archive` + `reorder` + `publish-checks` |
| Content types | CRUD (only owner can write), `/content-type-proposals` + `approve`/`reject` |
| Media | `POST /media`, `GET /media/{id}` |
| Question bank | `/questions` CRUD + `publish` + `archive` |
| Exams | `/exams` CRUD + `duplicate` + `publish` + `GET /exams/{id}/readiness` |
| Excel import | §11 |
| School requests | `GET /school-requests`, `POST /{id}/resolve` · `reject` |
| Support tickets | `/support-tickets` CRUD + `close` · `GET /support-tickets/{id}/learner` (logged with category `access`) |
| Audit log | `GET /audit-logs` (cursor), `GET /audit-logs/export` (CSV, 202) |
| Dashboard | `GET /dashboard/summary` · `course-health` · `decision-queue` · `recent-activity` |
| Misc | `GET /search?q=` (global search), `GET /notifications`, `POST /notifications/{id}/read` |
| Shared (any logged-in user, `/api/v1/…`) | `GET /enums` (every enum key + label), `GET /countries` |
