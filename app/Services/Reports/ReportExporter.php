<?php

namespace App\Services\Reports;

use App\Exceptions\BusinessRuleException;
use App\Support\Xlsx\XlsxWriter;
use Mpdf\Mpdf;

/**
 * Turns a built report into an XLSX or PDF file. Both carry the filter line and the date, so the
 * file keeps its context. PDF needs the mpdf/mpdf package (Arabic shaping); without it PDF gives
 * 503 PDF_NOT_AVAILABLE. Exports run while the request waits: a report is at most a few hundred
 * rows (groups / teachers, never students), capped at MAX_ROWS.
 */
class ReportExporter
{
    public const MAX_ROWS = 5000;

    public static function pdfAvailable(): bool
    {
        return class_exists(Mpdf::class);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{content: string, mime: string, filename: string}
     */
    public function export(array $report, string $format): array
    {
        $name = $report['report_id'].'-'.now()->format('Y-m-d');
        [$headers, $rows] = $this->table($report);

        if ($format === 'pdf') {
            return ['content' => $this->pdf($report, $headers, $rows), 'mime' => 'application/pdf', 'filename' => "{$name}.pdf"];
        }

        $sheet = [
            [$report['title']],
            [$report['applied_filters_label']],
            [__('reports.generated_at', ['date' => now()->format('Y-m-d H:i')])],
            [],
            $headers,
            ...$rows,
        ];

        return [
            'content' => (new XlsxWriter)->build([mb_substr($report['title'], 0, 30) => $sheet]),
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'filename' => "{$name}.xlsx",
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{0: list<string>, 1: list<list<string|int|float|null>>}
     */
    public function table(array $report): array
    {
        $columns = $report['columns'];
        $headers = array_map(fn (array $c): string => $c['label'], $columns);
        $rows = array_map(
            fn (array $row): array => array_map(fn (array $c) => $this->cell($row[$c['key']] ?? null, $c['type']), $columns),
            array_slice($report['rows'], 0, self::MAX_ROWS),
        );

        return [$headers, $rows];
    }

    private function cell(mixed $value, string $type): string|int|float|null
    {
        if ($value === null) {
            return '—';
        }

        return match ($type) {
            'link_group', 'link_teacher', 'actor' => $value['name'] ?? '—',
            'count_pct' => $value['count'].' · '.$value['pct'].'%',
            'indicator_value' => $value['value'] === null ? '—' : ($value['unit'] === 'pct' ? $value['value'].'%' : $value['value']),
            'pct' => $value.'%',
            'mode' => __('school.modes.'.$value),
            'trend' => implode(' ، ', array_map(fn ($p) => $p ?? '—', $value)),
            default => is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     */
    private function pdf(array $report, array $headers, array $rows): string
    {
        if (! self::pdfAvailable()) {
            throw BusinessRuleException::make('PDF_NOT_AVAILABLE', 503);
        }

        $e = fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $html = '<style>body{font-family:sans-serif;font-size:11pt}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:6px;text-align:right}th{background:#f3f4f6}.meta{color:#555;font-size:9pt}</style>'
            .'<h2>'.$e($report['title']).'</h2>'
            .'<p class="meta">'.$e($report['applied_filters_label']).' — '.$e(__('reports.generated_at', ['date' => now()->format('Y-m-d H:i')])).'</p>'
            .'<table><thead><tr>'.implode('', array_map(fn ($h) => '<th>'.$e($h).'</th>', $headers)).'</tr></thead><tbody>'
            .implode('', array_map(fn (array $r) => '<tr>'.implode('', array_map(fn ($c) => '<td>'.$e($c).'</td>', $r)).'</tr>', $rows))
            .'</tbody></table>'
            .(isset($report['footnote']) ? '<p class="meta">'.$e($report['footnote']).'</p>' : '');

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'directionality' => 'rtl',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'tempDir' => storage_path('app/mpdf'),
        ]);
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }
}
