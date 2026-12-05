<?php

namespace App\Policies;

use App\Enums\PlatformRole;
use App\Models\ExcelImport;
use App\Models\User;

/**
 * Excel imports: the owner and central content editors upload, check and import (business roles table).
 */
class ExcelImportPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isBuilder($user);
    }

    public function view(User $user, ExcelImport $import): bool
    {
        return $this->isBuilder($user);
    }

    public function create(User $user): bool
    {
        return $this->isBuilder($user);
    }

    public function update(User $user, ExcelImport $import): bool
    {
        return $this->isBuilder($user);
    }

    public function delete(User $user, ExcelImport $import): bool
    {
        return $this->isBuilder($user);
    }

    private function isBuilder(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::CentralContentEditor);
    }
}
