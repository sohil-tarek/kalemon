<?php

namespace App\Enums;

/**
 * The API audience a Sanctum token may call (`abilities:platform` etc.).
 */
enum TokenAudience: string
{
    case Platform = 'platform';
    case School = 'school';
    case Learner = 'learner';

    public static function forUserType(UserType $type): self
    {
        return match ($type) {
            UserType::Platform => self::Platform,
            UserType::School => self::School,
            UserType::Learner, UserType::Guardian => self::Learner,
        };
    }
}
