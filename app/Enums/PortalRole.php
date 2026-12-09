<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Who is using the school portal (داشبورد المدارس): school admin, teacher, guardian or student.
 */
enum PortalRole: string
{
    use HasLabel;

    case SchoolAdmin = 'school_admin';
    case Teacher = 'teacher';
    case Guardian = 'guardian';
    case Student = 'student';
}
