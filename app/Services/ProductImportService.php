<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\product_warehouse;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * Bulk Product Import — core engine.
 *
 * Shared by the preview (dry-run) and commit controller endpoints so the two can
 * never diverge. Takes already-parsed sheet rows (positional arrays, header row
 * excluded) + a column mapping (targetField => column index) + run options, and:
 *   - validates every row INDEPENDENTLY (one bad row never aborts the batch),
 *   - resolves/creates category & brand, resolves unit (must exist),
 *   - creates / updates / upserts the product by its match key (code|barcode),
 *   - handles variant products (a `variants` column: name:cost:price:code[:qty]),
 *   - ADDS stock to ONE selected warehouse (locked decision; set/ignore also supported),
 *   - returns a per-row result list + summary counts.
 *
 * On commit each row's writes run in their OWN DB::transaction, so a single failing
 * row rolls back only itself and is reported — already-committed rows persist.
 *
 * Tenant scoping: the caller binds `currentCompany` (Tenant::ensureBoundFromWarehouse)
 * BEFORE constructing this service, so every Eloquent query here is auto company-scoped
 * and every save() is auto company-stamped by the BelongsToCompany trait.
 */
class ProductImportService
{
    /** Canonical importable fields. `variants` is optional and triggers a variant product. */
    const FIELDS = [
        'name', 'code', 'barcode', 'category', 'brand', 'unit',
        'cost', 'price', 'wholesale_price', 'wholesale_qty',
        'tax', 'tax_method', 'stock', 'stock_alert', 'note', 'salt',
        'default_discount', 'default_discount_type', 'cost_discount', 'cost_discount_type', 'variants',
    ];

    /** Numeric fields that get comma-stripped + validated. */
    const NUMERIC = ['cost', 'price', 'wholesale_price', 'wholesale_qty', 'tax', 'stock', 'stock_alert', 'tax_method', 'default_discount', 'cost_discount'];

    protected string $mode;        // create | update | upsert
    protected string $matchKey;    // code | barcode  (both resolve to products.code)
    protected string $stockMode;   // add | set | ignore
    protected $warehouseId;
    protected bool $createMissingMasters;
    protected $companyId;
    protected $defaultStock;        // fallback opening stock for rows with a BLANK quantity (null = off)

    /** @var array<int,int>  cached list of warehouse ids for this company */
    protected array $warehouseIds = [];

    /** @var array<string,string>  normalized attribute name -> canonical name (shop's custom attrs) */
    protected array $attrLookup = [];

    public function __construct(array $opts)
    {
        $this->mode                 = in_array($opts['mode'] ?? '', ['create', 'update', 'upsert']) ? $opts['mode'] : 'upsert';
        $this->matchKey             = ($opts['match_key'] ?? 'code') === 'barcode' ? 'barcode' : 'code';
        $this->stockMode            = in_array($opts['stock_mode'] ?? '', ['add', 'set', 'ignore']) ? $opts['stock_mode'] : 'add';
        $this->warehouseId          = $opts['warehouse_id'] ?? null;
        $this->createMissingMasters = (bool) ($opts['create_missing_masters'] ?? true);
        $this->companyId            = $opts['company_id'] ?? null;
        // Default opening quantity for rows that leave the quantity blank. Editable in the import
        // wizard (defaults to 10000); clear it to disable (blank rows then import with no stock).
        $ds = $opts['default_stock'] ?? null;
        $this->defaultStock = ($ds === null || $ds === '' || !is_numeric($ds)) ? null : (float) $ds;

        // Custom spec attributes the file may map (mapping keys like "attr:Warranty"). Only names
        // the shop has actually defined are accepted, so a stray column can't create new attributes.
        foreach ((array) ($opts['attribute_names'] ?? []) as $n) {
            $n = trim((string) $n);
            if ($n !== '') {
                $this->attrLookup[mb_strtolower($n)] = $n;
            }
        }
    }

