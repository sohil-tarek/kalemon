<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * School portal · staff page: staff seats (set by the Kalemon team), and each staff member's
     * scope, full-permissions flag and delegated permissions (set by the roles page).
     */
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->unsignedInteger('staff_seats')->default(5)->after('teacher_seats');
        });

        Schema::table('institution_members', function (Blueprint $table) {
            $table->string('scope_type', 16)->default('whole_school')->after('pending_grading_count'); // StaffScopeType
            $table->json('scope_values')->nullable()->after('scope_type');         // grades / stages / course ids
            $table->boolean('has_all_permissions')->default(false)->after('scope_values');
            $table->json('delegated_permissions')->nullable()->after('has_all_permissions'); // keys of SchoolPermissions::DELEGATIONS
        });

        // School admins (principals) are made by the Kalemon team and hold every permission.
        DB::table('institution_members')->where('role', 'school_admin')->update([
            'has_all_permissions' => true,
            'source' => 'platform_panel',
        ]);
    }

    public function down(): void
    {
        Schema::table('institution_members', function (Blueprint $table) {
            $table->dropColumn(['scope_type', 'scope_values', 'has_all_permissions', 'delegated_permissions']);
        });
        Schema::table('institutions', function (Blueprint $table) {
            $table->dropColumn('staff_seats');
        });
    }
};
