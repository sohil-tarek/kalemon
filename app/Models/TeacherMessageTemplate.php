<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['institution_id', 'member_id', 'title', 'body'])]
class TeacherMessageTemplate extends Model
{
    //
}