    /** The target fields a mapping may assign, for the UI. */
    public static function targetFields(): array
    {
        return self::FIELDS;
    }

    /**
     * Best-effort auto-mapping: normalized header text -> field index.
     * Returns [field => columnIndex].
     */
    public static function suggestMapping(array $headers): array
    {
        $syn = [
            'name'           => ['name', 'productname', 'title', 'itemname'],
            'code'           => ['code', 'sku', 'productcode', 'itemcode'],
            'barcode'        => ['barcode', 'ean', 'upc'],
            'category'       => ['category', 'cat', 'categoryname'],
            'brand'          => ['brand', 'brandname', 'company', 'make'],
            'unit'           => ['unit', 'uom'],
            'cost'           => ['cost', 'costprice', 'purchaseprice', 'buyprice'],
            'price'          => ['price', 'saleprice', 'sellingprice', 'retailprice', 'mrp'],
            'wholesale_price'=> ['wholesaleprice', 'thok', 'thokprice', 'wholesale'],
            'wholesale_qty'  => ['wholesaleqty', 'wholesalequantity', 'thokqty'],
            'tax'            => ['tax', 'taxnet', 'vat', 'gst'],
            'tax_method'     => ['taxmethod'],
            'stock'          => ['stock', 'qty', 'quantity', 'openingstock', 'stockqty'],
            'stock_alert'    => ['stockalert', 'alertquantity', 'lowstock', 'reorder', 'reorderlevel'],
            'note'           => ['note', 'notes', 'description', 'desc', 'detail'],
            'salt'           => ['salt', 'formula', 'generic', 'genericname', 'composition', 'ingredient', 'activeingredient', 'molecule'],
            'default_discount'      => ['defaultdiscount', 'defdiscount', 'discount', 'defdisc', 'pricediscount'],
            'default_discount_type' => ['defaultdiscounttype', 'discounttype', 'disctype', 'pricedisctype'],
            'cost_discount'         => ['costdiscount', 'costdisc', 'purchasediscount'],
            'cost_discount_type'    => ['costdiscounttype', 'costdisctype'],
            'variants'       => ['variant', 'variants', 'variation', 'variations'],
        ];

        $normalized = [];
        foreach ($headers as $i => $h) {
            $normalized[$i] = preg_replace('/[^a-z0-9]/', '', strtolower((string) $h));
        }

        $map = [];
        foreach ($syn as $field => $aliases) {
            foreach ($normalized as $i => $nh) {
                if ($nh !== '' && in_array($nh, $aliases, true) && !in_array($i, $map, true)) {
                    $map[$field] = (int) $i;
                    break;
                }
            }
        }
        return $map;
    }

