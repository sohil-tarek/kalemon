<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Services\Portal\Imports\TeacherImporter;

/**
 * Teachers from a file: the same upload → validate → commit flow as students.
 */
class TeacherImportController extends StudentImportController
{
    public function __construct(TeacherImporter $importer)
    {
        $this->importer = $importer;
    }
}
