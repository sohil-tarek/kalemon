<?php

use App\Http\Controllers\Api\V1\Portal\AuthController;
use App\Http\Controllers\Api\V1\Portal\Guardian\CertificateController as GuardianCertificateController;
use App\Http\Controllers\Api\V1\Portal\Guardian\LinkChildController;
use App\Http\Controllers\Api\V1\Portal\School\AuditController;
use App\Http\Controllers\Api\V1\Portal\School\BadgeController;
use App\Http\Controllers\Api\V1\Portal\School\CalendarController;
use App\Http\Controllers\Api\V1\Portal\School\CertificateController as SchoolCertificateController;
use App\Http\Controllers\Api\V1\Portal\School\CertificateSettingsController;
use App\Http\Controllers\Api\V1\Portal\School\DashboardController;
use App\Http\Controllers\Api\V1\Portal\School\GroupBulkController;
use App\Http\Controllers\Api\V1\Portal\School\GroupController;
use App\Http\Controllers\Api\V1\Portal\School\ParentBulkController;
use App\Http\Controllers\Api\V1\Portal\School\ParentController;
use App\Http\Controllers\Api\V1\Portal\School\ParentImportController;
use App\Http\Controllers\Api\V1\Portal\School\ReportController;
use App\Http\Controllers\Api\V1\Portal\School\ReportScheduleController;
use App\Http\Controllers\Api\V1\Portal\School\SchoolCourseController;
use App\Http\Controllers\Api\V1\Portal\School\SchoolInfoController;
use App\Http\Controllers\Api\V1\Portal\School\SchoolSettingsController;
use App\Http\Controllers\Api\V1\Portal\School\StaffBulkController;
use App\Http\Controllers\Api\V1\Portal\School\StaffController;
use App\Http\Controllers\Api\V1\Portal\School\StaffImportController;
use App\Http\Controllers\Api\V1\Portal\School\StaffRoleController;
use App\Http\Controllers\Api\V1\Portal\School\StudentBulkController;
use App\Http\Controllers\Api\V1\Portal\School\StudentController;
use App\Http\Controllers\Api\V1\Portal\School\StudentImportController;
use App\Http\Controllers\Api\V1\Portal\School\TeacherBulkController;
use App\Http\Controllers\Api\V1\Portal\School\TeacherController;
use App\Http\Controllers\Api\V1\Portal\School\TeacherImportController;
use App\Http\Controllers\Api\V1\Portal\SharedCertificateController;
use App\Http\Controllers\Api\V1\Portal\Student\AccountController as StudentAccountController;
use App\Http\Controllers\Api\V1\Portal\Student\AchievementController as StudentAchievementController;
use App\Http\Controllers\Api\V1\Portal\Student\CourseController as StudentCourseController;
use App\Http\Controllers\Api\V1\Portal\Student\DashboardController as StudentDashboardController;
use App\Http\Controllers\Api\V1\Portal\Student\GroupController as StudentGroupController;
use App\Http\Controllers\Api\V1\Portal\Student\LessonController as StudentLessonController;
use App\Http\Controllers\Api\V1\Portal\Student\MessageController as StudentMessageController;
use App\Http\Controllers\Api\V1\Portal\Student\ProgressController as StudentProgressController;
use App\Http\Controllers\Api\V1\Portal\Student\PromoCodeController;
use App\Http\Controllers\Api\V1\Portal\Student\QuizController as StudentQuizController;
use App\Http\Controllers\Api\V1\Portal\Student\ReviewController as StudentReviewController;
use App\Http\Controllers\Api\V1\Portal\Student\SessionController as StudentSessionController;
use App\Http\Controllers\Api\V1\Portal\Student\TaskController as StudentTaskController;
use App\Http\Controllers\Api\V1\Portal\Teacher\BadgeController as TeacherBadgeController;
use App\Http\Controllers\Api\V1\Portal\Teacher\BadgeGrantController as TeacherBadgeGrantController;
use App\Http\Controllers\Api\V1\Portal\Teacher\CertificateController as TeacherCertificateController;
use App\Http\Controllers\Api\V1\Portal\Teacher\CurriculumController as TeacherCurriculumController;
use App\Http\Controllers\Api\V1\Portal\Teacher\DashboardController as TeacherDashboardController;
use App\Http\Controllers\Api\V1\Portal\Teacher\GroupController as TeacherGroupController;
use App\Http\Controllers\Api\V1\Portal\Teacher\LibraryController as TeacherLibraryController;
use App\Http\Controllers\Api\V1\Portal\Teacher\MessageController as TeacherMessageController;
use App\Http\Controllers\Api\V1\Portal\Teacher\MessageTemplateController as TeacherMessageTemplateController;
use App\Http\Controllers\Api\V1\Portal\Teacher\NotificationController as TeacherNotificationController;
use App\Http\Controllers\Api\V1\Portal\Teacher\PostController as TeacherPostController;
use App\Http\Controllers\Api\V1\Portal\Teacher\SessionController as TeacherSessionController;
use App\Http\Controllers\Api\V1\Portal\Teacher\SubmissionController as TeacherSubmissionController;
use App\Http\Controllers\Api\V1\Portal\Teacher\TaskController as TeacherTaskController;
use App\Http\Controllers\Api\V1\Portal\Teacher\UploadController as TeacherUploadController;
use App\Services\Portal\SchoolPermissions as P;
use Illuminate\Support\Facades\Route;

/*
| /api/v1/portal — the school portal (داشبورد المدارس): school admins, teachers, guardians and
| students. Documented separately in docs/openapi-school.yaml (/docs/school).
*/

Route::prefix('auth')->name('auth.')->controller(AuthController::class)->group(function (): void {
    Route::middleware('throttle:auth')->group(function (): void {
        Route::post('login', 'login')->name('login');
        Route::get('invitations/{token}', 'showInvitation')->name('invitations.show');
        Route::post('invitations/{token}/accept', 'acceptInvitation')->name('invitations.accept');
        Route::post('forgot-password', 'forgotPassword')->name('password.forgot');
        Route::post('reset-password', 'resetPassword')->name('password.reset');
        Route::post('resend-verification', 'resendVerification')->name('resend-verification');
        Route::get('verify-email/{user}/{hash}', 'verifyEmail')->name('verify-email');
    });

    Route::middleware(['auth:sanctum', 'ability:school,learner', 'active', 'portal.role'])->group(function (): void {
        Route::get('me', 'me')->name('me');
        Route::patch('me', 'updateProfile')->name('me.update');
        Route::put('password', 'changePassword')->name('password.change');
        Route::post('logout', 'logout')->name('logout');
    });
});

