<?php

namespace App\Support;

use App\Models\Institution;
use App\Models\LearnerGroup;

/**
 * The school's certificate template (قالب الشهادات) and the snapshot stored with every
 * certificate when it is issued (colors, the school's printed name, the two signatories).
 */
class CertificateTemplate
{
    public const SCHEMES = ['navy_gold', 'bariq', 'school'];

    /** Printed colors per scheme. «ألوان المدرسة» falls back to navy & gold until school settings exist. */
    public const PALETTES = [
        'navy_gold' => ['primary' => '#1F2A44', 'accent' => '#C9A227', 'background' => '#FFFDF7'],
        'bariq' => ['primary' => '#0E7C66', 'accent' => '#F2A541', 'background' => '#F7FCFA'],
        'school' => ['primary' => '#1F2A44', 'accent' => '#C9A227', 'background' => '#FFFFFF'],
    ];

    /**
     * The school's template with defaults filled in.
     *
     * @return array<string, mixed>
     */
    public static function of(Institution $school): array
    {
        $saved = $school->certificate_template ?? [];

        return [
            'color_scheme' => $saved['color_scheme'] ?? 'navy_gold',
            'school_display_name' => $saved['school_display_name'] ?? $school->name,
            'signatory_1' => self::signatory($saved['signatory_1'] ?? null, ['title' => __('school_badges.template.principal', [], 'ar'), 'name' => null, 'source' => 'custom']),
            'signatory_2' => self::signatory($saved['signatory_2'] ?? null, ['title' => __('school_badges.template.group_teacher', [], 'ar'), 'name' => null, 'source' => 'group_teacher']),
        ];
    }

    /**
     * What is printed on one certificate, frozen at issue time.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(Institution $school, ?LearnerGroup $group): array
    {
        $template = self::of($school);
        $teacher = $group?->leadTeacher()?->user?->name;
        $resolve = fn (array $s): array => [
            'title' => $s['title'],
            'name' => $s['source'] === 'group_teacher' ? $teacher : $s['name'],
        ];

        return [
            'color_scheme' => $template['color_scheme'],
            'colors' => self::PALETTES[$template['color_scheme']] ?? self::PALETTES['navy_gold'],
            'school_display_name' => $template['school_display_name'],
            'attestation' => __('school_badges.template.attestation', ['school' => $template['school_display_name']], 'ar'),
            'signatories' => [$resolve($template['signatory_1']), $resolve($template['signatory_2'])],
            'course_logo' => null,
            'school_logo' => SchoolLogo::present($school)['url'],
            'settings_version' => (int) $school->settings_version,
        ];
    }

    /**
     * Keep a printed name that still copies the school name in step with a rename.
     * A name the school typed itself is left as it is.
     */
    public static function renameSchool(Institution $school, string $from, string $to): void
    {
        $saved = $school->certificate_template ?? [];

        if (($saved['school_display_name'] ?? null) === $from) {
            $saved['school_display_name'] = $to;
            $school->certificate_template = $saved;
        }
    }

    /**
     * @param  array<string, mixed>|null  $value
     * @param  array<string, mixed>  $default
     * @return array{title: string, name: ?string, source: string}
     */
    private static function signatory(?array $value, array $default): array
    {
        return [
            'title' => (string) ($value['title'] ?? $default['title']),
            'name' => $value['name'] ?? $default['name'],
            'source' => in_array($value['source'] ?? null, ['custom', 'group_teacher'], true) ? $value['source'] : $default['source'],
        ];
    }
}
