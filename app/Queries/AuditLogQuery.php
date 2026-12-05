<?php

namespace App\Queries;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * The audit-log screen and its CSV export (سجل التدقيق): newest first, filtered by category,
 * action, actor, target, date range and label text.
 */
class AuditLogQuery
{
    /**
     * @return QueryBuilder<AuditLog>
     */
    public function build(Request $request): QueryBuilder
    {
        return QueryBuilder::for(AuditLog::query()->with('actor:id,name'), $request)
            ->allowedFilters(
                AllowedFilter::exact('category'),
                AllowedFilter::exact('action'),
                AllowedFilter::exact('actor_id'),
                AllowedFilter::exact('target_id'),
                AllowedFilter::callback('target_type', fn (Builder $query, mixed $value) => $query->whereIn('target_type', array_map(
                    fn (string $kind): string => self::targetClass($kind), (array) $value,
                ))),
                AllowedFilter::callback('from', fn (Builder $query, mixed $value) => $query->where('occurred_at', '>=', $this->date($value)->startOfDay())),
                AllowedFilter::callback('to', fn (Builder $query, mixed $value) => $query->where('occurred_at', '<=', $this->date($value)->endOfDay())),
                AllowedFilter::callback('search', fn (Builder $query, mixed $value) => $query->whereLike('target_label', '%'.(is_array($value) ? implode(',', $value) : $value).'%')),
            )
            ->allowedSorts('occurred_at')
            ->defaultSort('-occurred_at', '-id');
    }

    /**
     * One readable sentence for a log row, e.g. "سارة نشرت الدرس المستويات › L1 › صوت الباء".
     */
    public static function sentence(AuditLog $log): string
    {
        $actor = $log->actor?->name ?? __('audit.system');
        $key = 'audit.'.$log->action;

        return Lang::has($key)
            ? __($key, ['actor' => $actor, 'target' => $log->target_label ?? ''])
            : trim("{$actor} · {$log->action} · {$log->target_label}", ' ·');
    }

    /**
     * Short target kind for clients ("course", "excel_import"), from the stored class name.
     */
    public static function targetKind(?string $class): ?string
    {
        return $class === null ? null : Str::snake(class_basename($class));
    }

    public static function targetClass(string $kind): string
    {
        return 'App\\Models\\'.Str::studly($kind);
    }

    private function date(mixed $value): Carbon
    {
        try {
            return Carbon::parse(is_array($value) ? (string) reset($value) : (string) $value);
        } catch (\Throwable) {
            abort(400, 'Invalid date.');
        }
    }
}
