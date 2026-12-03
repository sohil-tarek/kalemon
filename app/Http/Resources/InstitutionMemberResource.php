<?php

namespace App\Http\Resources;

use App\Models\InstitutionMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin InstitutionMember
 */
class InstitutionMemberResource extends JsonApiResource
{
    /**
     * @var array<string, class-string>
     */
    public $relationships = [
        'user' => UserResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'role' => $this->role->value,
            'role_label' => $this->role->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
