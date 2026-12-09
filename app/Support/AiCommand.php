<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

/**
 * AI Voice Assistant — natural-language command → structured action (Phase 1: read-only).
 *
 * Takes the user's spoken text (already transcribed by the browser) and asks the
 * super-admin's configured AI provider (Claude / OpenAI / Gemini — reusing BillExtractor's
 * provider/key/model config) to turn it into ONE structured action the controller can run:
 *   { "action": "search_products|low_stock|zero_stock|product_stock|help|unknown",
 *     "params": { ... }, "say": "<short spoken reply>" }
 *
 * parse() never throws — it returns ['status','message','data'] like BillExtractor.
 * Phase 1 intentionally exposes only READ/SEARCH actions (no writes, nothing irreversible).
 */
class AiCommand
{
    private const TIMEOUT = 30;
    private const MAX_TOKENS = 600;

    /** The read-only actions Phase 1 understands (kept in sync with the controller dispatcher). */
    public const ACTIONS = ['search_products', 'low_stock', 'zero_stock', 'product_stock', 'help', 'unknown'];

    /** @return array{status:int,message:?string,data:?array} */
    public static function parse(string $userText): array
    {
        $provider = BillExtractor::activeProvider();
        $key = BillExtractor::keyFor($provider);
        if ($key === '') {
            return ['status' => 503, 'message' => 'The AI assistant is not configured on the server (missing API key).', 'data' => null];
        }
        $model = BillExtractor::modelFor($provider) ?: BillExtractor::defaultModel($provider);

        try {
            switch ($provider) {
                case 'openai': $raw = self::callOpenAI($key, $model, $userText); break;
                case 'gemini': $raw = self::callGemini($key, $model, $userText); break;
                default:       $raw = self::callClaude($key, $model, $userText); break;
            }
        } catch (\RuntimeException $e) {
            return ['status' => $e->getCode() ?: 502, 'message' => $e->getMessage(), 'data' => null];
        } catch (\Throwable $e) {
            return ['status' => 502, 'message' => 'Could not reach the AI service. Check the internet connection and try again.', 'data' => null];
        }

        $data = self::decodeJson($raw);
        if (!is_array($data) || !isset($data['action'])) {
            return ['status' => 422, 'message' => "Sorry, I didn't catch that. Please try again.", 'data' => null];
        }
        $action = in_array($data['action'], self::ACTIONS, true) ? $data['action'] : 'unknown';
        return ['status' => 200, 'message' => null, 'data' => [
            'action' => $action,
            'params' => is_array($data['params'] ?? null) ? $data['params'] : [],
            'say'    => trim((string) ($data['say'] ?? '')),
        ]];
    }

    private static function prompt(string $userText): string
    {
        return implode("\n", [
            'You are a point-of-sale (POS) voice assistant. Convert the shopkeeper\'s spoken request into ONE action.',
            'ONLY these READ-ONLY actions are allowed (never invent others, never write/delete/sell):',
            '  - search_products: params {"query": "<product name or code the user asked for>"}',
            '  - low_stock: params {"threshold": <number, default 5>}  — products at/below a low quantity',
            '  - zero_stock: params {}  — products that are out of stock',
            '  - product_stock: params {"name": "<a single product name/code>"}  — how much of one product is in stock',
            '  - help: params {}  — the user asked what you can do',
            '  - unknown: params {}  — the request is not one of the above or is unclear',
            'Return ONLY a JSON object (no markdown): {"action":"<one of the above>","params":{...},"say":"<one short friendly spoken reply under 15 words>"}.',
            'The user said: "' . str_replace('"', "'", $userText) . '"',
        ]);
    }

    // ---------------------------------------------------------------- Claude
    private static function callClaude(string $key, string $model, string $text): string
    {
        $resp = Http::withHeaders([
            'x-api-key'         => $key,
            'anthropic-version' => '2023-06-01',
            'content-type'      => 'application/json',
        ])->timeout(self::TIMEOUT)->post('https://api.anthropic.com/v1/messages', [
            'model'      => $model,
            'max_tokens' => self::MAX_TOKENS,
            'messages'   => [['role' => 'user', 'content' => self::prompt($text)]],
        ]);
        if (!$resp->successful()) {
            throw new \RuntimeException(data_get($resp->json(), 'error.message', 'The AI service returned an error.'), 502);
        }
        $out = '';
        foreach ($resp->json()['content'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'text') $out .= $block['text'] ?? '';
        }
        return $out;
    }

    // ---------------------------------------------------------------- OpenAI
    private static function callOpenAI(string $key, string $model, string $text): string
    {
        $resp = Http::withHeaders([
            'Authorization' => 'Bearer ' . $key,
            'Content-Type'  => 'application/json',
        ])->timeout(self::TIMEOUT)->post('https://api.openai.com/v1/chat/completions', [
            'model' => $model,
            'response_format' => ['type' => 'json_object'],
            'messages' => [['role' => 'user', 'content' => self::prompt($text)]],
        ]);
        if (!$resp->successful()) {
            throw new \RuntimeException(data_get($resp->json(), 'error.message', 'The AI service returned an error.'), 502);
        }
        return (string) data_get($resp->json(), 'choices.0.message.content', '');
    }

    // ---------------------------------------------------------------- Gemini
    private static function callGemini(string $key, string $model, string $text): string
    {
        $candidates = array_values(array_unique(array_filter([$model, 'gemini-3-flash-preview', 'gemini-flash-latest'])));
        $payload = [
            'contents' => [['parts' => [['text' => self::prompt($text)]]]],
            'generationConfig' => ['response_mime_type' => 'application/json'],
        ];
        $lastErr = 'The AI service is busy right now. Please try again in a moment.';
        foreach ($candidates as $m) {
            try {
                $resp = Http::connectTimeout(12)->timeout(self::TIMEOUT)->post(
                    'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($m) . ':generateContent?key=' . $key,
                    $payload
                );
            } catch (\Throwable $e) { $lastErr = 'The AI service took too long to respond.'; continue; }
            if ($resp->successful()) {
                $out = '';
                foreach (data_get($resp->json(), 'candidates.0.content.parts', []) as $part) $out .= $part['text'] ?? '';
                return $out;
            }
            if (in_array($resp->status(), [429, 500, 503, 404], true)) { $lastErr = (string) data_get($resp->json(), 'error.message', $lastErr); continue; }
            throw new \RuntimeException((string) data_get($resp->json(), 'error.message', 'The AI service returned an error.'), 502);
        }
        throw new \RuntimeException($lastErr, 502);
    }

    private static function decodeJson(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') return null;
        $data = json_decode($text, true);
        if (is_array($data)) return $data;
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $data = json_decode($m[0], true);
            return is_array($data) ? $data : null;
        }
        return null;
    }
}
