<?php

namespace App\Support;

/**
 * The four categories of the school audit page (سجل التدقيق), worked out from the action key
 * when the row is written. Any action without a person behind it is «النظام».
 */
class SchoolAuditCategory
{
    public const POLICY_SETTINGS = 'policy_settings';

    public const USERS_IMPORT = 'users_import';

    public const GROUPS_LEARNING = 'groups_learning';

    public const SYSTEM = 'system';

    public const ALL = [self::POLICY_SETTINGS, self::USERS_IMPORT, self::GROUPS_LEARNING, self::SYSTEM];

    /** First matching pattern wins (on the key without the "school." prefix). */
    private const RULES = [
        '/_policy_changed$|^certificate_(types|template)_changed$|^staff_(role|scope|permissions)_changed$|^report_|^audit_|^badge_|^settings_|^roles_/' => self::POLICY_SETTINGS,
        '/^group|^certificate|^students_moved$|^teacher_supervisor_changed$|^lesson_|^learning_mode_|^supervisor_/' => self::GROUPS_LEARNING,
        '/^(student|teacher|staff|parent|guardian)s?_/' => self::USERS_IMPORT,
    ];

    public static function for(string $action, ?int $actorId): string
    {
        if ($actorId === null) {
            return self::SYSTEM;
        }

        $key = str_starts_with($action, 'school.') ? substr($action, 7) : $action;
        foreach (self::RULES as $pattern => $category) {
            if (preg_match($pattern, $key) === 1) {
                return $category;
            }
        }

        return self::POLICY_SETTINGS;
    }
}
