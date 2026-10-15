<?php

// app/Exports/StockExport.php

namespace App\Exports;

use App\Models\CountStock;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StockExport implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize, WithStyles
{
    protected $data;

    public function __construct($data)
    {
        $this->data = $data;
    }

    public function collection()
    {
        return collect($this->data);
    }

    public function headings(): array
    {
        return [
            'Product Name',
            'Quantity',
        ];
    }

    public function map($row): array
    {
        return [
            $this->neutralizeFormula($row['product_name']),
            $row['quantity'],
        ];
    }

    /**
     * SECURITY: prevent CSV/Excel formula injection. A product name like
     * =HYPERLINK(...) or +cmd|... would execute when the sheet is opened. Prefix
     * any cell that begins with a formula trigger with a single quote.
     */
    private function neutralizeFormula($value)
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }

    public function styles(Worksheet $sheet)
    {
        // Set the format of the 'Quantity' column as text
        $sheet->getStyle('B')->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);

        return [
            // Additional styling if needed
        ];
    }
}
