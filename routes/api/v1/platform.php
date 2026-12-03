<?php

use App\Enums\InstitutionRole;
use App\Enums\UserType;
use App\Http\Controllers\Api\V1\Platform\InstitutionAdminController;
use App\Http\Controllers\Api\V1\Platform\InstitutionController;
use App\Http\Controllers\Api\V1\Platform\InstitutionCourseController;
use App\Http\Controllers\Api\V1\Platform\TeamController;
use App\Models\Institution;
use App\Models\InstitutionMember;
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
