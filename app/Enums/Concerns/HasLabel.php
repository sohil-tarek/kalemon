<?php

namespace App\Enums\Concerns;

use Illuminate\Support\Str;

/**
 * Translated labels for string-backed enums.
 *
 * Labels live in lang/{locale}/enums.php under the snake_case enum name,
 * e.g. enums.institution_status.trial.
 */
trait HasLabel
{
    /**
     * The translated, human-readable label for this case.
     */
    public function label(): string
    {
        return __('enums.'.Str::snake(class_basename(self::class)).'.'.$this->value);
    }

    /**
     * All backing values, e.g. for `Rule::in()` or `Rule::enum()` hints.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Every case as a value => label map, used by GET /enums.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
