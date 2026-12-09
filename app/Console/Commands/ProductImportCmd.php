<?php

namespace App\Console\Commands;

use App\Imports\ProductsSheetImport;
use App\Models\Company;
use App\Models\ProductImport;
use App\Models\Warehouse;
use App\Services\ProductImportService;
use App\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Headless bulk product import — the engine behind the /import-products slash command.
 *
 * Reads a CSV/XLSX/XLS, auto-maps columns (or takes an explicit --map JSON), then
 * previews (dry-run) or commits via ProductImportService. No web UI involved: the
 * slash command collects the options + the attached file and runs this.
 *
 *   php artisan products:import "path/to/file.xlsx" --warehouse=3 --dry-run
 *   php artisan products:import "path/to/file.csv"  --warehouse=3 --mode=upsert --commit
 *
 * --json prints a machine-readable result so the slash command can read counts/errors.
 */
class ProductImportCmd extends Command
{
    protected $signature = 'products:import
        {file : Absolute path to the CSV/XLSX/XLS file}
        {--company= : Company id to import into (else derived from --warehouse)}
        {--warehouse= : Warehouse id that stock is added to (required to write stock)}
        {--mode=upsert : create | update | upsert}
        {--match=code : code | barcode (both resolve to products.code)}
        {--stock=add : add | set | ignore}
        {--create-masters=1 : 1 = auto-create missing category/brand, 0 = do not}
        {--map= : JSON {field:columnIndex}; omit to auto-detect from headers}
        {--dry-run : Validate + classify only, write nothing (default if neither flag given)}
        {--commit : Actually create/update products}
        {--json : Output machine-readable JSON}';

    protected $description = 'Bulk-import products from CSV/Excel (create/update/upsert, variants, stock).';

    public function handle()
    {
        $path = $this->argument('file');
        if (!File::exists($path)) {
            return $this->fail("File not found: {$path}");
        }

        // --- resolve + bind tenant ------------------------------------------------
        $companyId = $this->option('company');
        if ($companyId) {
            $co = Company::find($companyId);
            if (!$co) {
                return $this->fail("Company {$companyId} not found");
            }
            app()->instance('currentCompany', $co);
        } else {
            $companyId = Tenant::ensureBoundFromWarehouse($this->option('warehouse'));
        }
        if (!$companyId) {
            return $this->fail('Could not resolve a company — pass --company or a --warehouse that belongs to one.');
        }

        // --- read the sheet (formulas left as literal text) -----------------------
        $sheets = \Excel::toArray(new ProductsSheetImport, $path);
        $rows   = $sheets[0] ?? [];
        if (empty($rows)) {
            return $this->fail('The file is empty.');
        }
        $headers = array_map(fn($h) => (string) $h, $rows[0]);
        $data    = array_slice($rows, 1);

        // --- mapping --------------------------------------------------------------
        $mapRaw  = $this->option('map');
        $mapping = $mapRaw ? (json_decode($mapRaw, true) ?: []) : ProductImportService::suggestMapping($headers);
        $mapping = array_map('intval', $mapping);

        $commit = $this->option('commit') && !$this->option('dry-run');

        $opts = [
            'mode'                   => $this->option('mode'),
            'match_key'              => $this->option('match'),
            'stock_mode'             => $this->option('stock'),
            'warehouse_id'           => $this->option('warehouse'),
            'create_missing_masters' => (bool) (int) $this->option('create-masters'),
            'company_id'             => $companyId,
        ];

        $service = new ProductImportService($opts);
        $result  = $service->run($data, $mapping, !$commit);

        // --- audit row on commit --------------------------------------------------
        $importId = null; $errorReport = null;
        if ($commit) {
            $audit = new ProductImport([
                'warehouse_id'      => $opts['warehouse_id'],
                'original_filename' => basename($path),
                'row_count'         => $result['summary']['total'],
                'mode'              => $opts['mode'],
                'match_key'         => $opts['match_key'],
                'stock_mode'        => $opts['stock_mode'],
                'created_count'     => $result['summary']['create'],
                'updated_count'     => $result['summary']['update'],
                'skipped_count'     => $result['summary']['skip'],
                'error_count'       => $result['summary']['error'],
                'status'            => 'completed',
                'mapping'           => $mapping,
            ]);
            $audit->save();
            $importId = $audit->id;
        }

        // --- output ---------------------------------------------------------------
        if ($this->option('json')) {
            $this->line(json_encode([
                'company_id' => $companyId,
                'committed'  => $commit,
                'mapping'    => $mapping,
                'headers'    => $headers,
                'summary'    => $result['summary'],
                'rows'       => $result['rows'],
                'import_id'  => $importId,
            ], JSON_PRETTY_PRINT));
            return 0;
        }

        $this->info(($commit ? 'COMMITTED' : 'PREVIEW (dry-run)') . " — company {$companyId}");
        $this->line('Mapping: ' . json_encode($mapping));
        $s = $result['summary'];
        $this->table(['total', 'create', 'update', 'skip', 'error'],
            [[$s['total'], $s['create'], $s['update'], $s['skip'], $s['error']]]);

        $problems = array_filter($result['rows'], fn($r) => $r['messages']);
        if ($problems) {
            $this->warn('Problem rows:');
            foreach ($problems as $r) {
                $this->line("  row {$r['line']} [{$r['status']}] {$r['code']} — " . implode('; ', $r['messages']));
            }
        }
        if ($commit) {
            $this->info("Audit import id: {$importId}");
        } else {
            $this->comment('Dry-run only. Re-run with --commit to write.');
        }
        return 0;
    }

    private function fail($msg)
    {
        if ($this->option('json')) {
            $this->line(json_encode(['status' => false, 'error' => $msg]));
        } else {
            $this->error($msg);
        }
        return 1;
    }
}
