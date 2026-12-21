<?php

use App\Models\LearnerGroup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each class group gets a promo code. A student who enters it joins the school and the group.
     */
    public function up(): void
    {
        Schema::table('learner_groups', function (Blueprint $table) {
            $table->string('promo_code', 16)->nullable()->unique()->after('name');
        });

        LearnerGroup::query()->whereNull('promo_code')->each(function (LearnerGroup $group): void {
            $group->forceFill(['promo_code' => LearnerGroup::freshPromoCode()])->save();
        });
    }

    public function down(): void
    {
        Schema::table('learner_groups', function (Blueprint $table) {
            $table->dropUnique(['promo_code']);
            $table->dropColumn('promo_code');
        });
    }
};
