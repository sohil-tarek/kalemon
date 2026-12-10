<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Queries\AuditLogQuery;
use Illuminate\Support\Str;

/**
 * One audit event for the school page. The sentence is NOT stored or sent as the main text: the
 * client conjugates it from `action_key` + `params` + `actor.gender` («غيّرت منى» / «استورد
 * طارق»). `sentence` is only a neutral fallback in the request language.
 */
class SchoolAuditPresenter
{
    /** Values that have a label (policies) → where the label lives. */
    private const VALUE_LABELS = [
        'school.badge_policy_changed' => 'school_badges.upload_policies.',
        'school.certificate_policy_changed' => 'school_badges.issue_policies.',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function row(AuditLog $log): array
    {
        $metadata = $log->metadata ?? [];
        $before = $metadata['before'] ?? null;
        $after = $metadata['after'] ?? null;
        $params = ['target' => $log->target_label];

        foreach ($metadata as $key => $value) {
            if (! in_array($key, ['before', 'after'], true) && (is_scalar($value) || $value === null)) {
                $params[$key] = $value;
            }
        }
        if (isset(self::VALUE_LABELS[$log->action]) && is_string($before) && is_string($after)) {
            $params['from'] = __(self::VALUE_LABELS[$log->action].$before);
            $params['to'] = __(self::VALUE_LABELS[$log->action].$after);
        }

        $actor = $log->actor;

        return [
            'type' => 'audit-events',
            'id' => (string) $log->id,
            'attributes' => [
                'occurred_at' => $log->occurred_at?->toIso8601String(),
                'actor' => $actor === null
                    ? ['type' => 'system', 'id' => null, 'name' => __('audit.system'), 'gender' => null, 'avatar_initial' => null]
                    : ['type' => 'user', 'id' => $actor->id, 'name' => $actor->name, 'gender' => $actor->gender, 'avatar_initial' => mb_substr(trim((string) preg_replace('/^(أ|د|م)\.\s*/u', '', $actor->name)), 0, 1)],
                'category' => $log->school_category,
                'action_key' => $log->action,
                'params' => $params,
                'entity' => $log->target_type === null ? null : ['type' => AuditLogQuery::targetKind($log->target_type), 'id' => $log->target_id, 'label' => $log->target_label],
                'before' => $before,
                'after' => $after,
                'sentence' => AuditLogQuery::sentence($log),
            ],
        ];
    }

    /**
     * The neutral fallback sentence template of an action, with :actor / :target placeholders.
     */
    public static function template(string $key): string
    {
        return (string) __('audit.'.$key);
    }

    public static function slug(string $key): string
    {
        return Str::after($key, 'school.');
    }
}
