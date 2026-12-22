<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['teacher_grading_item_id', 'label', 'sort_order'])]
class TeacherGradingCriterion extends Model
{
    public $timestamps = false;
}
