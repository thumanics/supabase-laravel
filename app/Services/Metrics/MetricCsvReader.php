<?php

namespace App\Services\Metrics;

use Generator;
use SplFileObject;

/**
 * Streaming reader for an operator's measurement file.
 *
 * The file is NEVER loaded in memory: the header is sniffed from the first
 * line, then rows are yielded one at a time through SplFileObject in READ_CSV
 * mode. A 20 000-row import costs one row of memory at a time.
 *
 * It is tolerant of what operators actually send: a UTF-8 BOM, `,`, `;` or tab
 * as a delimiter, and header names in any case or with spaces.
 */
class MetricCsvReader
{
    private const DELIMITERS = [',', ';', "\t"];

    private const BOM = "\u{FEFF}";

    private string $delimiter = ',';

    /**
     * Canonical column name => zero-based index in a row.
     *
     * @var array<string, int>
     */
    private array $columns = [];

    /**
     * Zero-based index of the header line inside the file.
     */
    private int $headerIndex = 0;

    public function __construct(private readonly string $path) {}

    public function delimiter(): string
    {
        return $this->delimiter;
    }

    /**
     * @return array<string, int>
     */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * Sniffs the delimiter and maps the header. Throws when the file cannot
     * become rows at all — the caller turns that into a `failed` import.
     *
     * @throws UnreadableMetricFileException
     */
    public function open(): void
    {
        if (! is_file($this->path) || ! is_readable($this->path)) {
            throw new UnreadableMetricFileException('The uploaded file could not be read.');
        }

        $handle = @fopen($this->path, 'r');

        if ($handle === false) {
            throw new UnreadableMetricFileException('The uploaded file could not be opened.');
        }

        $headerLine = false;
        $index = 0;

        while (($line = fgets($handle)) !== false) {
            if (trim($line) !== '') {
                $headerLine = $line;
                break;
            }
            $index++;
        }

        fclose($handle);

        if ($headerLine === false) {
            throw new UnreadableMetricFileException('The uploaded file is empty.');
        }

        $this->headerIndex = $index;
        $this->delimiter = $this->detectDelimiter($headerLine);
        $this->columns = $this->mapHeader(str_getcsv(rtrim($headerLine, "\r\n"), $this->delimiter, '"', '\\'));

        $required = ['measured_on', 'value'];
        $missing = array_values(array_diff($required, array_keys($this->columns)));

        if ($missing !== []) {
            throw new UnreadableMetricFileException(
                'The file is missing the mandatory column(s): '.implode(', ', $missing).'.'
            );
        }
    }

    /**
     * Data rows, keyed by canonical column name, with their 1-based line number
     * so a rejection can point the operator at the exact line of their file.
     *
     * @return Generator<int, array{0: int, 1: array<string, string>}>
     */
    public function rows(): Generator
    {
        $file = $this->newFileObject();

        foreach ($file as $index => $cells) {
            if ($index <= $this->headerIndex) {
                continue;
            }

            if (! is_array($cells) || $this->isBlank($cells)) {
                continue;
            }

            yield [$index + 1, $this->mapRow($cells)];
        }
    }

    /**
     * Cheap streaming pass used to refuse an oversized file before a single row
     * is written, so `max_rows` never leaves a half-imported series behind.
     */
    public function countDataRows(): int
    {
        $file = $this->newFileObject();
        $count = 0;

        foreach ($file as $index => $cells) {
            if ($index <= $this->headerIndex) {
                continue;
            }

            if (! is_array($cells) || $this->isBlank($cells)) {
                continue;
            }

            $count++;
        }

        return $count;
    }

    private function newFileObject(): SplFileObject
    {
        $file = new SplFileObject($this->path, 'r');
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);
        $file->setCsvControl($this->delimiter);

        return $file;
    }

    /**
     * @param  array<int, string|null>  $cells
     */
    private function isBlank(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * The winner is the candidate that splits the header into the most cells;
     * ties keep the earliest candidate, which makes a one-column file a comma
     * file rather than a tab file.
     */
    private function detectDelimiter(string $headerLine): string
    {
        $headerLine = rtrim($headerLine, "\r\n");
        $best = self::DELIMITERS[0];
        $bestCount = 0;

        foreach (self::DELIMITERS as $candidate) {
            $count = count(str_getcsv($headerLine, $candidate, '"', '\\'));

            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }

        return $best;
    }

    /**
     * @param  array<int, string|null>  $cells
     * @return array<string, int>
     */
    private function mapHeader(array $cells): array
    {
        $known = (array) config('assets.import.columns', []);
        $columns = [];

        foreach ($cells as $index => $cell) {
            $name = $this->normaliseHeaderCell((string) $cell);

            if ($name !== '' && in_array($name, $known, true) && ! isset($columns[$name])) {
                $columns[$name] = $index;
            }
        }

        return $columns;
    }

    private function normaliseHeaderCell(string $cell): string
    {
        $cell = str_replace(self::BOM, '', $cell);
        $cell = trim($cell, " \t\n\r\0\x0B\"'");
        $cell = strtolower($cell);

        return (string) preg_replace('/[\s\-]+/', '_', $cell);
    }

    /**
     * @param  array<int, string|null>  $cells
     * @return array<string, string>
     */
    private function mapRow(array $cells): array
    {
        $row = [];

        foreach ($this->columns as $name => $index) {
            $row[$name] = str_replace(self::BOM, '', trim((string) ($cells[$index] ?? '')));
        }

        return $row;
    }
}
