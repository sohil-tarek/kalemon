<?php

namespace App\Support;

/**
 * The review player at bareq-l1.bareq.me refuses to be framed (X-Frame-Options: SAMEORIGIN).
 * The lesson page iframes a same-origin copy of that player instead, one activity per address.
 */
final class BareqLessonPlayer
{
    public const ORIGIN = 'https://bareq-l1.bareq.me';

    public const PUBLIC_BASE = 'https://kalemon.almotahidaeducation.com';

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
     * The lesson API stores a site path. Clients need the public host in front of it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withPublicUrl(array $data): array
    {
        $url = $data['url'] ?? null;

        if (is_string($url) && str_starts_with($url, '/lesson-preview/')) {
            $data['url'] = self::PUBLIC_BASE.$url;
        }

        return $data;
    }

    /**
     * The player page shipped with the app. The live host blocks this server from
     * downloading it, which left only the video activities with something to show.
     */
    public static function shell(): string
    {
        $path = resource_path('bareq/player.html');

        if (! is_file($path)) {
            return '';
        }

        $html = file_get_contents($path);

        return is_string($html) ? self::contentOnly($html) : '';
    }

    /**
     * The player script fills #content. The preview shows that section alone.
     */
    public static function contentOnly(string $html): string
    {
        if (str_contains($html, 'id="kalemon-content-only"')) {
            return $html;
        }

        $css = <<<'CSS'
<style id="kalemon-content-only">
html, body { margin: 0; height: 100%; background: #fff; overflow: hidden; }
.skip, header.hdr, footer.footer, nav.menu, .menu-scrim, #plan, #mastery { display: none !important; }
.page-root, main.lesson, .lesson-grid, :root[data-theme="8"] .lesson-grid {
  display: block !important; width: 100% !important; max-width: none !important;
  height: 100% !important; margin: 0 !important; padding: 0 !important;
}
#content.content {
  display: block !important; width: 100% !important; height: 100vh !important; height: 100dvh !important;
  min-height: 0 !important; margin: 0 !important; aspect-ratio: auto !important;
}
</style>
CSS;

        $rewritten = preg_replace('/<\/head>/', $css.'</head>', $html, 1);

        return is_string($rewritten) ? $rewritten : $html;
    }

    /**
     * Drop the login gate and keep styles, scripts and media on the player host.
     */
    public static function rewrite(string $html): string
    {
        $rewritten = preg_replace('#<script[^>]+src="js/auth\.js"[^>]*>\s*</script>#', '', $html);
        $html = is_string($rewritten) ? $rewritten : $html;

        $rewritten = preg_replace(
            '#<script>\(function\(\)\{function c\(\)\{var b=a\.contentDocument.*?</script>#s',
            '',
            $html,
        );
        $html = is_string($rewritten) ? $rewritten : $html;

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
