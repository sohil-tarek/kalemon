<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Services\Portal\Imports\ParentImporter;

/**
 * Guardians from a file: the same upload → validate → commit flow.
 */
class ParentImportController extends StudentImportController
{
    public function __construct(ParentImporter $importer)
    {
        $this->importer = $importer;
    }
}
