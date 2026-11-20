<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use Barryvdh\DomPDF\Facade\Pdf;
use Generator;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Writes a statement as CSV (streamed) or PDF.
 *
 * CSV: UTF-8 with a byte order mark (French-locale Excel and Sage / Ciel /
 * Tompro read the accents), the separator and the decimal mark of the
 * settings (`;` and `,` by default), CRLF line ends, a field quoted when it
 * holds the separator, a quote or a line break. A text that begins with = + - @
 * is written with a leading apostrophe so a spreadsheet never runs it. The
 * "écritures" file is always dated YYYYMMDD (FEC layout) whatever the setting.
 */
class ReportExporter
{
    public const PDF_MAX_ROWS = 20000;

    public function __construct(private readonly AccountingSettings $settings) {}

    /**
     * @param  array<string, mixed>  $definition  AccountingReports::definition()
     */
    public function csv(array $definition, ReportFilters $filters): StreamedResponse
    {
        $separator = $this->choice('csv_separator', AccountingSettings::SEPARATORS, ';');
        $decimal = $this->choice('csv_decimal', AccountingSettings::DECIMALS, ',');
        $dateFormat = ($definition['fec'] ?? false) ? 'Ymd' : $this->choice('csv_date_format', AccountingSettings::DATE_FORMATS, 'd/m/Y');

        $response = new StreamedResponse(function () use ($definition, $filters, $separator, $decimal, $dateFormat): void {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fwrite($out, $this->line($definition['headers'], $separator));

            /** @var Generator $rows */
            $rows = $definition['rows'];

            foreach ($rows as $row) {
                fwrite($out, $this->line($this->cells($row['cells'], $definition, $filters->currency, $decimal, $dateFormat), $separator));
            }

            $total = $rows->getReturn();

            if (is_array($total)) {
                fwrite($out, $this->line($this->cells($total, $definition, $filters->currency, $decimal, $dateFormat), $separator));
            }

            fclose($out);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$this->filename($definition, $filters, 'csv').'"');
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    /**
     * @param  array<string, mixed>  $definition
     *
     * @throws AccountingException when the statement is too long for a PDF (use the CSV)
     */
    public function pdf(array $definition, ReportFilters $filters): Response
    {
        $decimal = $this->choice('csv_decimal', AccountingSettings::DECIMALS, ',');
        $dateFormat = $this->choice('csv_date_format', AccountingSettings::DATE_FORMATS, 'd/m/Y');
        $rows = [];

        /** @var Generator $generator */
        $generator = $definition['rows'];

        foreach ($generator as $row) {
            if (count($rows) >= self::PDF_MAX_ROWS) {
                throw new AccountingException('too_large');
            }

            $rows[] = ['cells' => $this->cells($row['cells'], $definition, $filters->currency, $decimal, $dateFormat, true), 'style' => $row['style']];
        }

        $total = $generator->getReturn();

        $pdf = Pdf::setOption(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false])->loadView('accounting.report', [
            'title' => $definition['title'],
            'subtitle' => $this->subtitle($filters),
            'headers' => $definition['headers'],
            'money' => $definition['money'],
            'rows' => $rows,
            'total' => is_array($total) ? $this->cells($total, $definition, $filters->currency, $decimal, $dateFormat, true) : null,
            'generatedAt' => Carbon::now()->format('d/m/Y H:i'),
        ])->setPaper('a4', 'landscape');

        return $pdf->download($this->filename($definition, $filters, 'pdf'));
    }

    /**
     * @param  list<mixed>  $cells
     * @param  array<string, mixed>  $definition
     * @return list<string>
     */
    private function cells(array $cells, array $definition, string $currency, string $decimal, string $dateFormat, bool $grouped = false): array
    {
        $out = [];

        foreach ($cells as $index => $cell) {
            if (is_int($cell) && in_array($index, $definition['money'], true)) {
                $text = AccountingMoney::format($cell, $currency, $decimal);
                $out[] = $grouped ? $this->group($text, $decimal) : $text;
            } elseif (is_string($cell) && in_array($index, $definition['dates'], true) && preg_match('/^\d{4}-\d{2}-\d{2}/', $cell) === 1) {
                $out[] = Carbon::parse($cell)->format($dateFormat);
            } else {
                $out[] = $cell === null ? '' : (string) $cell;
            }
        }

        return $out;
    }

    private function group(string $amount, string $decimal): string
    {
        $parts = explode($decimal, $amount, 2);
        $sign = str_starts_with($parts[0], '-') ? '-' : '';
        $integer = strrev(trim(chunk_split(strrev(ltrim($parts[0], '-')), 3, ' ')));

        return $sign.$integer.(isset($parts[1]) ? $decimal.$parts[1] : '');
    }

    /**
     * @param  list<string>  $cells
     */
    private function line(array $cells, string $separator): string
    {
        $fields = array_map(function (string $cell) use ($separator): string {
            if ($cell !== '' && in_array($cell[0], ['=', '+', '@', "\t", "\r"], true)) {
                $cell = "'".$cell;
            } elseif (preg_match('/^-(?!\d+([.,]\d+)?$)/', $cell) === 1) {
                $cell = "'".$cell;
            }

            if (str_contains($cell, $separator) || str_contains($cell, '"') || str_contains($cell, "\n") || str_contains($cell, "\r")) {
                return '"'.str_replace('"', '""', $cell).'"';
            }

            return $cell;
        }, $cells);

        return implode($separator, $fields)."\r\n";
    }

    /**
     * @param  list<string>  $allowed
     */
    private function choice(string $key, array $allowed, string $default): string
    {
        $value = $this->settings->get($key);

        return is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }

    private function subtitle(ReportFilters $f): string
    {
        $parts = [
            $f->from !== null || $f->to !== null
                ? 'Période du '.($f->from?->format('d/m/Y') ?? '…').' au '.($f->to?->format('d/m/Y') ?? '…')
                : 'Toutes les périodes',
            'Devise : '.$f->currency,
        ];

        if ($f->journal !== null) {
            $parts[] = 'Journal : '.$f->journal;
        }

        if ($f->includeDrafts) {
            $parts[] = 'brouillons inclus';
        }

        return implode(' — ', $parts);
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function filename(array $definition, ReportFilters $f, string $extension): string
    {
        $period = ($f->from?->format('Ymd') ?? 'debut').'-'.($f->to?->format('Ymd') ?? 'fin');

        return sprintf('comptabilite-%s-%s.%s', $definition['id'], $period, $extension);
    }
}