/*
| /api/v1/portal/school — the school admin's dashboard. `portal.school` picks the school
| (X-Institution-Id header when the admin has several); `school.can:<permission>` asks
| SchoolPermissions, the hook for the roles page.
*/
Route::prefix('school')->name('school.')
    ->middleware(['auth:sanctum', 'abilities:school', 'active', 'portal.role:school_admin,staff', 'portal.school'])
    ->group(function (): void {
        Route::prefix('students')->name('students.')->group(function (): void {
            Route::controller(StudentController::class)->group(function (): void {
                Route::get('/', 'index')->name('index')->middleware('school.can:'.P::STUDENTS_VIEW);
                Route::get('stats', 'stats')->name('stats')->middleware('school.can:'.P::STUDENTS_VIEW);
                Route::get('generate-password', 'generatePassword')->name('generate-password')->middleware('school.can:'.P::STUDENTS_CREATE);
                Route::post('/', 'store')->name('store')->middleware('school.can:'.P::STUDENTS_CREATE);
                Route::get('{student}', 'show')->name('show')->whereNumber('student')->middleware('school.can:'.P::STUDENTS_VIEW);
                Route::patch('{student}', 'update')->name('update')->whereNumber('student')->middleware('school.can:'.P::STUDENTS_UPDATE);
                Route::post('{student}/disable', 'disable')->name('disable')->whereNumber('student')->middleware('school.can:'.P::STUDENTS_DISABLE);
                Route::post('{student}/enable', 'enable')->name('enable')->whereNumber('student')->middleware('school.can:'.P::STUDENTS_DISABLE);
                Route::delete('{student}', 'destroy')->name('destroy')->whereNumber('student')->middleware('school.can:'.P::STUDENTS_DELETE);
            });

            Route::prefix('bulk')->name('bulk.')->controller(StudentBulkController::class)->group(function (): void {
                Route::post('move-group', 'moveGroup')->name('move-group')->middleware('school.can:'.P::STUDENTS_UPDATE);
                Route::post('disable', 'disable')->name('disable')->middleware('school.can:'.P::STUDENTS_DISABLE);
                Route::post('delete', 'delete')->name('delete')->middleware('school.can:'.P::STUDENTS_DELETE);
                Route::post('export', 'export')->name('export')->middleware('school.can:'.P::STUDENTS_EXPORT);
            });

            Route::prefix('import')->name('import.')->controller(StudentImportController::class)->middleware('school.can:'.P::STUDENTS_IMPORT)->group(function (): void {
                Route::post('upload', 'upload')->name('upload');
                Route::get('{import}', 'show')->name('show')->whereNumber('import');
                Route::post('{import}/validate', 'validateFile')->name('validate')->whereNumber('import');
                Route::post('{import}/commit', 'commit')->name('commit')->whereNumber('import');
            });
        });

        Route::prefix('teachers')->name('teachers.')->group(function (): void {
            Route::controller(TeacherController::class)->group(function (): void {
                Route::get('/', 'index')->name('index')->middleware('school.can:'.P::TEACHERS_VIEW);
                Route::get('stats', 'stats')->name('stats')->middleware('school.can:'.P::TEACHERS_VIEW);
                Route::get('generate-password', 'generatePassword')->name('generate-password')->middleware('school.can:'.P::TEACHERS_CREATE);
                Route::post('/', 'store')->name('store')->middleware('school.can:'.P::TEACHERS_CREATE);
                Route::get('{teacher}', 'show')->name('show')->whereNumber('teacher')->middleware('school.can:'.P::TEACHERS_VIEW);
                Route::patch('{teacher}', 'update')->name('update')->whereNumber('teacher')->middleware('school.can:'.P::TEACHERS_UPDATE);
                Route::post('{teacher}/disable', 'disable')->name('disable')->whereNumber('teacher')->middleware('school.can:'.P::TEACHERS_DISABLE);
                Route::post('{teacher}/enable', 'enable')->name('enable')->whereNumber('teacher')->middleware('school.can:'.P::TEACHERS_DISABLE);
                Route::delete('{teacher}', 'destroy')->name('destroy')->whereNumber('teacher')->middleware('school.can:'.P::TEACHERS_DELETE);
            });

            Route::prefix('bulk')->name('bulk.')->controller(TeacherBulkController::class)->group(function (): void {
                Route::post('assign-group', 'assignGroup')->name('assign-group')->middleware('school.can:'.P::GROUPS_ASSIGN);
                Route::post('disable', 'disable')->name('disable')->middleware('school.can:'.P::TEACHERS_DISABLE);
                Route::post('delete', 'delete')->name('delete')->middleware('school.can:'.P::TEACHERS_DELETE);
                Route::post('export', 'export')->name('export')->middleware('school.can:'.P::TEACHERS_EXPORT);
            });

            Route::prefix('import')->name('import.')->controller(TeacherImportController::class)->middleware('school.can:'.P::TEACHERS_IMPORT)->group(function (): void {
                Route::post('upload', 'upload')->name('upload');
                Route::get('{import}', 'show')->name('show')->whereNumber('import');
                Route::post('{import}/validate', 'validateFile')->name('validate')->whereNumber('import');
                Route::post('{import}/commit', 'commit')->name('commit')->whereNumber('import');
            });
        });

        Route::prefix('staff')->name('staff.')->group(function (): void {
            Route::controller(StaffController::class)->group(function (): void {
                Route::get('/', 'index')->name('index')->middleware('school.can:'.P::STAFF_VIEW);
                Route::get('stats', 'stats')->name('stats')->middleware('school.can:'.P::STAFF_VIEW);
                Route::get('generate-password', 'generatePassword')->name('generate-password')->middleware('school.can:'.P::STAFF_CREATE);
                Route::post('/', 'store')->name('store')->middleware('school.can:'.P::STAFF_CREATE);
                Route::get('{staff}', 'show')->name('show')->whereNumber('staff')->middleware('school.can:'.P::STAFF_VIEW);
                Route::patch('{staff}', 'update')->name('update')->whereNumber('staff')->middleware('school.can:'.P::STAFF_UPDATE);
                Route::post('{staff}/disable', 'disable')->name('disable')->whereNumber('staff')->middleware('school.can:'.P::STAFF_DISABLE);
                Route::post('{staff}/enable', 'enable')->name('enable')->whereNumber('staff')->middleware('school.can:'.P::STAFF_DISABLE);
                Route::delete('{staff}', 'destroy')->name('destroy')->whereNumber('staff')->middleware('school.can:'.P::STAFF_DELETE);
            });

            Route::prefix('bulk')->name('bulk.')->controller(StaffBulkController::class)->group(function (): void {
                Route::post('change-scope', 'changeScope')->name('change-scope')->middleware('school.can:'.P::STAFF_UPDATE);
                Route::post('enable', 'enable')->name('enable')->middleware('school.can:'.P::STAFF_DISABLE);
                Route::post('disable', 'disable')->name('disable')->middleware('school.can:'.P::STAFF_DISABLE);
                Route::post('delete', 'delete')->name('delete')->middleware('school.can:'.P::STAFF_DELETE);
                Route::post('export', 'export')->name('export')->middleware('school.can:'.P::STAFF_EXPORT);
            });

            Route::prefix('import')->name('import.')->controller(StaffImportController::class)->middleware('school.can:'.P::STAFF_IMPORT)->group(function (): void {
                Route::post('upload', 'upload')->name('upload');
                Route::get('{import}', 'show')->name('show')->whereNumber('import');
                Route::post('{import}/validate', 'validateFile')->name('validate')->whereNumber('import');
                Route::post('{import}/commit', 'commit')->name('commit')->whereNumber('import');
            });
        });

        Route::post('students/{student}/link-code', [ParentController::class, 'linkCode'])->name('students.link-code')->whereNumber('student')->middleware('school.can:'.P::PARENTS_UPDATE);

        Route::prefix('parents')->name('parents.')->group(function (): void {
            Route::controller(ParentController::class)->group(function (): void {
                Route::get('/', 'index')->name('index')->middleware('school.can:'.P::PARENTS_VIEW);
                Route::get('stats', 'stats')->name('stats')->middleware('school.can:'.P::PARENTS_VIEW);
                Route::get('generate-password', 'generatePassword')->name('generate-password')->middleware('school.can:'.P::PARENTS_CREATE);
                Route::post('/', 'store')->name('store')->middleware('school.can:'.P::PARENTS_CREATE);
                Route::get('{parent}', 'show')->name('show')->whereNumber('parent')->middleware('school.can:'.P::PARENTS_VIEW);
                Route::patch('{parent}', 'update')->name('update')->whereNumber('parent')->middleware('school.can:'.P::PARENTS_UPDATE);
                Route::delete('{parent}', 'destroy')->name('destroy')->whereNumber('parent')->middleware('school.can:'.P::PARENTS_DELETE);
                Route::get('{parent}/children', 'children')->name('children')->whereNumber('parent')->middleware('school.can:'.P::PARENTS_VIEW);
                Route::post('{parent}/children', 'link')->name('children.link')->whereNumber('parent')->middleware('school.can:'.P::PARENTS_UPDATE);
                Route::delete('{parent}/children/{student}', 'unlink')->name('children.unlink')->whereNumber(['parent', 'student'])->middleware('school.can:'.P::PARENTS_UPDATE);
                Route::post('{parent}/resend-invite', 'resendInvite')->name('resend-invite')->whereNumber('parent')->middleware('school.can:'.P::PARENTS_UPDATE);
                Route::post('{parent}/revoke-invite', 'revokeInvite')->name('revoke-invite')->whereNumber('parent')->middleware('school.can:'.P::PARENTS_UPDATE);
                Route::post('{parent}/disable', 'disable')->name('disable')->whereNumber('parent')->middleware('school.can:'.P::PARENTS_DISABLE);
                Route::post('{parent}/enable', 'enable')->name('enable')->whereNumber('parent')->middleware('school.can:'.P::PARENTS_DISABLE);
            });

            Route::prefix('bulk')->name('bulk.')->controller(ParentBulkController::class)->group(function (): void {
                Route::post('link-student', 'linkStudent')->name('link-student')->middleware('school.can:'.P::PARENTS_UPDATE);
                Route::post('resend-invite', 'resendInvite')->name('resend-invite')->middleware('school.can:'.P::PARENTS_UPDATE);
                Route::post('enable', 'enable')->name('enable')->middleware('school.can:'.P::PARENTS_DISABLE);
                Route::post('disable', 'disable')->name('disable')->middleware('school.can:'.P::PARENTS_DISABLE);
                Route::post('delete', 'delete')->name('delete')->middleware('school.can:'.P::PARENTS_DELETE);
                Route::post('export', 'export')->name('export')->middleware('school.can:'.P::PARENTS_EXPORT);
            });

            Route::prefix('import')->name('import.')->controller(ParentImportController::class)->middleware('school.can:'.P::PARENTS_IMPORT)->group(function (): void {
                Route::post('upload', 'upload')->name('upload');
                Route::get('{import}', 'show')->name('show')->whereNumber('import');
                Route::post('{import}/validate', 'validateFile')->name('validate')->whereNumber('import');
                Route::post('{import}/commit', 'commit')->name('commit')->whereNumber('import');
            });
        });

        Route::prefix('groups')->name('groups.')->group(function (): void {
            Route::controller(GroupController::class)->group(function (): void {
                Route::get('/', 'index')->name('index')->middleware('school.can:'.P::GROUPS_VIEW);
                Route::get('stats', 'stats')->name('stats')->middleware('school.can:'.P::GROUPS_VIEW);
                Route::post('/', 'store')->name('store')->middleware('school.can:'.P::GROUPS_CREATE);
                Route::get('{group}', 'show')->name('show')->whereNumber('group')->middleware('school.can:'.P::GROUPS_VIEW);
                Route::get('{group}/students', 'students')->name('students')->whereNumber('group')->middleware('school.can:'.P::GROUPS_VIEW);
                Route::patch('{group}', 'update')->name('update')->whereNumber('group')->middleware('school.can:'.P::GROUPS_UPDATE);
                Route::post('{group}/archive', 'archive')->name('archive')->whereNumber('group')->middleware('school.can:'.P::GROUPS_ARCHIVE);
                Route::post('{group}/unarchive', 'unarchive')->name('unarchive')->whereNumber('group')->middleware('school.can:'.P::GROUPS_ARCHIVE);
                Route::delete('{group}', 'destroy')->name('destroy')->whereNumber('group')->middleware('school.can:'.P::GROUPS_DELETE);
            });

            Route::prefix('bulk')->name('bulk.')->controller(GroupBulkController::class)->group(function (): void {
                Route::post('assign-teacher', 'assignTeacher')->name('assign-teacher')->middleware('school.can:'.P::GROUPS_ASSIGN);
                Route::post('archive', 'archive')->name('archive')->middleware('school.can:'.P::GROUPS_ARCHIVE);
                Route::post('delete', 'delete')->name('delete')->middleware('school.can:'.P::GROUPS_DELETE);
                Route::post('export', 'export')->name('export')->middleware('school.can:'.P::GROUPS_EXPORT);
            });
        });
        Route::prefix('reports')->name('reports.')->group(function (): void {
            Route::prefix('schedules')->name('schedules.')->controller(ReportScheduleController::class)->middleware('school.can:'.P::REPORTS_SCHEDULE)->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('recipients', 'recipients')->name('recipients');
                Route::post('/', 'store')->name('store');
                Route::patch('{schedule}', 'update')->name('update')->whereNumber('schedule');
                Route::post('{schedule}/pause', 'pause')->name('pause')->whereNumber('schedule');
                Route::post('{schedule}/resume', 'resume')->name('resume')->whereNumber('schedule');
                Route::delete('{schedule}', 'destroy')->name('destroy')->whereNumber('schedule');
            });

            Route::controller(ReportController::class)->middleware('school.can:'.P::REPORTS_VIEW)->group(function (): void {
                Route::get('catalog', 'catalog')->name('catalog');
                Route::get('filters', 'filters')->name('filters');
                Route::get('{report}', 'show')->name('show')->where('report', 'R-\\d{2}');
                Route::post('{report}/export', 'export')->name('export')->where('report', 'R-\\d{2}')->middleware('throttle:exports');
            });
        });

        Route::prefix('badges')->name('badges.')->controller(BadgeController::class)->group(function (): void {
            Route::get('summary', 'summary')->name('summary')->middleware('school.can:'.P::BADGES_VIEW);
            Route::get('/', 'index')->name('index')->middleware('school.can:'.P::BADGES_VIEW);
            Route::get('pending', 'pending')->name('pending')->middleware('school.can:'.P::BADGES_VIEW);
            Route::get('policy', 'policy')->name('policy')->middleware('school.can:'.P::BADGES_VIEW);
            Route::patch('policy', 'updatePolicy')->name('policy.update')->middleware('school.can:'.P::BADGES_MANAGE);
            Route::post('upload-image', 'uploadImage')->name('upload-image')->middleware('school.can:'.P::BADGES_MANAGE);
            Route::post('/', 'store')->name('store')->middleware('school.can:'.P::BADGES_MANAGE);
            Route::patch('{badge}', 'update')->name('update')->where('badge', '[ps]\\d+')->middleware('school.can:'.P::BADGES_MANAGE);
            Route::delete('{badge}', 'destroy')->name('destroy')->where('badge', '[ps]\\d+')->middleware('school.can:'.P::BADGES_MANAGE);
            Route::post('{badge}/stop', 'stop')->name('stop')->where('badge', '[ps]\\d+')->middleware('school.can:'.P::BADGES_MANAGE);
            Route::post('{badge}/resume', 'resume')->name('resume')->where('badge', '[ps]\\d+')->middleware('school.can:'.P::BADGES_MANAGE);
            Route::post('{badge}/approve', 'approve')->name('approve')->where('badge', '[ps]\\d+')->middleware('school.can:'.P::BADGES_APPROVE);
            Route::post('{badge}/reject', 'reject')->name('reject')->where('badge', '[ps]\\d+')->middleware('school.can:'.P::BADGES_APPROVE);
        });

        Route::prefix('certificates')->name('certificates.')->group(function (): void {
            Route::controller(CertificateSettingsController::class)->group(function (): void {
                Route::get('types', 'types')->name('types')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::patch('types', 'updateTypes')->name('types.update')->middleware('school.can:'.P::CERTIFICATES_MANAGE);
                Route::get('policy', 'policy')->name('policy')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::patch('policy', 'updatePolicy')->name('policy.update')->middleware('school.can:'.P::CERTIFICATES_MANAGE);
                Route::get('template', 'template')->name('template')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::patch('template', 'updateTemplate')->name('template.update')->middleware('school.can:'.P::CERTIFICATES_MANAGE);
            });

            Route::controller(SchoolCertificateController::class)->group(function (): void {
                Route::get('stats', 'stats')->name('stats')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::get('/', 'index')->name('index')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::get('pending', 'pending')->name('pending')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::post('/', 'store')->name('store')->middleware('school.can:'.P::CERTIFICATES_ISSUE);
                Route::post('export', 'export')->name('export')->middleware(['school.can:'.P::CERTIFICATES_VIEW, 'throttle:exports']);
                Route::get('{certificate}', 'show')->name('show')->whereNumber('certificate')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::get('{certificate}/document', 'document')->name('document')->whereNumber('certificate')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::get('{certificate}/pdf', 'pdf')->name('pdf')->whereNumber('certificate')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::post('{certificate}/share', 'share')->name('share')->whereNumber('certificate')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::delete('{certificate}/share', 'unshare')->name('unshare')->whereNumber('certificate')->middleware('school.can:'.P::CERTIFICATES_VIEW);
                Route::post('{certificate}/revoke', 'revoke')->name('revoke')->whereNumber('certificate')->middleware('school.can:'.P::CERTIFICATES_MANAGE);
                Route::post('{certificate}/approve', 'approve')->name('approve')->whereNumber('certificate')->middleware('school.can:'.P::CERTIFICATES_APPROVE);
                Route::post('{certificate}/reject', 'reject')->name('reject')->whereNumber('certificate')->middleware('school.can:'.P::CERTIFICATES_APPROVE);
            });
        });

        // Read-only on purpose: no route edits or deletes an audit event, for any role.
        Route::prefix('audit')->name('audit.')->controller(AuditController::class)->middleware('school.can:'.P::AUDIT_VIEW)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('stats', 'stats')->name('stats');
            Route::get('actors', 'actors')->name('actors');
            Route::get('actions', 'actions')->name('actions');
            Route::post('export', 'export')->name('export')->middleware('throttle:exports');
        });

        Route::get('dashboard', [DashboardController::class, 'show'])->name('dashboard')->middleware('school.can:'.P::SCHOOL_VIEW);
        Route::get('dashboard/pending', [DashboardController::class, 'pending'])->name('dashboard.pending')->middleware('school.can:'.P::SCHOOL_VIEW);
        Route::get('calendar', [CalendarController::class, 'show'])->name('calendar')->middleware('school.can:'.P::SCHOOL_VIEW);
        Route::patch('calendar', [CalendarController::class, 'update'])->name('calendar.update')->middleware('school.can:'.P::SETTINGS_MANAGE);

        Route::get('seats', [SchoolInfoController::class, 'seats'])->name('seats')->middleware('school.can:'.P::SCHOOL_VIEW);
        Route::get('courses', [SchoolInfoController::class, 'courses'])->name('courses')->middleware('school.can:'.P::SCHOOL_VIEW);
        Route::get('courses/{course}', [SchoolCourseController::class, 'show'])->name('courses.show')->whereNumber('course')->middleware('school.can:'.P::SCHOOL_VIEW);
        Route::get('courses/{course}/lessons/{lesson}', [SchoolCourseController::class, 'lesson'])->name('courses.lesson')->whereNumber('course')->middleware('school.can:'.P::SCHOOL_VIEW);
        Route::get('elements/{elementUid}', [SchoolCourseController::class, 'element'])->name('elements.show')->middleware('school.can:'.P::SCHOOL_VIEW);
        Route::get('exams/{examId}', [SchoolCourseController::class, 'examShow'])->name('exams.show')->whereNumber('examId')->middleware('school.can:'.P::SCHOOL_VIEW);

        Route::controller(StaffRoleController::class)->middleware('school.can:'.P::STAFF_VIEW)->group(function (): void {
            Route::get('roles/overview', 'overview')->name('roles.overview');
            Route::get('staff-roles', 'staff')->name('staff-roles.index');
            Route::get('roles', 'roles')->name('roles.index');
            Route::get('permissions/matrix', 'matrix')->name('permissions.matrix');
            Route::get('roles/assignment-options', 'assignmentOptions')->name('roles.assignment-options');
        });

        Route::controller(SchoolSettingsController::class)->group(function (): void {
            Route::get('settings', 'show')->name('settings.show');
            Route::get('settings/timezones', 'timezones')->name('settings.timezones');
            Route::get('settings/seats', 'seats')->name('settings.seats');
            Route::patch('settings', 'update')->name('settings.update')->middleware('school.can:'.P::SETTINGS_MANAGE);
            Route::post('settings/logo', 'uploadLogo')->name('settings.logo.store')->middleware('school.can:'.P::SETTINGS_MANAGE);
            Route::delete('settings/logo', 'deleteLogo')->name('settings.logo.destroy')->middleware('school.can:'.P::SETTINGS_MANAGE);
        });

        Route::controller(StaffRoleController::class)->middleware('school.can:'.P::ROLES_ASSIGN)->group(function (): void {
            Route::post('staff/{staff}/role', 'store')->name('staff-roles.store')->whereNumber('staff');
            Route::patch('staff/{staff}/role', 'update')->name('staff-roles.update')->whereNumber('staff');
            Route::delete('staff/{staff}/role', 'destroy')->name('staff-roles.destroy')->whereNumber('staff');
        });
    });

