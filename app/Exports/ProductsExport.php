<?php

namespace App\Exports;

use App\Models\Product;
use App\Models\ProductAttributeDef;
use App\Models\ProductVariant;
use App\Models\product_warehouse;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;

/**
 * Full product export for the Product Sheet View.
 *
 * Writes EVERY product field (plus each shop-defined custom attribute as its own
 * column) into one .xlsx. Column names deliberately MATCH ProductImportService's
 * importable fields so an exported sheet round-trips straight back through the
 * import wizard (export → edit → re-import). `final_cost` / `final_price` are
 * computed display-only columns the importer ignores.
 *
 * Tenant scoping: the caller binds the company (Tenant::ensureBoundFromWarehouse)
 * before building this export, so every query here is auto company-scoped by the
 * BelongsToCompany trait. Stock is read from the chosen warehouse so it matches the
 * grid and re-imports safely.
 */
class ProductsExport implements FromArray, WithHeadings, ShouldAutoSize
{
    /** Base columns — order chosen so re-import maps cleanly. */
    const BASE = [
        'name', 'code', 'category', 'brand', 'unit',
        'cost', 'price', 'wholesale_price', 'wholesale_qty',
        'tax', 'tax_method', 'stock', 'stock_alert', 'salt', 'note',
        'default_discount', 'default_discount_type', 'cost_discount', 'cost_discount_type',
        'final_cost', 'final_price', 'variants',
    ];

    protected array $opts;
    protected ?array $attrNames = null;

    public function __construct(array $opts)
    {
        $this->opts = $opts;
    }

    /** The shop's custom-attribute names, in display order (cached). */
    protected function attributeNames(): array
    {
        if ($this->attrNames === null) {
            $this->attrNames = ProductAttributeDef::orderBy('position')->orderBy('id')->pluck('name')->toArray();
        }
        return $this->attrNames;
    }

    public function headings(): array
    {
        return array_merge(self::BASE, $this->attributeNames());
    }

    public function array(): array
    {
        // Template download: just the headings + one illustrative example row.
        if (!empty($this->opts['template'])) {
            return [$this->exampleRow()];
        }

        $warehouseId = $this->opts['warehouse_id'] ?? null;
        $attrs       = $this->attributeNames();

        $query = Product::whereNull('deleted_at')
            ->with(['category:id,name', 'brand:id,name', 'unit:id,name,ShortName']);

        if (!empty($this->opts['ids'])) {
            $query->whereIn('id', (array) $this->opts['ids']);
        }
        $q = trim((string) ($this->opts['q'] ?? ''));
        if ($q !== '') {
            $query->where(function ($w) use ($q) {
                $w->where('name', 'like', "%{$q}%")
                    ->orWhere('code', 'like', "%{$q}%")
                    ->orWhere('salt', 'like', "%{$q}%");
            });
        }
        if (!empty($this->opts['category_id'])) {
            $query->where('category_id', $this->opts['category_id']);
        }

        $out = [];
        $query->orderBy('id')->chunk(500, function ($chunk) use (&$out, $warehouseId, $attrs) {
            $ids = $chunk->pluck('id')->all();

            // Stock for this chunk (main rows + per-variant), from the chosen warehouse.
            $stockMain = [];
            $stockVar  = [];
            if ($warehouseId && $ids) {
                $pw = product_warehouse::whereIn('product_id', $ids)
                    ->where('warehouse_id', $warehouseId)
                    ->whereNull('deleted_at')
                    ->get(['product_id', 'product_variant_id', 'qte']);
                foreach ($pw as $r) {
                    if ($r->product_variant_id) {
                        $stockVar[$r->product_variant_id] = (float) $r->qte;
                    } else {
                        $stockMain[$r->product_id] = (float) $r->qte;
                    }
                }
            }

            // Variants for this chunk (the ProductVariant relation is belongsTo, so query directly).
            $variantsByProduct = ProductVariant::whereIn('product_id', $ids)
                ->whereNull('deleted_at')
                ->get(['id', 'product_id', 'name', 'cost', 'price', 'code'])
                ->groupBy('product_id');

            foreach ($chunk as $p) {
                $out[] = $this->rowFor(
                    $p,
                    array_key_exists($p->id, $stockMain) ? $stockMain[$p->id] : '',
                    $variantsByProduct[$p->id] ?? collect(),
                    $stockVar,
                    $attrs
                );
            }
        });

        return $out;
    }

    protected function rowFor(Product $p, $stock, $variants, array $stockVar, array $attrs): array
    {
        $cost  = (float) $p->cost;
        $price = (float) $p->price;
        $dd    = (float) $p->default_discount;
        $ddT   = $p->default_discount_type ?: 'percent';
        $cd    = (float) $p->cost_discount;
        $cdT   = $p->cost_discount_type ?: 'percent';

        // Serialise variants back to the importer's "name:cost:price:code:qty|..." format.
        $variantStr = '';
        if ((int) $p->is_variant === 1 && $variants && count($variants)) {
            $parts = [];
            foreach ($variants as $v) {
                $vq = $stockVar[$v->id] ?? 0;
                $parts[] = implode(':', [$v->name, (float) $v->cost, (float) $v->price, (string) $v->code, $vq]);
            }
            $variantStr = implode('|', $parts);
        }

        $row = [
            $this->s($p->name),
            $this->s($p->code),
            $this->s(optional($p->category)->name),
            $this->s(optional($p->brand)->name),
            $this->s(optional($p->unit)->ShortName ?: optional($p->unit)->name),
            $cost,
            $price,
            (float) $p->wholesale_price,
            (float) $p->wholesale_qty,
            (float) $p->TaxNet,
            (int) $p->tax_method,
            $stock === '' ? '' : $stock,
            (float) $p->stock_alert,
            $this->s($p->salt),
            $this->s($p->note),
            $dd,
            $ddT,
            $cd,
            $cdT,
            round($this->afterDisc($cost, $cd, $cdT), 2),
            round($this->afterDisc($price, $dd, $ddT), 2),
            $this->s($variantStr),
        ];

        $pattrs = is_array($p->attributes) ? $p->attributes : [];
        foreach ($attrs as $name) {
            $row[] = $this->s($pattrs[$name] ?? '');
        }
        return $row;
    }

    /** Final = base minus discount (percent or flat amount), floored at 0. Mirrors the grid. */
    protected function afterDisc(float $base, float $disc, string $type): float
    {
        $v = $type === 'amount' ? ($base - $disc) : ($base - ($base * $disc / 100));
        return $v < 0 ? 0.0 : $v;
    }

    /**
     * SECURITY: neutralise CSV/Excel formula injection. A name like =HYPERLINK(...) or
     * +cmd|... would execute when the sheet is opened — prefix such cells with a quote.
     */
    protected function s($value): string
    {
        $value = (string) ($value ?? '');
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }

    /** One illustrative row for the downloadable template. */
    protected function exampleRow(): array
    {
        $base = [
            'Blue Ballpoint Pen', 'PEN-001', 'Stationery', 'Dollar', 'Pcs',
            25, 40, 35, 12,
            0, 1, 100, 10, '', 'Smooth ink',
            5, 'percent', 2, 'amount',
            23, 38, 'Fine:25:40:PEN-001-F:50|Bold:26:42:PEN-001-B:30',
        ];
        foreach ($this->attributeNames() as $name) {
            $base[] = 'example';
        }
        return $base;
    }
}
