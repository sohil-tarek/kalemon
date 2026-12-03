<?php

namespace App\Services;

use App\Enums\InvitationStatus;
use App\Enums\InviteeType;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\Invitation;
use App\Notifications\InvitationNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Creates, resends and resolves invitation links (business rule 13).
 *
 * Only a SHA-256 hash of the token is stored; the plain token exists only in the email.
 */
class InvitationService
{
    /**
     * Invite someone. Any earlier pending invitation for the same person and target is revoked.
     */
    public function invite(
        string $email,
        InviteeType $inviteeType,
        ?Model $invitable = null,
        ?Institution $institution = null,
        ?int $invitedBy = null,
    ): Invitation {
        Invitation::query()
            ->where('email', $email)
            ->where('status', InvitationStatus::Pending)
            ->when($invitable, fn ($query) => $query->whereMorphedTo('invitable', $invitable))
            ->update(['status' => InvitationStatus::Revoked]);

        $token = $this->newToken();

        $invitation = Invitation::query()->create([
            'email' => $email,
            'invitee_type' => $inviteeType,
            'invitable_type' => $invitable?->getMorphClass(),
            'invitable_id' => $invitable?->getKey(),
            'institution_id' => $institution?->getKey(),
            'token_hash' => $this->hash($token),
            'status' => InvitationStatus::Pending,
            'expires_at' => now()->addDays(config('kalemon.invitation_ttl_days')),
            'last_sent_at' => now(),
            'invited_by' => $invitedBy ?? request()->user()?->getKey(),
        ]);

        $this->send($invitation, $token);

        return $invitation;
    }

    /**
     * Send a fresh link (new token, new 7-day window).
     */
    public function resend(Invitation $invitation): Invitation
    {
        if ($invitation->status === InvitationStatus::Accepted) {
            throw BusinessRuleException::make('INVITATION_USED');
        }

        $token = $this->newToken();

        $invitation->forceFill([
            'token_hash' => $this->hash($token),
            'status' => InvitationStatus::Pending,
            'expires_at' => now()->addDays(config('kalemon.invitation_ttl_days')),
            'last_sent_at' => now(),
            'resent_count' => $invitation->resent_count + 1,
        ])->save();

        $this->send($invitation, $token);

        return $invitation;
    }

    /**
     * Find the pending invitation for a plain token, or explain why it cannot be used.
     */
    public function findUsable(string $token): Invitation
    {
        $invitation = Invitation::query()->where('token_hash', $this->hash($token))->firstOrFail();

        if ($invitation->status === InvitationStatus::Accepted) {
            throw BusinessRuleException::make('INVITATION_USED', 410);
        }

        if ($invitation->status !== InvitationStatus::Pending || $invitation->isExpired()) {
            if ($invitation->status === InvitationStatus::Pending) {
                $invitation->forceFill(['status' => InvitationStatus::Expired])->save();
            }

            throw BusinessRuleException::make('INVITATION_EXPIRED', 410);
        }

        return $invitation;
    }

    private function send(Invitation $invitation, string $token): void
    {
        Notification::route('mail', $invitation->email)
            ->notify(new InvitationNotification($token, $invitation->invitee_type, $invitation->expires_at));
    }

    private function newToken(): string
    {
        return Str::random(64);
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