    /**
     * Process every data row.
     *
     * @param array $dataRows  positional row arrays (header row already removed)
     * @param array $mapping   [field => columnIndex]
     * @param bool  $dryRun    true = validate + classify only (no DB writes)
     * @return array ['summary'=>[...], 'rows'=>[...]]
     */
    public function run(array $dataRows, array $mapping, bool $dryRun): array
    {
        $this->warehouseIds = Warehouse::whereNull('deleted_at')->pluck('id')->toArray();

        $rows    = [];
        $seen    = [];   // codes seen in THIS file -> catch in-file duplicates
        $summary = ['total' => 0, 'create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0];

        foreach ($dataRows as $idx => $raw) {
            $line = $idx + 2; // +1 for 0-index, +1 for the header row the caller stripped
            $summary['total']++;

            [$fields, $errors] = $this->extract($raw, $mapping);
            $code = $fields['code'];
            $name = $fields['name'];

            // in-file duplicate guard
            if ($code !== '' && isset($seen[$code])) {
                $errors[] = "Duplicate " . $this->matchKey . " '{$code}' earlier in this file (row {$seen[$code]})";
            }
            if ($code !== '') {
                $seen[$code] = $line;
            }

            if (!empty($errors)) {
                $rows[] = $this->result($line, 'error', $code, $name, $errors);
                $summary['error']++;
                continue;
            }

            $existing = $code !== '' ? Product::where('code', $code)->whereNull('deleted_at')->first() : null;
            $action   = $this->decideAction($existing);

            if ($action === 'skip') {
                $reason = $existing
                    ? "Product with {$this->matchKey} '{$code}' already exists (mode=create)"
                    : "No existing product with {$this->matchKey} '{$code}' to update (mode=update)";
                $rows[] = $this->result($line, 'skip', $code, $name, [$reason]);
                $summary['skip']++;
                continue;
            }

            if ($dryRun) {
                $rows[] = $this->result($line, $action, $code, $name, []);
                $summary[$action]++;
                continue;
            }

            // --- commit: isolate each row so one failure can't abort the batch ---
            try {
                DB::transaction(function () use ($action, $fields, $existing) {
                    if ($action === 'create') {
                        $this->createProduct($fields);
                    } else {
                        $this->updateProduct($existing, $fields);
                    }
                });
                $rows[] = $this->result($line, $action, $code, $name, []);
                $summary[$action]++;
            } catch (\Throwable $e) {
                $rows[] = $this->result($line, 'error', $code, $name, ['DB error: ' . $e->getMessage()]);
                $summary['error']++;
            }
        }

        return ['summary' => $summary, 'rows' => $rows];
    }

    // ----------------------------------------------------------------- helpers

    private function result($line, $status, $code, $name, $messages): array
    {
        return compact('line', 'status', 'code', 'name', 'messages');
    }

    /** Cost-from-price shops use the sale price as the cost when none is given. Matched by NAME
     *  (ids differ between local & live). Resolved once per run and cached. */
    private ?bool $costFromPriceCache = null;
    private function costFromPriceEnabled(): bool
    {
        if ($this->costFromPriceCache !== null) return $this->costFromPriceCache;
        $names = array_map(fn($n) => strtolower(trim((string) $n)), (array) config('pricing.cost_from_price_companies', []));
        if (!$names || !$this->companyId) return $this->costFromPriceCache = false;
        $name = \App\Models\Company::withoutGlobalScopes()->where('id', $this->companyId)->value('name');
        return $this->costFromPriceCache = ($name !== null && in_array(strtolower(trim($name)), $names, true));
    }

    /** Clamp a discount: never negative, percent capped at 100, flat amount capped at the base. */
    private function clampDisc($val, string $type, $base): float
    {
        $v = (float) $val;
        if ($v < 0) $v = 0.0;
        if ($type === 'amount') {
            if ($v > (float) $base) $v = (float) $base;
        } elseif ($v > 100) {
            $v = 100.0;
        }
        return $v;
    }

    private function decideAction($existing): string
    {
        if ($this->mode === 'create') {
            return $existing ? 'skip' : 'create';
        }
        if ($this->mode === 'update') {
            return $existing ? 'update' : 'skip';
        }
        // upsert
        return $existing ? 'update' : 'create';
    }

    /**
     * Pull mapped values out of a positional row + validate them.
     * @return array [fields, errors]
     */
    private function extract(array $raw, array $mapping): array
    {
        $get = function ($field) use ($raw, $mapping) {
            if (!array_key_exists($field, $mapping)) {
                return '';
            }
            $i = $mapping[$field];
            return isset($raw[$i]) ? trim((string) $raw[$i]) : '';
        };

        $errors = [];
        $num = function ($field, &$errors) use ($get) {
            $v = $get($field);
            if ($v === '') {
                return null;
            }
            $clean = str_replace(',', '', $v);
            if (!is_numeric($clean)) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . " '{$v}' is not a number";
                return null;
            }
            return (float) $clean;
        };

        $fields = [
            'name'            => $get('name'),
            // barcode is an alias of code in this schema; code wins, barcode fills in
            'code'            => $get('code') !== '' ? $get('code') : $get('barcode'),
            'category'        => $get('category'),
            'brand'           => $get('brand'),
            'unit'            => $get('unit'),
            'note'            => $get('note'),
            'salt'            => $get('salt'),
            'default_discount'      => $num('default_discount', $errors),
            'default_discount_type' => $get('default_discount_type'),
            'cost_discount'         => $num('cost_discount', $errors),
            'cost_discount_type'    => $get('cost_discount_type'),
            'variants'        => $get('variants'),
            'cost'            => $num('cost', $errors),
            'price'           => $num('price', $errors),
            'wholesale_price' => $num('wholesale_price', $errors),
            'wholesale_qty'   => $num('wholesale_qty', $errors),
            'tax'             => $num('tax', $errors),
            'tax_method'      => $num('tax_method', $errors),
            'stock'           => $num('stock', $errors),
            'stock_alert'     => $num('stock_alert', $errors),
        ];

        // Blank quantity -> apply the wizard's default opening stock (e.g. 10000). Only fills a
        // truly empty cell; a provided quantity (including 0) is always respected. Reflected in the
        // preview too, so the cashier sees the quantity that will actually be imported.
        if ($fields['stock'] === null && $this->defaultStock !== null) {
            $fields['stock'] = $this->defaultStock;
        }

        if ($fields['name'] === '') {
            $errors[] = 'Name is required';
        }
        if ($fields['code'] === '') {
            $errors[] = ucfirst($this->matchKey) . ' is required';
        }

        // Unit must exist (locked decision — no silent auto-create, and fixes the
        // old importer's fatal "property id on null" crash on an unknown unit).
        if ($fields['unit'] !== '') {
            $unit = Unit::whereNull('deleted_at')
                ->where(function ($q) use ($fields) {
                    $q->where('ShortName', $fields['unit'])->orWhere('name', $fields['unit']);
                })->first();
            if (!$unit) {
                $errors[] = "Unit '{$fields['unit']}' not found — create it first";
            } else {
                $fields['_unit_id'] = $unit->id;
            }
        }

        // Custom spec attributes: mapping may carry "attr:<Name>" => column index. Collect the
        // value for each KNOWN attribute name (free text, no validation — blanks dropped).
        $attrs = [];
        if (!empty($this->attrLookup)) {
            foreach ($mapping as $key => $i) {
                if (strncmp((string) $key, 'attr:', 5) !== 0) {
                    continue;
                }
                $name = mb_strtolower(trim(substr((string) $key, 5)));
                if (!isset($this->attrLookup[$name])) {
                    continue;   // unknown attribute column → ignored
                }
                $v = isset($raw[$i]) ? trim((string) $raw[$i]) : '';
                if ($v !== '') {
                    $attrs[$this->attrLookup[$name]] = $v;
                }
            }
        }
        $fields['_attributes'] = $attrs;

        return [$fields, $errors];
    }

