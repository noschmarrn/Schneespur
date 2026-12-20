<?php

namespace App\Services;

use App\Models\User;
use App\Models\WorkShift;
use App\Services\Format\Formatter;
use App\Services\Pdf\PdfRendererRegistry;
use App\Support\CsvCell;
use App\Support\LocalDay;
use App\Support\ShiftWorkTime;
use App\Support\WorkTime;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Response;
use League\Csv\ByteSequence;
use League\Csv\Writer;

/** Schichten mit Pausen und Arbeitszeit als CSV oder PDF, ohne Kunden und Preise. Ungültige Daten zählen wie leere. */
class ShiftExportService
{
    /** Mehr sprengt beim PDF-Aufbau die 128 MB und 30 Sekunden einfacher Webhoster. */
    public const PDF_MAX_SHIFTS = 500;

    public function __construct(private readonly PdfRendererRegistry $renderers) {}

    /** @param array<int> $driverIds */
    public function csv(array $driverIds, ?string $from, ?string $to): string
    {
        $csv = Writer::createFromString();
        $csv->addFormatter(CsvCell::escapeRow(...));
        $csv->setOutputBOM(ByteSequence::BOM_UTF8);
        $csv->setDelimiter(app(Formatter::class)->csvDelimiter());
        $csv->insertOne([
            __('export.csv_col_date'),
            __('export.csv_col_driver'),
            __('export.csv_col_start'),
            __('export.csv_col_end'),
            __('export.shift_col_break_times'),
            __('export.shift_col_break_minutes'),
            __('me.breaks_deducted'),
            __('me.work_time').' (h:mm)',
            __('export.shift_col_work_decimal'),
            __('export.shift_col_note'),
        ]);

        [$fromUtc, $toUtc] = LocalDay::range($from, $to);

        // Ein Fahrer nach dem anderen: so liegen nie alle Schichten des Betriebs im Speicher.
        foreach ($driverIds as $driverId) {
            $name = User::withAnonymized()->findOrFail($driverId)->displayName();
            $rows = WorkTime::forDriver($driverId, $fromUtc, $toUtc);
            $this->shifts($rows);

            foreach ($rows as $row) {
                $shift = $row->shift;
                // Uhrzeit und Dezimalzahl aus denselben gerundeten Minuten, sonst stünde 08:30 neben 8,49.
                $minutes = self::minutes($row->workSeconds);
                $csv->insertOne([
                    format_date($shift->started_at),
                    $name,
                    format_time($shift->started_at),
                    self::end($row),
                    self::breaks($row, '-'),
                    $row->running ? '' : (string) self::minutes($row->breakSeconds),
                    $row->running ? '' : (string) self::minutes($row->deductedSeconds),
                    $row->running ? '' : sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60),
                    $row->running ? '' : format_number($minutes / 60, 2),
                    self::note($row),
                ]);
            }
        }

        return $csv->toString();
    }

    public function tooLargeForPdf(User $driver, ?string $from, ?string $to): bool
    {
        [$fromUtc, $toUtc] = LocalDay::range($from, $to);

        return WorkShift::where('user_id', $driver->id)
            ->when($fromUtc, fn ($q) => $q->where('started_at', '>=', $fromUtc))
            ->when($toUtc, fn ($q) => $q->where('started_at', '<', $toUtc))
            ->count() > self::PDF_MAX_SHIFTS;
    }

    public function pdf(User $driver, ?string $from, ?string $to): string
    {
        [$fromUtc, $toUtc] = LocalDay::range($from, $to);
        $rows = WorkTime::forDriver($driver->id, $fromUtc, $toUtc);
        $this->shifts($rows)->load('breakChanges.user');

        return $this->renderers->resolve()->render('pdf.shift-report', [
            'driver' => $driver,
            'from' => $fromUtc,
            'to' => $toUtc?->copy()->subSecond(),
            'rows' => $rows,
            'totals' => WorkTime::totals($rows),
        ], [
            'orientation' => 'landscape',
            'footer' => [
                'left' => __('job.pdf_generated_at', ['date' => format_datetime(now())]),
                'right' => __('export.shift_title'),
            ],
        ]);
    }

    /** @param array<int> $driverIds */
    public function download(string $format, array $driverIds, ?User $driver, ?string $from, ?string $to): Response
    {
        return new Response(
            $format === 'pdf' ? $this->pdf($driver, $from, $to) : $this->csv($driverIds, $from, $to),
            200,
            [
                'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$this->filename($format, $driver, $from, $to).'"',
            ],
        );
    }

    private function filename(string $format, ?User $driver, ?string $from, ?string $to): string
    {
        [$fromUtc, $toUtc] = LocalDay::range($from, $to);

        return implode('-', array_filter([
            str(__('export.shift_title'))->slug(),
            $fromUtc ? $from : null,
            $toUtc ? $to : null,
            $driver ? str($driver->displayName())->slug() : null,
        ], filled(...))).'.'.$format;
    }

    public static function minutes(int $seconds): int
    {
        return (int) round($seconds / 60);
    }

    public static function end(ShiftWorkTime $row): string
    {
        return $row->running ? __('me.running') : self::moment($row->shift->ended_at, $row->shift->started_at);
    }

    /** Alle Pausen der Schicht, bezahlte gekennzeichnet. */
    public static function breaks(ShiftWorkTime $row, string $dash): string
    {
        $shiftStart = $row->shift->started_at;

        return $row->shift->breaks->map(function ($break) use ($row, $dash, $shiftStart) {
            [$start, $end] = [$break->started_at, $break->ended_at];

            return self::moment($start, $shiftStart)
                .$dash.($end ? self::moment($end, $start) : __($row->running ? 'me.running' : 'me.no_end'))
                .($row->isPaidBreak($break) ? ' ('.__('me.break_paid').')' : '');
        })->implode(', ');
    }

    public static function note(ShiftWorkTime $row): string
    {
        return implode(', ', array_filter([
            $row->shift->is_manual ? __('me.manual') : '',
            $row->contained ? __('me.contained') : '',
            $row->shift->break_changes_exists ? __('export.shift_breaks_changed') : '',
        ]));
    }

    /** Das Datum steht nur dabei, wenn der Tag gegenüber der Angabe davor wechselt. */
    private static function moment(CarbonInterface $moment, CarbonInterface $previous): string
    {
        return format_date($moment) === format_date($previous) ? format_time($moment) : format_datetime($moment);
    }

    /**
     * Die Schichten der Zeilen, mit der Angabe für note(), ob Pausen geändert wurden.
     *
     * @param  list<ShiftWorkTime>  $rows
     */
    private function shifts(array $rows): Collection
    {
        return (new Collection(array_column($rows, 'shift')))->loadExists('breakChanges');
    }
}
