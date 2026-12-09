<?php

namespace App\Imports;

/**
 * Bulk Product Import — raw sheet reader (CSV / XLSX / XLS via maatwebsite/excel).
 *
 * Deliberately minimal: used only with Excel::toArray() to pull the rows out as
 * plain arrays. Business logic (mapping, validation, create/update, stock, variants)
 * lives in ProductImportService so it is shared by both preview (dry-run) and commit.
 *
 * SECURITY — spreadsheet formula injection: this class does NOT implement
 * Maatwebsite\Excel\Concerns\WithCalculatedFormulas, so PhpSpreadsheet returns the
 * RAW cell text (e.g. the literal "=cmd|' /C calc'!A0") instead of evaluating it.
 * Combined with the ' quoting done on export in the controller, uploaded formula
 * payloads can never execute here or in the downloaded error report.
 */
class ProductsSheetImport
{
    // No concerns implemented on purpose — Excel::toArray() returns every sheet as
    // an array of row-arrays, header row included, with formulas left as text.
}
