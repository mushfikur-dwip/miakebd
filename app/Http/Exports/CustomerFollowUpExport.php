<?php

namespace App\Exports;

use App\Libraries\AppLibrary;
use App\Services\CustomerFollowUpService;
use App\Support\SafeExcelValueBinder;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * The follow-up page's current group as a sheet: one row per person, the
 * same rows and columns as the table (CustomerFollowUpService::all()).
 *
 * The phone column is written as text. "+8801711..." looks numeric to the
 * default binder, and Excel then shows 8.80171E+12 - the owner could not
 * call anyone from the sheet. Only column B is forced; days and purchase
 * counts stay numbers so they still sort and sum.
 *
 * It extends the project's own SafeExcelValueBinder, not Maatwebsite's
 * DefaultValueBinder. Declaring WithCustomValueBinder replaces the
 * application-wide binder (AppServiceProvider) for this export, so extending
 * the plain default made every column but B a formula again - and the Name and
 * Last note columns carry text the customer typed. See
 * CustomerFollowUpExportFormulaTest.
 */
class CustomerFollowUpExport extends SafeExcelValueBinder implements FromCollection, WithHeadings, WithColumnFormatting, WithCustomValueBinder
{
    private const PHONE_COLUMN = 'B';

    public CustomerFollowUpService $service;
    public $request;

    public function __construct(CustomerFollowUpService $service, $request)
    {
        $this->service = $service;
        $this->request = $request;
    }

    public function collection(): \Illuminate\Support\Collection
    {
        $rows = [];

        foreach ($this->service->all($this->request->group, $this->request->search, $this->request->sort ?: null) as $customer) {
            $lastPurchase = $customer->last_purchase_at;
            $daysSince    = CustomerFollowUpService::daysSince($lastPurchase);

            $rows[] = [
                $customer->name,
                $customer->country_code . $customer->phone,
                $lastPurchase ? AppLibrary::date($lastPurchase) : '',
                $daysSince ?? '',
                (int) $customer->purchase_count,
                AppLibrary::currencyAmountFormat($customer->purchase_total ?? 0),
                $customer->last_note ? $customer->last_note->note : '',
                $customer->last_sms_at ? AppLibrary::date($customer->last_sms_at) : '',
            ];
        }

        return collect($rows);
    }

    public function headings(): array
    {
        return ['Name', 'Phone', 'Last purchase', 'Days since', 'Purchases', 'Spent', 'Last note', 'Last SMS'];
    }

    /** Text format too, so a number typed into the column later is not re-read as one. */
    public function columnFormats(): array
    {
        return [self::PHONE_COLUMN => NumberFormat::FORMAT_TEXT];
    }

    /** The parent's `: bool` has to be matched here too. */
    public function bindValue(Cell $cell, $value): bool
    {
        if ($cell->getColumn() === self::PHONE_COLUMN) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
