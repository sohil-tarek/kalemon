<?php

use App\Http\Controllers\Api\V1\Portal\AuthController;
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
    });

    Route::middleware(['auth:sanctum', 'ability:school,learner', 'active', 'portal.role'])->group(function (): void {
        Route::get('me', 'me')->name('me');
        Route::patch('me', 'updateProfile')->name('me.update');
        Route::put('password', 'changePassword')->name('password.change');
        Route::post('logout', 'logout')->name('logout');
    });
});
