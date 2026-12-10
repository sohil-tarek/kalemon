<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Services\Portal\Imports\StaffImporter;

/**
 * Staff from a file: the same upload → validate → commit flow. Never grants permissions or the
 * principal role.
 */
class StaffImportController extends StudentImportController
{
    public function __construct(StaffImporter $importer)
    {
        $this->importer = $importer;
    }
}