    /** Resolve category id (create when allowed), or null. */
    private function categoryId(string $name)
    {
        if ($name === '') {
            return null;
        }
        $cat = Category::whereNull('deleted_at')->where('name', $name)->first();
        if ($cat) {
            return $cat->id;
        }
        return $this->createMissingMasters ? Category::create(['name' => $name])->id : null;
    }

    /** Resolve brand id (create when allowed), or null. "N/A" means none. */
    private function brandId(string $name)
    {
        if ($name === '' || strtoupper($name) === 'N/A') {
            return null;
        }
        $brand = Brand::whereNull('deleted_at')->where('name', $name)->first();
        if ($brand) {
            return $brand->id;
        }
        return $this->createMissingMasters ? Brand::create(['name' => $name])->id : null;
    }

    private function createProduct(array $f): Product
    {
        $isVariant = trim((string) $f['variants']) !== '';

        $p = new Product;
        // Store the name RAW — this shop's catalog keeps literal " and & in names
        // (e.g. 1/2"  /  Blue & Black). htmlspecialchars would persist &quot;/&amp;
        // and render literally in the POS.
        $p->name          = $f['name'];
        $p->code          = $f['code'];
        $p->Type_barcode  = 'CODE128';
        $p->type          = $isVariant ? 'is_variant' : 'is_single';
        $p->price         = $f['price'] ?? 0;
        $p->cost          = $f['cost'] ?? 0;
        // Elite: no purchase cost given → use the sale price as the cost.
        if ($this->costFromPriceEnabled() && (float) $p->cost <= 0 && (float) $p->price > 0) {
            $p->cost = $p->price;
        }
        $p->wholesale_price = $f['wholesale_price'] ?? 0;
        $p->wholesale_qty = $f['wholesale_qty'] ?? 0;
        $p->category_id   = $this->categoryId($f['category']);
        $p->brand_id      = $this->brandId($f['brand']);
        $p->TaxNet        = $f['tax'] ?? 0;
        $p->tax_method    = $f['tax_method'] ? (int) $f['tax_method'] : 1;
        $p->note          = $f['note'] ?: '';
        $p->salt          = ($f['salt'] ?? '') !== '' ? $f['salt'] : null;
        $p->default_discount = $f['default_discount'] !== null ? $f['default_discount'] : 0;
        $p->default_discount_type = in_array(strtolower(trim((string) ($f['default_discount_type'] ?? ''))), ['amount', 'fixed', 'pkr', 'rs'], true) ? 'amount' : 'percent';
        $p->cost_discount = $f['cost_discount'] !== null ? $f['cost_discount'] : 0;
        $p->cost_discount_type = in_array(strtolower(trim((string) ($f['cost_discount_type'] ?? ''))), ['amount', 'fixed', 'pkr', 'rs'], true) ? 'amount' : 'percent';
        $p->unit_id       = $f['_unit_id'] ?? null;
        $p->unit_sale_id  = $f['_unit_id'] ?? null;
        $p->unit_purchase_id = $f['_unit_id'] ?? null;
        $p->stock_alert   = $f['stock_alert'] ?? 0;
        $p->is_variant    = $isVariant ? 1 : 0;
        $p->is_imei       = 0;
        $p->is_active     = 1;
        $p->image         = 'no-image.png';
        // Keep discounts within bounds (never negative; can't exceed the price/cost).
        $p->default_discount = $this->clampDisc($p->default_discount, $p->default_discount_type, $p->price);
        $p->cost_discount    = $this->clampDisc($p->cost_discount, $p->cost_discount_type, $p->cost);
        if (!empty($f['_attributes'])) {
            $p->attributes = $f['_attributes'];
        }
        $p->save(); // BelongsToCompany stamps company_id

        if ($isVariant) {
            $variants = $this->createVariants($p, $f['variants']);
            $this->seedWarehousesForVariants($p, $variants);
        } else {
            $this->seedWarehouses($p);
            $this->applyStock($p, null, $f['stock']);
        }

        return $p;
    }

