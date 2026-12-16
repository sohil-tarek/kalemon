<?php

namespace App\Support;

/**
 * The review player at bareq-l1.bareq.me refuses to be framed (X-Frame-Options: SAMEORIGIN).
 * The lesson page iframes a same-origin copy of that player instead, one activity per address.
 */
final class BareqLessonPlayer
{
    public const ORIGIN = 'https://bareq-l1.bareq.me';

    public static function accepts(string $code): bool
    {
        return preg_match('/^E(0[1-9]|1[0-6])$/', $code) === 1;
    }

    /**
     * Address the lesson editor puts in the activity iframe. The hash is what the player opens.
     */
    public static function path(string $code): string
    {
        return '/lesson-preview/'.$code.'#'.$code;
    }

    /**
     * Drop the login gate and keep styles, scripts and media on the player host.
     */
    public static function rewrite(string $html): string
    {
        $html = str_replace('<script src="js/auth.js"></script>', '', $html);

        if (! str_contains($html, '<base ')) {
            $rewritten = preg_replace(
                '/<head\b[^>]*>/',
                '$0<base href="'.self::ORIGIN.'/">',
                $html,
                1,
            );

            $html = is_string($rewritten) ? $rewritten : $html;
        }

        return $html;
    }
}