/*
| /api/v1/portal/student — the student's dashboard. A promo code joins the school and the group.
| Documented separately in docs/openapi-student.yaml (/docs/school/student).
*/
Route::prefix('student')->name('student.')
    ->middleware(['auth:sanctum', 'abilities:learner', 'active', 'portal.role:student'])
    ->group(function (): void {
        Route::post('promo-code', PromoCodeController::class)->name('promo-code')->middleware('throttle:auth');
        Route::get('dashboard', [StudentDashboardController::class, 'show'])->name('dashboard');
        Route::get('resume', [StudentDashboardController::class, 'resume'])->name('resume');
        Route::post('active-course', [StudentDashboardController::class, 'activeCourse'])->name('active-course');
        Route::get('week', [StudentDashboardController::class, 'week'])->name('week');
        Route::get('groups', [StudentGroupController::class, 'index'])->name('groups.index');
        Route::get('group', [StudentGroupController::class, 'show'])->name('group.show');
        Route::get('group/announcements', [StudentGroupController::class, 'announcements'])->name('group.announcements');
        Route::post('group/announcements/{announcement}/read', [StudentGroupController::class, 'readAnnouncement'])->name('group.announcements.read')->whereNumber('announcement');
        Route::get('tasks', [StudentTaskController::class, 'index'])->name('tasks.index');
        Route::get('tasks/{task}', [StudentTaskController::class, 'show'])->name('tasks.show')->whereNumber('task');
        Route::get('tasks/{task}/open', [StudentTaskController::class, 'open'])->name('tasks.open')->whereNumber('task');
        Route::post('tasks/{task}/complete', [StudentTaskController::class, 'complete'])->name('tasks.complete')->whereNumber('task');
        Route::post('tasks/{task}/reopen', [StudentTaskController::class, 'reopen'])->name('tasks.reopen')->whereNumber('task');
        Route::get('courses', [StudentCourseController::class, 'index'])->name('courses.index');
        Route::get('courses/{courseKey}/tree', [StudentDashboardController::class, 'tree'])->name('courses.tree');
        Route::get('courses/{courseKey}', [StudentCourseController::class, 'show'])->name('courses.show');
        Route::get('courses/{courseKey}/divisions', [StudentCourseController::class, 'divisions'])->name('courses.divisions');
        Route::get('divisions/{divisionUid}', [StudentCourseController::class, 'division'])->name('divisions.show');
        Route::get('units/{unitUid}', [StudentCourseController::class, 'unit'])->name('units.show');
        Route::get('courses/{courseKey}/progress', [StudentProgressController::class, 'show'])->name('courses.progress');
        Route::get('courses/{courseKey}/lessons/{lessonKey}', [StudentLessonController::class, 'show'])->name('courses.lesson');
        Route::get('lessons/{lessonKey}', [StudentLessonController::class, 'showByKey'])->name('lessons.show');
        Route::get('elements/{elementKey}', [StudentLessonController::class, 'element'])->name('elements.show');
        Route::post('elements/{elementKey}/start', [StudentProgressController::class, 'start'])->name('elements.start');
        Route::post('elements/{elementKey}/complete', [StudentProgressController::class, 'completeByElement'])->name('elements.complete');
        Route::post('elements/{elementKey}/submit', [StudentProgressController::class, 'submit'])->name('elements.submit');
        Route::get('stories/{storyKey}', [StudentProgressController::class, 'story'])->name('stories.show');
        Route::post('stories/{storyKey}/complete', [StudentProgressController::class, 'completeStory'])->name('stories.complete');
        Route::post('quizzes/{quiz}/attempts', [StudentQuizController::class, 'start'])->name('quizzes.attempts')->whereNumber('quiz');
        Route::post('quiz-attempts/{attempt}/answers', [StudentQuizController::class, 'answer'])->name('quiz-attempts.answers')->whereNumber('attempt');
        Route::post('quiz-attempts/{attempt}/finish', [StudentQuizController::class, 'finish'])->name('quiz-attempts.finish')->whereNumber('attempt');
        Route::get('quiz-attempts/{attempt}', [StudentQuizController::class, 'show'])->name('quiz-attempts.show')->whereNumber('attempt');
        Route::get('lesson-attempts/{attempt}', [StudentQuizController::class, 'showLesson'])->name('lesson-attempts.show')->whereNumber('attempt');
        Route::post('can-dos/{canDo}/self-rating', [StudentProgressController::class, 'rateCanDo'])->name('can-dos.rate');
        Route::get('submissions/{submission}/feedback', [StudentProgressController::class, 'feedback'])->name('submissions.feedback')->whereNumber('submission');
        Route::post('lessons/{lessonKey}/elements/{elementKey}/complete', [StudentProgressController::class, 'complete'])->name('lessons.complete');
        Route::post('lessons/{lessonKey}/elements/{elementKey}/attempts', [StudentProgressController::class, 'attempt'])->name('lessons.attempts');
        Route::get('review', [StudentReviewController::class, 'index'])->name('review.index');
        Route::post('review/complete', [StudentReviewController::class, 'complete'])->name('review.complete');
        Route::post('review/{word}', [StudentReviewController::class, 'answer'])->name('review.answer')->whereNumber('word');
        Route::get('sessions', [StudentSessionController::class, 'index'])->name('sessions.index');
        Route::post('sessions/{session}/join', [StudentSessionController::class, 'join'])->name('sessions.join')->whereNumber('session');
        Route::get('sessions/{session}/ics', [StudentSessionController::class, 'ics'])->name('sessions.ics')->whereNumber('session');
        Route::get('threads', [StudentMessageController::class, 'threads'])->name('threads.index');
        Route::get('threads/{thread}/messages', [StudentMessageController::class, 'messages'])->name('threads.messages')->whereNumber('thread');
        Route::post('threads/{thread}/messages', [StudentMessageController::class, 'send'])->name('threads.send')->whereNumber('thread');
        Route::post('threads/{thread}/read', [StudentMessageController::class, 'read'])->name('threads.read')->whereNumber('thread');
        Route::get('quick-replies', [StudentMessageController::class, 'quickReplies'])->name('quick-replies');
        Route::get('progress', [StudentAchievementController::class, 'progress'])->name('progress');
        Route::get('certificates', [StudentAchievementController::class, 'certificates'])->name('certificates.index');
        Route::get('certificates/{certificate}/download', [StudentAchievementController::class, 'download'])->name('certificates.download')->whereNumber('certificate');
        Route::post('certificates/{certificate}/share', [StudentAchievementController::class, 'share'])->name('certificates.share')->whereNumber('certificate');
        Route::get('report', [StudentAchievementController::class, 'report'])->name('report');
        Route::get('activity', [StudentAchievementController::class, 'activity'])->name('activity');
        Route::get('notifications', [StudentAccountController::class, 'notifications'])->name('notifications.index');
        Route::post('notifications/read-all', [StudentAccountController::class, 'readAllNotifications'])->name('notifications.read-all');
        Route::post('notifications/{notification}/read', [StudentAccountController::class, 'readNotification'])->name('notifications.read');
        Route::get('account', [StudentAccountController::class, 'show'])->name('account');
        Route::put('preferences', [StudentAccountController::class, 'preferences'])->name('preferences');
        Route::post('password', [StudentAccountController::class, 'password'])->name('password');
        Route::post('support-tickets', [StudentAccountController::class, 'ticket'])->name('support-tickets');
        Route::post('uploads', [StudentAccountController::class, 'upload'])->name('uploads');
    });