    private function updateProduct(Product $p, array $f): void
    {
        // Only overwrite catalog fields that were actually mapped/provided.
        if ($f['name'] !== '')        $p->name = $f['name'];
        if ($f['category'] !== '')    $p->category_id = $this->categoryId($f['category']);
        if ($f['brand'] !== '')       $p->brand_id = $this->brandId($f['brand']);
        if (isset($f['_unit_id']))    { $p->unit_id = $p->unit_sale_id = $p->unit_purchase_id = $f['_unit_id']; }
        if ($f['price'] !== null)           $p->price = $f['price'];
        if ($f['cost'] !== null)            $p->cost = $f['cost'];
        if ($f['wholesale_price'] !== null) $p->wholesale_price = $f['wholesale_price'];
        if ($f['wholesale_qty'] !== null)   $p->wholesale_qty = $f['wholesale_qty'];
        if ($f['tax'] !== null)             $p->TaxNet = $f['tax'];
        if ($f['tax_method'] !== null)      $p->tax_method = (int) $f['tax_method'];
        if ($f['stock_alert'] !== null)     $p->stock_alert = $f['stock_alert'];
        if ($f['note'] !== '')              $p->note = $f['note'];
        if (($f['salt'] ?? '') !== '')      $p->salt = $f['salt'];
        if ($f['default_discount'] !== null) $p->default_discount = $f['default_discount'];
        if (($f['default_discount_type'] ?? '') !== '') {
            $p->default_discount_type = in_array(strtolower(trim((string) $f['default_discount_type'])), ['amount', 'fixed', 'pkr', 'rs'], true) ? 'amount' : 'percent';
        }
        if ($f['cost_discount'] !== null) $p->cost_discount = $f['cost_discount'];
        if (($f['cost_discount_type'] ?? '') !== '') {
            $p->cost_discount_type = in_array(strtolower(trim((string) $f['cost_discount_type'])), ['amount', 'fixed', 'pkr', 'rs'], true) ? 'amount' : 'percent';
        }
        // Elite: still no purchase cost but there's a price → use the price as the cost.
        if ($this->costFromPriceEnabled() && (float) $p->cost <= 0 && (float) $p->price > 0) {
            $p->cost = $p->price;
        }
        // Keep discounts within bounds against the (possibly updated) price/cost.
        $p->default_discount = $this->clampDisc($p->default_discount, $p->default_discount_type, $p->price);
        $p->cost_discount    = $this->clampDisc($p->cost_discount, $p->cost_discount_type, $p->cost);
        // Merge mapped attribute values over the product's existing ones (only overwrites the
        // attributes the file actually provided; others are left untouched).
        if (!empty($f['_attributes'])) {
            $existing = is_array($p->attributes) ? $p->attributes : [];
            $p->attributes = array_merge($existing, $f['_attributes']);
        }
        $p->save();

        if (trim((string) $f['variants']) !== '') {
            $variants = $this->upsertVariants($p, $f['variants']);
            $this->seedWarehousesForVariants($p, $variants);
        } else {
            // make sure a stock row exists on the selected warehouse, then apply
            $this->seedWarehouses($p);
            $this->applyStock($p, null, $f['stock']);
        }
    }

