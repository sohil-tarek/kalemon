<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A download or share of a certificate (feeds the KPIs and the certificate's status).
 */
#[Fillable(['certificate_id', 'event', 'actor_id', 'actor_type', 'occurred_at'])]
class CertificateEvent extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
