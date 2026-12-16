<?php

namespace App\Http\Controllers;

use App\Support\BareqLessonPlayer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class BareqLessonPreviewController extends Controller
{
    public function __invoke(string $activity): Response
    {
        abort_unless(BareqLessonPlayer::accepts($activity), 404);

        $shell = Cache::get('bareq-lesson-player-shell');

        if (! is_string($shell) || $shell === '') {
            $shell = $this->fetchShell();

            if ($shell !== '') {
                Cache::put('bareq-lesson-player-shell', $shell, 3600);
            }
        }

        return response($shell !== '' ? $shell : $this->fallback($activity), 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    private function fetchShell(): string
    {
        try {
            $response = Http::timeout(8)->get(BareqLessonPlayer::ORIGIN.'/');
        } catch (ConnectionException) {
            return '';
        }

        if (! $response->successful()) {
            return '';
        }

        return BareqLessonPlayer::rewrite($response->body());
    }

    private function fallback(string $activity): string
    {
        $videos = [
            'E02' => BareqLessonPlayer::ORIGIN.'/media/video7/E02.mp4',
            'E07' => BareqLessonPlayer::ORIGIN.'/media/video7/E07.mp4',
            'E12' => BareqLessonPlayer::ORIGIN.'/media/video7/E12.mp4',
            'E13' => BareqLessonPlayer::ORIGIN.'/media/video7/E13.mp4',
        ];
        $src = $videos[$activity] ?? null;
        $player = $src === null
            ? ''
            : '<video controls src="'.e($src).'" style="width:100%"></video>';

        return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>'
            .e($activity)
            .'</title></head><body>'
            .$player
            .'<p>تعذّر تحميل النشاط.</p></body></html>';
    }
}
