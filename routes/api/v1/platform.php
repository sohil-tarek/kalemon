<?php

use App\Enums\InstitutionRole;
use App\Enums\UserType;
use App\Http\Controllers\Api\V1\Platform\InstitutionAdminController;
use App\Http\Controllers\Api\V1\Platform\InstitutionController;
use App\Http\Controllers\Api\V1\Platform\InstitutionCourseController;
use App\Http\Controllers\Api\V1\Platform\LearnerController;
use App\Http\Controllers\Api\V1\Platform\LearnerEnrollmentController;
use App\Http\Controllers\Api\V1\Platform\TeamController;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/*
| /api/v1/platform — the platform-admin API (Bearer token with the `platform` ability).
*/

// {member} only ever resolves to a platform-team account.
Route::bind('member', fn (string $value): User => User::query()
    ->where('type', UserType::Platform)
    ->whereKey((int) $value)
    ->firstOrFail());

Route::prefix('team')->name('team.')->controller(TeamController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('{member}', 'show')->name('show');
    Route::patch('{member}', 'update')->name('update');
    Route::post('{member}/suspend', 'suspend')->name('suspend');
    Route::post('{member}/activate', 'activate')->name('activate');
    Route::post('{member}/resend-invitation', 'resendInvitation')->name('resend-invitation');
});

/*
| Institutions (المؤسسات).
*/
Route::bind('admin', function (string $value, Illuminate\Routing\Route $route): InstitutionMember {
    $institution = $route->parameter('institution');

    return InstitutionMember::query()
        ->where('institution_id', $institution instanceof Institution ? $institution->id : (int) $institution)
        ->where('role', InstitutionRole::SchoolAdmin)
        ->whereKey((int) $value)
        ->firstOrFail();
});

Route::prefix('institutions')->name('institutions.')->group(function (): void {
    Route::controller(InstitutionController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('validate', 'validateStep')->name('validate');
        Route::get('{institution}', 'show')->name('show');
        Route::patch('{institution}', 'update')->name('update');
        Route::post('{institution}/suspend', 'suspend')->name('suspend');
        Route::post('{institution}/activate', 'activate')->name('activate');
    });

    Route::controller(InstitutionCourseController::class)->group(function (): void {
        Route::get('{institution}/courses', 'index')->name('courses.index');
        Route::post('{institution}/courses/{course}/enable', 'enable')->name('courses.enable');
        Route::post('{institution}/courses/{course}/disable', 'disable')->name('courses.disable');
    });

    Route::controller(InstitutionAdminController::class)->group(function (): void {
        Route::get('{institution}/admins', 'index')->name('admins.index');
        Route::post('{institution}/admins', 'store')->name('admins.store');
        Route::post('{institution}/admins/{admin}/resend-invitation', 'resendInvitation')->name('admins.resend-invitation');
    });
});

/*
| Independent learners (المتعلمون المستقلون). School students are never reachable here (404).
*/
Route::bind('learner', fn (string $value): Learner => Learner::query()
    ->whereNull('institution_id')
    ->whereKey((int) $value)
    ->firstOrFail());

Route::bind('enrollment', function (string $value, Illuminate\Routing\Route $route): Enrollment {
    $learner = $route->parameter('learner');

    return Enrollment::query()
        ->where('learner_id', $learner instanceof Learner ? $learner->id : (int) $learner)
        ->whereKey((int) $value)
        ->firstOrFail();
});

Route::prefix('learners')->name('learners.')->group(function (): void {
    Route::controller(LearnerController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('{learner}', 'show')->name('show');
        Route::patch('{learner}', 'update')->name('update');
        Route::post('{learner}/suspend', 'suspend')->name('suspend');
        Route::post('{learner}/activate', 'activate')->name('activate');
        Route::post('{learner}/resend-invitation', 'resendInvitation')->name('resend-invitation');
        Route::get('{learner}/export', 'export')->name('export');
    });

    Route::controller(LearnerEnrollmentController::class)->group(function (): void {
        Route::get('{learner}/enrollments', 'index')->name('enrollments.index');
        Route::post('{learner}/enrollments', 'store')->name('enrollments.store');
        Route::post('{learner}/enrollments/{enrollment}/archive', 'archive')->name('enrollments.archive');
    });
});
