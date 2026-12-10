<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use App\Models\Certificate;
use App\Services\Reports\ReportExporter;
use Mpdf\Mpdf;

/**
 * Draws a certificate from its own snapshot (never the school's current template), as HTML and,
 * when mpdf/mpdf is installed, as an A4 landscape PDF (503 PDF_NOT_AVAILABLE otherwise).
 */
class CertificateRenderer
{
    public function html(Certificate $c): string
    {
        $t = $c->template;
        $colors = $t['colors'] ?? CertificateTemplate::PALETTES['navy_gold'];
        $e = fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $signatures = implode('', array_map(
            fn (array $s): string => '<td class="sig"><div class="line"></div><div>'.$e($s['title'] ?? '').'</div><div class="name">'.$e($s['name'] ?? '').'</div></td>',
            $t['signatories'] ?? [],
        ));

        return '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>'.$e($c->title).'</title><style>'
            .'body{font-family:sans-serif;margin:0;background:'.$colors['background'].';color:'.$colors['primary'].'}'
            .'.frame{border:6px double '.$colors['accent'].';margin:24px;padding:40px;text-align:center}'
            .'h1{font-size:30pt;margin:8px 0;color:'.$colors['primary'].'}'
            .'.school{font-size:14pt;color:'.$colors['accent'].'}'
            .'.student{font-size:26pt;font-weight:bold;margin:18px 0}'
            .'.desc{font-size:14pt;margin:10px 0 24px}'
            .'.date{font-size:11pt;color:#555}'
            .'table{width:100%;margin-top:40px}.sig{width:50%;text-align:center;font-size:11pt}'
            .'.line{border-top:1px solid '.$colors['primary'].';width:60%;margin:0 auto 6px}.name{font-weight:bold}'
            .'</style></head><body><div class="frame">'
            .'<div class="school">'.$e($t['school_display_name'] ?? '').'</div>'
            .'<h1>'.$e($c->title).'</h1>'
            .'<div>'.$e($t['attestation'] ?? '').'</div>'
            .'<div class="student">'.$e($c->student_name).'</div>'
            .'<div class="desc">'.$e($c->description).'</div>'
            .'<div class="date">'.$e($c->issued_at?->format('Y-m-d')).'</div>'
            .'<table><tr>'.$signatures.'</tr></table>'
            .'</div></body></html>';
    }

    public function pdf(Certificate $c): string
    {
        if (! ReportExporter::pdfAvailable()) {
            throw BusinessRuleException::make('PDF_NOT_AVAILABLE', 503);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'directionality' => 'rtl',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'tempDir' => storage_path('app/mpdf'),
        ]);
        $mpdf->WriteHTML($this->html($c));

        return $mpdf->Output('', 'S');
    }

    public static function filename(Certificate $c): string
    {
        return 'certificate-'.$c->id.'.pdf';
    }
}