/*
| /api/v1/portal/guardian — the guardian's dashboard.
*/
Route::prefix('guardian')->name('guardian.')
    ->middleware(['auth:sanctum', 'abilities:learner', 'active', 'portal.role:guardian'])
    ->group(function (): void {
        Route::post('link-child', LinkChildController::class)->name('link-child')->middleware('throttle:auth');

        Route::prefix('certificates')->name('certificates.')->controller(GuardianCertificateController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('{certificate}', 'show')->name('show')->whereNumber('certificate');
            Route::get('{certificate}/document', 'document')->name('document')->whereNumber('certificate');
            Route::get('{certificate}/pdf', 'pdf')->name('pdf')->whereNumber('certificate');
            Route::post('{certificate}/share', 'share')->name('share')->whereNumber('certificate');
            Route::delete('{certificate}/share', 'unshare')->name('unshare')->whereNumber('certificate');
        });
    });

/*
| /api/v1/portal/teacher — the teacher's dashboard.
*/
Route::prefix('teacher')->name('teacher.')
    ->middleware(['auth:sanctum', 'abilities:school', 'active', 'portal.role:teacher', 'portal.school'])
    ->group(function (): void {
        Route::get('dashboard', [TeacherDashboardController::class, 'show'])->name('dashboard');
        Route::get('dashboard/at-risk', [TeacherDashboardController::class, 'atRisk'])->name('dashboard.at-risk');

        Route::prefix('groups')->name('groups.')->controller(TeacherGroupController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('stats', 'stats')->name('stats');
            Route::get('{group}', 'show')->name('show')->whereNumber('group');
            Route::get('{group}/students', 'students')->name('students')->whereNumber('group');
            Route::get('{group}/presence', 'presence')->name('presence')->whereNumber('group');
            Route::get('{group}/skill-map', 'skillMap')->name('skill-map')->whereNumber('group');
            Route::get('{group}/curriculum', 'curriculum')->name('curriculum')->whereNumber('group');
            Route::get('{group}/task-report', 'taskReport')->name('task-report')->whereNumber('group');
            Route::get('{group}/students/{student}', 'student')->name('student')->whereNumber(['group', 'student']);
            Route::get('{group}/students/{student}/reports', 'reports')->name('student.reports')->whereNumber(['group', 'student']);
            Route::get('{group}/students/{student}/tasks', 'tasks')->name('student.tasks')->whereNumber(['group', 'student']);
            Route::get('{group}/students/{student}/attendance', 'attendance')->name('student.attendance')->whereNumber(['group', 'student']);
            Route::get('{group}/students/{student}/audit', 'audit')->name('student.audit')->whereNumber(['group', 'student']);
            Route::post('{group}/students/{student}/guardian-invite', 'guardianInvite')->name('student.guardian-invite')->whereNumber(['group', 'student']);
            Route::get('{group}/posts', [TeacherPostController::class, 'index'])->name('posts')->whereNumber('group');
            Route::post('{group}/posts', [TeacherPostController::class, 'store'])->name('posts.store')->whereNumber('group');
        });

        Route::prefix('tasks')->name('tasks.')->controller(TeacherTaskController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::patch('{task}', 'update')->name('update')->whereNumber('task');
            Route::put('{task}', 'replace')->name('replace')->whereNumber('task');
            Route::delete('{task}', 'destroy')->name('destroy')->whereNumber('task');
        });

        Route::prefix('sessions')->name('sessions.')->controller(TeacherSessionController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::patch('{session}', 'update')->name('update')->whereNumber('session');
            Route::put('{session}', 'update')->name('replace')->whereNumber('session');
            Route::delete('{session}', 'destroy')->name('destroy')->whereNumber('session');
            Route::post('{session}/join', 'join')->name('join')->whereNumber('session');
            Route::get('{session}/attendance', 'attendance')->name('attendance')->whereNumber('session');
            Route::post('{session}/attendance', 'saveAttendance')->name('attendance.save')->whereNumber('session');
            Route::put('{session}/attendance', 'saveAttendance')->name('attendance.replace')->whereNumber('session');
            Route::patch('{session}/attendance', 'saveAttendance')->name('attendance.update')->whereNumber('session');
        });

        Route::prefix('posts')->name('posts.')->controller(TeacherPostController::class)->group(function (): void {
            Route::patch('{post}', 'update')->name('update')->whereNumber('post');
            Route::put('{post}', 'update')->name('replace')->whereNumber('post');
            Route::delete('{post}', 'destroy')->name('destroy')->whereNumber('post');
            Route::get('{post}/readers', 'readers')->name('readers')->whereNumber('post');
        });

        Route::get('submissions', [TeacherSubmissionController::class, 'index'])->name('submissions.index');
        Route::get('submissions/pending-count', [TeacherSubmissionController::class, 'pendingCount'])->name('submissions.pending-count');
        Route::post('submissions/samples', [TeacherSubmissionController::class, 'samples'])->name('submissions.samples');
        Route::get('submissions/{submission}', [TeacherSubmissionController::class, 'show'])->name('submissions.show')->whereNumber('submission');
        Route::get('submissions/{submission}/report', [TeacherSubmissionController::class, 'report'])->name('submissions.report')->whereNumber('submission');
        Route::post('submissions/{submission}/grade', [TeacherSubmissionController::class, 'grade'])->name('submissions.grade')->whereNumber('submission');
        Route::post('submissions/{submission}/reopen', [TeacherSubmissionController::class, 'reopen'])->name('submissions.reopen')->whereNumber('submission');

        Route::post('uploads', [TeacherUploadController::class, 'store'])->name('uploads.store');

        Route::get('curriculum', [TeacherCurriculumController::class, 'index'])->name('curriculum');
        Route::get('curriculum/lessons/{lessonKey}', [TeacherCurriculumController::class, 'lesson'])->name('curriculum.lesson');
        Route::get('curriculum/lessons/{lessonKey}/items', [TeacherCurriculumController::class, 'items'])->name('curriculum.items');

        Route::controller(TeacherLibraryController::class)->group(function (): void {
            Route::get('quizzes', 'quizzes')->name('quizzes.index');
            Route::post('quizzes', 'storeQuiz')->name('quizzes.store');
            Route::get('quizzes/{quiz}', 'showQuiz')->name('quizzes.show')->whereNumber('quiz');
            Route::put('quizzes/{quiz}', 'updateQuiz')->name('quizzes.update')->whereNumber('quiz');
            Route::patch('quizzes/{quiz}', 'updateQuiz')->name('quizzes.patch')->whereNumber('quiz');
            Route::delete('quizzes/{quiz}', 'destroyQuiz')->name('quizzes.destroy')->whereNumber('quiz');
            Route::post('quizzes/{quiz}/publish', 'publishQuiz')->name('quizzes.publish')->whereNumber('quiz');
            Route::post('quizzes/{quiz}/unpublish', 'unpublishQuiz')->name('quizzes.unpublish')->whereNumber('quiz');
            Route::post('quizzes/{quiz}/duplicate', 'duplicateQuiz')->name('quizzes.duplicate')->whereNumber('quiz');
            Route::put('quizzes/{quiz}/groups', 'quizGroups')->name('quizzes.groups')->whereNumber('quiz');

            Route::get('grading-items', 'gradingItems')->name('grading-items.index');
            Route::post('grading-items', 'storeGradingItem')->name('grading-items.store');
            Route::put('grading-items/{item}', 'updateGradingItem')->name('grading-items.update')->whereNumber('item');
            Route::patch('grading-items/{item}', 'updateGradingItem')->name('grading-items.patch')->whereNumber('item');
            Route::delete('grading-items/{item}', 'destroyGradingItem')->name('grading-items.destroy')->whereNumber('item');
            Route::post('grading-items/{item}/publish', 'publishGradingItem')->name('grading-items.publish')->whereNumber('item');
            Route::post('grading-items/{item}/unpublish', 'unpublishGradingItem')->name('grading-items.unpublish')->whereNumber('item');

            Route::get('resources', 'resources')->name('resources.index');
            Route::post('resources', 'storeResource')->name('resources.store');
            Route::put('resources/{resource}', 'updateResource')->name('resources.update')->whereNumber('resource');
            Route::patch('resources/{resource}', 'updateResource')->name('resources.patch')->whereNumber('resource');
            Route::delete('resources/{resource}', 'destroyResource')->name('resources.destroy')->whereNumber('resource');
            Route::post('resources/{resource}/publish', 'publishResource')->name('resources.publish')->whereNumber('resource');
            Route::post('resources/{resource}/unpublish', 'unpublishResource')->name('resources.unpublish')->whereNumber('resource');
            Route::post('resources/{resource}/share-school', 'shareResource')->name('resources.share')->whereNumber('resource');
            Route::delete('resources/{resource}/share-school', 'unshareResource')->name('resources.unshare')->whereNumber('resource');

            Route::get('school-library', 'schoolLibrary')->name('school-library.index');
            Route::post('school-library/{resource}/adopt', 'adopt')->name('school-library.adopt')->whereNumber('resource');
        });

        Route::prefix('badges')->name('badges.')->controller(TeacherBadgeController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('policy', 'policy')->name('policy');
            Route::post('upload-image', 'uploadImage')->name('upload-image');
            Route::post('/', 'store')->name('store');
            Route::get('{badge}', 'show')->name('show')->where('badge', '[ps]\\d+');
            Route::patch('{badge}', 'update')->name('update')->where('badge', 's\\d+');
            Route::delete('{badge}', 'destroy')->name('destroy')->where('badge', 's\\d+');
            Route::post('{badge}/stop', 'stop')->name('stop')->where('badge', 's\\d+');
            Route::post('{badge}/resume', 'resume')->name('resume')->where('badge', 's\\d+');
            Route::post('{badge}/request-approval', 'requestApproval')->name('request-approval')->where('badge', 's\\d+');
        });

        Route::prefix('badge-grants')->name('badge-grants.')->controller(TeacherBadgeGrantController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::delete('{grant}', 'destroy')->name('destroy')->whereNumber('grant');
        });

        Route::prefix('certificates')->name('certificates.')->controller(TeacherCertificateController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('{certificate}', 'show')->name('show')->whereNumber('certificate');
            Route::get('{certificate}/download', 'download')->name('download')->whereNumber('certificate');
            Route::get('{certificate}/preview', 'preview')->name('preview')->whereNumber('certificate');
            Route::post('{certificate}/send-guardian', 'sendGuardian')->name('send-guardian')->whereNumber('certificate');
            Route::post('{certificate}/revoke', 'revoke')->name('revoke')->whereNumber('certificate');
        });

        Route::get('threads', [TeacherMessageController::class, 'threads'])->name('threads');
        Route::get('threads/{thread}/messages', [TeacherMessageController::class, 'messages'])->name('threads.messages')->whereNumber('thread');
        Route::post('threads/{thread}/messages', [TeacherMessageController::class, 'reply'])->name('threads.reply')->whereNumber('thread');
        Route::post('threads/{thread}/read', [TeacherMessageController::class, 'read'])->name('threads.read')->whereNumber('thread');
        Route::delete('threads/{thread}', [TeacherMessageController::class, 'destroy'])->name('threads.destroy')->whereNumber('thread');
        Route::post('messages', [TeacherMessageController::class, 'store'])->name('messages.store');
        Route::post('messages/broadcast', [TeacherMessageController::class, 'broadcast'])->name('messages.broadcast');
        Route::get('recipients', [TeacherMessageController::class, 'recipients'])->name('recipients');

        Route::get('message-templates', [TeacherMessageTemplateController::class, 'index'])->name('message-templates.index');
        Route::post('message-templates', [TeacherMessageTemplateController::class, 'store'])->name('message-templates.store');
        Route::put('message-templates/{template}', [TeacherMessageTemplateController::class, 'update'])->name('message-templates.update')->whereNumber('template');
        Route::patch('message-templates/{template}', [TeacherMessageTemplateController::class, 'update'])->name('message-templates.patch')->whereNumber('template');
        Route::delete('message-templates/{template}', [TeacherMessageTemplateController::class, 'destroy'])->name('message-templates.destroy')->whereNumber('template');

        Route::get('notifications', [TeacherNotificationController::class, 'index'])->name('notifications');
        Route::post('notifications/read-all', [TeacherNotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::post('notifications/{notification}/read', [TeacherNotificationController::class, 'read'])->name('notifications.read');
    });

/*
| /api/v1/portal/shared-certificates/{token} — the public page of a shared certificate (no login).
*/
Route::prefix('shared-certificates')->name('shared-certificates.')->controller(SharedCertificateController::class)
    ->middleware('throttle:api')
    ->group(function (): void {
        Route::get('{token}', 'show')->name('show');
        Route::get('{token}/document', 'document')->name('document');
        Route::get('{token}/pdf', 'pdf')->name('pdf');
    });
