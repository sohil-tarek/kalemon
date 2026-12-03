<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ISO-3166 country lookup (primary key: two-letter `code`).
 */
#[Table(key: 'code', keyType: 'string', incrementing: false, timestamps: false)]
#[Fillable(['code', 'name_ar', 'name_en'])]
class Country extends Model
{
    /**
     * @return HasMany<Institution, $this>
     */
    public function institutions(): HasMany
    {
        return $this->hasMany(Institution::class, 'country_code');
    }

    /**
     * @return HasMany<Learner, $this>
     */
    public function learners(): HasMany
    {
        return $this->hasMany(Learner::class, 'country_code');
    }

    /**
     * The name in the current locale.
     */
    public function localizedName(): string
    {
        return app()->getLocale() === 'ar' ? $this->name_ar : $this->name_en;
    }
}