    /**
     * Parse a `variants` cell: entries split by | , each "name:cost:price:code[:qty]".
     * @return array of ['variant'=>ProductVariant, 'qty'=>float]
     */
    private function parseVariantSpecs(string $spec): array
    {
        $out = [];
        foreach (explode('|', $spec) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $parts = array_map('trim', explode(':', $entry));
            $out[] = [
                'name'  => $parts[0] ?? '',
                'cost'  => isset($parts[1]) && is_numeric(str_replace(',', '', $parts[1])) ? (float) str_replace(',', '', $parts[1]) : null,
                'price' => isset($parts[2]) && is_numeric(str_replace(',', '', $parts[2])) ? (float) str_replace(',', '', $parts[2]) : null,
                'code'  => $parts[3] ?? '',
                'qty'   => isset($parts[4]) && is_numeric(str_replace(',', '', $parts[4])) ? (float) str_replace(',', '', $parts[4]) : 0,
            ];
        }
        return $out;
    }

    private function createVariants(Product $p, string $spec): array
    {
        $created = [];
        foreach ($this->parseVariantSpecs($spec) as $v) {
            if ($v['name'] === '') {
                continue;
            }
            $pv = new ProductVariant;
            $pv->product_id = $p->id;
            $pv->name  = $v['name'];
            $pv->cost  = $v['cost'] ?? $p->cost;
            $pv->price = $v['price'] ?? $p->price;
            $pv->code  = $this->uniqueVariantCode($v['code'], $p->code);
            $pv->save();
            $created[] = ['variant' => $pv, 'qty' => $v['qty']];
        }
        return $created;
    }

