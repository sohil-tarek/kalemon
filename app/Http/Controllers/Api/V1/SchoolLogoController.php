<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use App\Support\SchoolLogo;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a school's sanitized logo. The file name is the random stored name, not the upload.
 */
class SchoolLogoController extends Controller
{
    public function show(Institution $institution, string $file): Response
    {
        return SchoolLogo::response($institution, $file);
    }
}
