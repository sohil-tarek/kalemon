<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin User
 */
class UserResource extends JsonApiResource
{
    /**
     * `type` and `id` are reserved by JSON:API, so the user type is exposed as `account_type`.
     *
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'name' => $this->name,
            'email' => $this->email,
            'gender' => $this->gender,
            'account_type' => $this->type->value,
            'account_type_label' => $this->type->label(),
            'platform_role' => $this->platform_role?->value,
            'platform_role_label' => $this->platform_role?->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'locale' => $this->locale,
            'two_factor_enabled' => $this->hasTwoFactorEnabled(),
            'last_active_at' => $this->last_active_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * What the current user may do with this account, so the UI can show or hide buttons.
     *
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        $viewer = $request->user();

        if ($viewer === null || ! $viewer->isPlatformUser() || ! $this->isPlatformUser()) {
            return [];
        }

        return ['can' => [
            'update' => $viewer->can('update', $this->resource),
            'suspend' => $viewer->can('suspend', $this->resource),
            'activate' => $viewer->can('activate', $this->resource),
            'resend_invitation' => $viewer->can('resendInvitation', $this->resource),
        ]];
    }
}
