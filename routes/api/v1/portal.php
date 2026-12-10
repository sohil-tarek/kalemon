<?php

use App\Http\Controllers\Api\V1\Portal\AuthController;
use App\Http\Controllers\Api\V1\Portal\Guardian\LinkChildController;
use App\Http\Controllers\Api\V1\Portal\School\GroupBulkController;
use App\Http\Controllers\Api\V1\Portal\School\GroupController;
use App\Http\Controllers\Api\V1\Portal\School\ParentBulkController;
use App\Http\Controllers\Api\V1\Portal\School\ParentController;
use App\Http\Controllers\Api\V1\Portal\School\ParentImportController;
use App\Http\Controllers\Api\V1\Portal\School\ReportController;
use App\Http\Controllers\Api\V1\Portal\School\ReportScheduleController;
use App\Http\Controllers\Api\V1\Portal\School\SchoolInfoController;
use App\Http\Controllers\Api\V1\Portal\School\StaffBulkController;
use App\Http\Controllers\Api\V1\Portal\School\StaffController;
use App\Http\Controllers\Api\V1\Portal\School\StaffImportController;
use App\Http\Controllers\Api\V1\Portal\School\StudentBulkController;
use App\Http\Controllers\Api\V1\Portal\School\StudentController;
use App\Http\Controllers\Api\V1\Portal\School\StudentImportController;
use App\Http\Controllers\Api\V1\Portal\School\TeacherBulkController;
use App\Http\Controllers\Api\V1\Portal\School\TeacherController;
use App\Http\Controllers\Api\V1\Portal\School\TeacherImportController;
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

        Route::get('seats', [SchoolInfoController::class, 'seats'])->name('seats')->middleware('school.can:'.P::SCHOOL_VIEW);
        Route::get('courses', [SchoolInfoController::class, 'courses'])->name('courses')->middleware('school.can:'.P::SCHOOL_VIEW);
    });

/*
| /api/v1/portal/guardian — the guardian's dashboard.
*/
Route::prefix('guardian')->name('guardian.')
    ->middleware(['auth:sanctum', 'abilities:learner', 'active', 'portal.role:guardian'])
    ->group(function (): void {
        Route::post('link-child', LinkChildController::class)->name('link-child')->middleware('throttle:auth');
    });
