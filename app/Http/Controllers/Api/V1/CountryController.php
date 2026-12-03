<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CountryResource;
use App\Models\Country;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;

class CountryController extends Controller
{
    /**
     * All countries, sorted by name in the request's language.
     */
    public function __invoke(): AnonymousResourceCollection
    {
        $column = app()->getLocale() === 'ar' ? 'name_ar' : 'name_en';

        return CountryResource::collection(Country::query()->orderBy($column)->get());
    }
}