    private function upsertVariants(Product $p, string $spec): array
    {
        $out = [];
        foreach ($this->parseVariantSpecs($spec) as $v) {
            if ($v['name'] === '') {
                continue;
            }
            $pv = $v['code'] !== ''
                ? ProductVariant::where('product_id', $p->id)->where('code', $v['code'])->whereNull('deleted_at')->first()
                : ProductVariant::where('product_id', $p->id)->where('name', $v['name'])->whereNull('deleted_at')->first();

            if (!$pv) {
                $pv = new ProductVariant;
                $pv->product_id = $p->id;
                $pv->code = $this->uniqueVariantCode($v['code'], $p->code);
            }
            $pv->name  = $v['name'];
            if ($v['cost'] !== null)  $pv->cost = $v['cost'];
            if ($v['price'] !== null) $pv->price = $v['price'];
            $pv->save();
            $out[] = ['variant' => $pv, 'qty' => $v['qty']];
        }
        return $out;
    }

    /** product_variants.code is GLOBALLY unique — guarantee it across all tenants. */
    private function uniqueVariantCode(string $wanted, string $productCode): string
    {
        $base = $wanted !== '' ? $wanted : ($productCode . '-V');
        $code = $base;
        $i = 1;
        while (ProductVariant::withoutGlobalScopes()->where('code', $code)->whereNull('deleted_at')->exists()) {
            $code = $base . '-' . $i;
            $i++;
        }
        return $code;
    }

    /** Create a zero-qty stock row on every warehouse for a non-variant product. */
    private function seedWarehouses(Product $p): void
    {
        foreach ($this->warehouseIds as $wid) {
            $exists = product_warehouse::where('product_id', $p->id)
                ->where('warehouse_id', $wid)
                ->whereNull('product_variant_id')
                ->exists();
            if (!$exists) {
                $pw = new product_warehouse;
                $pw->product_id   = $p->id;
                $pw->warehouse_id = $wid;
                $pw->manage_stock = 1;
                $pw->qte          = 0;
                $pw->save();
            }
        }
    }

    /** Create zero-qty rows per (warehouse, variant), then add each variant's qty. */
    private function seedWarehousesForVariants(Product $p, array $variants): void
    {
        foreach ($variants as $entry) {
            $pv = $entry['variant'];
            foreach ($this->warehouseIds as $wid) {
                $exists = product_warehouse::where('product_id', $p->id)
                    ->where('warehouse_id', $wid)
                    ->where('product_variant_id', $pv->id)
                    ->exists();
                if (!$exists) {
                    $pw = new product_warehouse;
                    $pw->product_id         = $p->id;
                    $pw->warehouse_id       = $wid;
                    $pw->product_variant_id = $pv->id;
                    $pw->manage_stock       = 1;
                    $pw->qte                = 0;
                    $pw->save();
                }
            }
            $this->applyStock($p, $pv->id, $entry['qty']);
        }
    }

    /**
     * Apply the stock number to the ONE selected warehouse (locked decision).
     * add = increment, set = overwrite, ignore = no-op. Null/absent qty = no-op.
     */
    private function applyStock(Product $p, $variantId, $qty): void
    {
        if ($this->stockMode === 'ignore' || $qty === null || !$this->warehouseId) {
            return;
        }
        $row = product_warehouse::where('product_id', $p->id)
            ->where('warehouse_id', $this->warehouseId);
        $row = $variantId
            ? $row->where('product_variant_id', $variantId)
            : $row->whereNull('product_variant_id');
        $pw = $row->first();

        if (!$pw) {
            $pw = new product_warehouse;
            $pw->product_id         = $p->id;
            $pw->warehouse_id       = $this->warehouseId;
            $pw->product_variant_id = $variantId;
            $pw->manage_stock       = 1;
            $pw->qte                = 0;
            $pw->save();
        }

        $pw->qte = $this->stockMode === 'set' ? (float) $qty : ((float) $pw->qte + (float) $qty);
        $pw->save();
    }
}
