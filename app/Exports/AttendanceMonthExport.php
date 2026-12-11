<?php

namespace App\Exports;

use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * One month of attendance as the owner sees it on screen: a row per employee,
 * a column per day, the three totals, and below the grid every mark the admin
 * set or noted, with who set it and when.
 *
 * It deliberately does NOT implement WithCustomValueBinder. The project's own
 * App\Support\SafeExcelValueBinder is the application-wide default (set in
 * AppServiceProvider), and declaring a binder here would replace it for every
 * column - an employee name or a note starting with "=" would then reach the
 * owner's Excel as a live formula.
 *
 * It sits in app/Exports rather than beside the others in app/Http/Exports:
 * that folder is a composer `classmap` entry, so a class added there is
 * invisible until `composer dump-autoload` runs, while App\Exports resolves
 * through the `App\` PSR-4 prefix straight away - on a fresh checkout and on
 * the server alike.
 */
class AttendanceMonthExport implements FromArray, WithHeadings
{
    public function __construct(private readonly array $sheet)
    {
    }

    public function headings(): array
    {
        $month = Carbon::createFromFormat('Y-m-d H:i:s', $this->sheet['month'] . '-01 12:00:00', 'UTC')->format('M');

        $headings = ['Employee'];
        foreach ($this->sheet['days'] as $day) {
            $headings[] = $day['day'] . ' ' . $month;
        }

        return array_merge($headings, ['Present', 'Absent', 'Leave', 'Late days', 'Fine (Tk)']);
    }

    public function array(): array
    {
        $rows = [];

        foreach ($this->sheet['rows'] as $row) {
            $rows[] = array_merge(
                [$row['name']],
                $row['cells'],
                [
                    $row['totals']['present'],
                    $row['totals']['absent'],
                    $row['totals']['leave'],
                    $row['totals']['late'] ?? 0,
                    $row['totals']['fine'] ?? 0,
                ]
            );
        }

        $rows[] = [''];
        $rows[] = ['Notes'];
        $rows[] = ['Date', 'Employee', 'Mark', 'Note', 'Set by', 'At'];

        $cellOf = array_flip(array_column($this->sheet['days'], 'date'));

        foreach ($this->sheet['rows'] as $row) {
            foreach ($row['details'] as $date => $detail) {
                $late = (int) ($detail['late_minutes'] ?? 0);

                if ($detail['source'] !== 'admin' && blank($detail['note']) && $late === 0) {
                    continue;
                }

                $lateNote = $late > 0 ? 'Late ' . $late . ' min, fine Tk ' . (int) ($detail['fine'] ?? 0) : null;

                $rows[] = [
                    $date,
                    $row['name'],
                    $row['cells'][$cellOf[$date] ?? -1] ?? '',
                    implode(' / ', array_filter([$lateNote, $detail['note']], fn($part) => filled($part))),
                    $detail['by'],
                    $detail['at'],
                ];
            }
        }

        return $rows;
    }
}
