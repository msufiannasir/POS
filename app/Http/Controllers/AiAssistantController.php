<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Support\AiCommand;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * AI Voice Assistant — Phase 1 (READ-ONLY).
 *
 * The browser transcribes speech → this endpoint asks the AI to turn the text into ONE
 * structured action (AiCommand) and runs it against the shop's data. Phase 1 only does
 * SEARCH / READ actions — nothing is created, changed, sold, or deleted — so it is safe
 * by construction. Every executed command is written to the activity log.
 *
 * Gated per shop by the 'voice_assistant' feature flag (EnsureFeatureEnabled on 'ai_assistant')
 * and dormant until the super-admin sets an AI key (same key as the Bill Scanner).
 */
class AiAssistantController extends BaseController
{
    public function command(Request $request)
    {
        // Read-only, product-focused for Phase 1 → require product view permission.
        $this->authorizeForUser($request->user('api'), 'view', Product::class);

        $text = trim((string) $request->input('text', ''));
        if ($text === '') {
            return response()->json(['success' => false, 'message' => "I didn't hear anything. Please try again."], 422);
        }
        if (mb_strlen($text) > 400) {
            $text = mb_substr($text, 0, 400);
        }

        $parsed = AiCommand::parse($text);
        if ($parsed['status'] !== 200) {
            return response()->json(['success' => false, 'message' => $parsed['message']], $parsed['status']);
        }

        $action = $parsed['data']['action'];
        $params = $parsed['data']['params'];
        $say    = $parsed['data']['say'];

        $cid = Tenant::id();
        $result = $this->runAction($action, $params, $cid, $say);

        // Activity log: who, what they said, the action, and a short result summary.
        try {
            ActivityLog::record('ai.command', $result['say'] ?: $text, 'ai', null, false, [
                'command' => $text,
                'action'  => $action,
                'params'  => $params,
                'count'   => is_array($result['items'] ?? null) ? count($result['items']) : null,
            ]);
        } catch (\Throwable $e) { /* logging must never break the reply */ }

        return response()->json([
            'success' => true,
            'action'  => $action,
            'say'     => $result['say'],
            'items'   => $result['items'] ?? [],
        ]);
    }

    /** Run a Phase-1 read action and return ['say' => spoken reply, 'items' => rows]. */
    private function runAction(string $action, array $params, $cid, string $say): array
    {
        switch ($action) {
            case 'search_products':
                $q = trim((string) ($params['query'] ?? ''));
                if ($q === '') return ['say' => 'What product should I search for?', 'items' => []];
                $items = $this->stockQuery($cid)
                    ->where(function ($w) use ($q) {
                        $w->where('p.name', 'like', "%{$q}%")->orWhere('p.code', 'like', "%{$q}%")->orWhere('p.salt', 'like', "%{$q}%");
                    })
                    ->orderBy('p.name')->limit(20)->get();
                return [
                    'say'   => $items->count() ? ('Found ' . $items->count() . ' product' . ($items->count() === 1 ? '' : 's') . ' for "' . $q . '".') : ('No products found for "' . $q . '".'),
                    'items' => $this->shape($items),
                ];

            case 'low_stock':
                $threshold = (float) ($params['threshold'] ?? 5);
                if ($threshold <= 0) $threshold = 5;
                $items = $this->stockQuery($cid)
                    ->havingRaw('stock <= ?', [$threshold])
                    ->orderByRaw('stock asc')->limit(50)->get();
                return [
                    'say'   => $items->count() ? ($items->count() . ' product' . ($items->count() === 1 ? '' : 's') . ' at or below ' . rtrim(rtrim(number_format($threshold, 2), '0'), '.') . ' in stock.') : 'No products are low on stock.',
                    'items' => $this->shape($items),
                ];

            case 'zero_stock':
                $items = $this->stockQuery($cid)
                    ->havingRaw('stock <= 0')
                    ->orderBy('p.name')->limit(50)->get();
                return [
                    'say'   => $items->count() ? ($items->count() . ' product' . ($items->count() === 1 ? '' : 's') . ' are out of stock.') : 'Nothing is out of stock.',
                    'items' => $this->shape($items),
                ];

            case 'product_stock':
                $name = trim((string) ($params['name'] ?? ''));
                if ($name === '') return ['say' => 'Which product\'s stock do you want?', 'items' => []];
                $row = $this->stockQuery($cid)
                    ->where(function ($w) use ($name) {
                        $w->where('p.name', 'like', "%{$name}%")->orWhere('p.code', 'like', "%{$name}%");
                    })
                    ->orderByRaw('CASE WHEN p.name = ? THEN 0 ELSE 1 END', [$name])
                    ->limit(5)->get();
                if (!$row->count()) return ['say' => 'I could not find "' . $name . '".', 'items' => []];
                $top = $row->first();
                return [
                    'say'   => $top->name . ' has ' . rtrim(rtrim(number_format((float) $top->stock, 2), '0'), '.') . ' in stock.',
                    'items' => $this->shape($row),
                ];

            case 'help':
                return ['say' => 'You can ask me to search a product, show low or out-of-stock items, or check a product\'s stock.', 'items' => []];

            default:
                return ['say' => $say ?: "Sorry, I can only search products and check stock for now.", 'items' => []];
        }
    }

    /** Base query: products for this company with their total stock (summed across warehouses). */
    private function stockQuery($cid)
    {
        return DB::table('products as p')
            ->leftJoin('product_warehouse as pw', function ($j) {
                $j->on('pw.product_id', '=', 'p.id')->whereNull('pw.product_variant_id')->whereNull('pw.deleted_at');
            })
            ->whereNull('p.deleted_at')
            ->when($cid, fn($qq) => $qq->where('p.company_id', $cid))
            ->where('p.type', '!=', 'is_service')
            ->groupBy('p.id', 'p.name', 'p.code', 'p.price', 'p.cost')
            ->select('p.id', 'p.name', 'p.code', 'p.price', 'p.cost', DB::raw('COALESCE(SUM(pw.qte),0) as stock'));
    }

    private function shape($rows): array
    {
        return collect($rows)->map(fn($r) => [
            'id'    => $r->id,
            'name'  => $r->name,
            'code'  => $r->code,
            'price' => (float) $r->price,
            'cost'  => (float) $r->cost,
            'stock' => (float) $r->stock,
        ])->values()->all();
    }
}
