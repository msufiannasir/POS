<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

/**
 * AI Bill Scanner — provider-agnostic reader.
 *
 * Reads a base64 JPEG of a bill/receipt with the super-admin's chosen provider
 * (Claude / OpenAI / Gemini) and returns normalized structured data:
 *   { currency, items:[{name,qty,unit_price,discount,line_total}], subtotal, discount_total, grand_total }
 *
 * run() never throws to the caller — it returns ['status','message','data'] so the
 * controller can respond with a clean HTTP status + a cashier-friendly message.
 */
class BillExtractor
{
    public const PROVIDERS = ['claude', 'openai', 'gemini'];
    private const TIMEOUT = 60;
    private const MAX_TOKENS = 4000;

    public static function activeProvider(): string
    {
        $p = strtolower((string) config('services.ai.provider', 'claude'));
        return in_array($p, self::PROVIDERS, true) ? $p : 'claude';
    }

    /** services.* config section for a provider ('claude' lives under 'anthropic'). */
    public static function configSection(string $provider): string
    {
        return $provider === 'claude' ? 'anthropic' : $provider;
    }

    public static function keyFor(string $provider): string
    {
        return (string) config('services.' . self::configSection($provider) . '.key');
    }

    public static function modelFor(string $provider): string
    {
        return (string) config('services.' . self::configSection($provider) . '.model');
    }

    public static function defaultModel(string $provider): string
    {
        return [
            'claude' => 'claude-opus-4-8',
            'openai' => 'gpt-4o',
            'gemini' => 'gemini-3-flash-preview',
        ][$provider] ?? 'claude-opus-4-8';
    }

    /** @return array{status:int,message:?string,data:?array} */
    public static function run(string $base64Jpeg): array
    {
        $provider = self::activeProvider();
        $key = self::keyFor($provider);
        if ($key === '') {
            return ['status' => 503, 'message' => 'AI Bill Scanner is not configured on the server (missing API key).', 'data' => null];
        }
        $model = self::modelFor($provider) ?: self::defaultModel($provider);

        try {
            switch ($provider) {
                case 'openai': $raw = self::callOpenAI($key, $model, $base64Jpeg); break;
                case 'gemini': $raw = self::callGemini($key, $model, $base64Jpeg); break;
                default:       $raw = self::callClaude($key, $model, $base64Jpeg); break;
            }
        } catch (\RuntimeException $e) {
            return ['status' => $e->getCode() ?: 502, 'message' => $e->getMessage(), 'data' => null];
        } catch (\Throwable $e) {
            return ['status' => 502, 'message' => 'Could not reach the AI service. Check the internet connection and try again.', 'data' => null];
        }

        $data = self::decodeJson($raw);
        if (!is_array($data) || !isset($data['items'])) {
            return ['status' => 422, 'message' => 'Could not read the bill clearly. Try a sharper, well-lit photo.', 'data' => null];
        }

        return ['status' => 200, 'message' => null, 'data' => $data];
    }

    // ---------------------------------------------------------------- Claude
    private static function callClaude(string $key, string $model, string $base64): string
    {
        $resp = Http::withHeaders([
            'x-api-key'         => $key,
            'anthropic-version' => '2023-06-01',
            'content-type'      => 'application/json',
        ])->timeout(self::TIMEOUT)->post('https://api.anthropic.com/v1/messages', [
            'model'      => $model,
            'max_tokens' => self::MAX_TOKENS,
            'output_config' => ['format' => ['type' => 'json_schema', 'schema' => self::schema(true)]],
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $base64]],
                    ['type' => 'text', 'text' => self::prompt()],
                ],
            ]],
        ]);

        if (!$resp->successful()) {
            throw new \RuntimeException(data_get($resp->json(), 'error.message', 'The AI service returned an error.'), 502);
        }
        $body = $resp->json();
        if (($body['stop_reason'] ?? null) === 'refusal') {
            throw new \RuntimeException('The AI declined to read this image. Try a clearer photo of the bill.', 422);
        }
        $text = '';
        foreach ($body['content'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'text') {
                $text .= $block['text'] ?? '';
            }
        }
        return $text;
    }

    // ---------------------------------------------------------------- OpenAI
    private static function callOpenAI(string $key, string $model, string $base64): string
    {
        // JSON mode (not strict json_schema) so any vision-capable model id the super-admin
        // enters works; the exact shape is pinned by the prompt + normalized downstream.
        $resp = Http::withHeaders([
            'Authorization' => 'Bearer ' . $key,
            'Content-Type'  => 'application/json',
        ])->timeout(self::TIMEOUT)->post('https://api.openai.com/v1/chat/completions', [
            'model' => $model,
            'response_format' => ['type' => 'json_object'],
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => self::prompt()],
                    ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . $base64]],
                ],
            ]],
        ]);

        if (!$resp->successful()) {
            throw new \RuntimeException(data_get($resp->json(), 'error.message', 'The AI service returned an error.'), 502);
        }
        $body = $resp->json();
        if (data_get($body, 'choices.0.message.refusal')) {
            throw new \RuntimeException('The AI declined to read this image. Try a clearer photo of the bill.', 422);
        }
        return (string) data_get($body, 'choices.0.message.content', '');
    }

    // ---------------------------------------------------------------- Gemini
    // Google's free tier is flaky: individual flash models go 503 "overloaded", 404 "no longer
    // available", or simply HANG with no response (e.g. gemini-3.8-flash). So we try the configured
    // model first, then fall back across known-good flash models, retrying transient failures. A
    // per-request cap keeps a hanging model from eating the whole budget before we move on.
    private const GEMINI_FALLBACKS = ['gemini-3-flash-preview', 'gemini-flash-latest', 'gemini-flash-lite-latest'];
    private const GEMINI_ATTEMPT_TIMEOUT = 30;

    private static function callGemini(string $key, string $model, string $base64): string
    {
        $candidates = array_values(array_unique(array_filter(array_merge([$model], self::GEMINI_FALLBACKS))));
        $payload = [
            'contents' => [[
                'parts' => [
                    ['inline_data' => ['mime_type' => 'image/jpeg', 'data' => $base64]],
                    ['text' => self::prompt()],
                ],
            ]],
            'generationConfig' => ['response_mime_type' => 'application/json'],
        ];
        $lastErr = 'The AI service is busy right now. Please try again in a moment.';

        foreach ($candidates as $i => $m) {
            $maxAttempts = $i === 0 ? 2 : 1;   // retry the configured model once on a transient blip
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                try {
                    $resp = Http::connectTimeout(12)->timeout(self::GEMINI_ATTEMPT_TIMEOUT)->post(
                        'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($m) . ':generateContent?key=' . $key,
                        $payload
                    );
                } catch (\Throwable $e) {
                    $lastErr = 'The AI service took too long to respond. Please try again.';
                    continue;   // timeout / connection error → retry or next model
                }

                if ($resp->successful()) {
                    $body = $resp->json();
                    if (data_get($body, 'promptFeedback.blockReason')) {
                        throw new \RuntimeException('The AI declined to read this image. Try a clearer photo of the bill.', 422);
                    }
                    $text = '';
                    foreach (data_get($body, 'candidates.0.content.parts', []) as $part) {
                        $text .= $part['text'] ?? '';
                    }
                    return $text;
                }

                $status = $resp->status();
                $apiMsg = (string) data_get($resp->json(), 'error.message', '');
                if (in_array($status, [429, 500, 503], true)) { $lastErr = $apiMsg ?: $lastErr; continue; }  // overloaded → retry / next
                if ($status === 404) { $lastErr = $apiMsg ?: 'The AI model is unavailable.'; break; }        // bad model → next model
                // 400 (bad key/request), 403 (no access), etc. — not recoverable by switching models.
                throw new \RuntimeException($apiMsg ?: 'The AI service returned an error.', 502);
            }
        }
        throw new \RuntimeException($lastErr, 502);
    }

    // ---------------------------------------------------------------- shared
    private static function prompt(): string
    {
        return implode("\n", [
            'You are reading a photographed sales bill / shop receipt. Extract every product line item.',
            'Return ONLY a JSON object with EXACTLY this shape (no markdown, no commentary):',
            '{',
            '  "currency": "<code or symbol, or empty string>",',
            '  "items": [ { "name": "<product text>", "qty": <number>, "unit_price": <number>, "discount": <number>, "line_total": <number> } ],',
            '  "subtotal": <number>, "discount_total": <number>, "grand_total": <number>',
            '}',
            'Use plain numbers only (no currency symbols, no thousands separators). If a value is not shown, use 0.',
            'Do not invent products or lines.',
        ]);
    }

    private static function schema(bool $strict): array
    {
        $item = [
            'type' => 'object',
            'properties' => [
                'name'       => ['type' => 'string'],
                'qty'        => ['type' => 'number'],
                'unit_price' => ['type' => 'number'],
                'discount'   => ['type' => 'number'],
                'line_total' => ['type' => 'number'],
            ],
            'required' => ['name', 'qty', 'unit_price', 'discount', 'line_total'],
        ];
        if ($strict) {
            $item['additionalProperties'] = false;
        }
        $root = [
            'type' => 'object',
            'properties' => [
                'currency'       => ['type' => 'string'],
                'items'          => ['type' => 'array', 'items' => $item],
                'subtotal'       => ['type' => 'number'],
                'discount_total' => ['type' => 'number'],
                'grand_total'    => ['type' => 'number'],
            ],
            'required' => ['currency', 'items', 'subtotal', 'discount_total', 'grand_total'],
        ];
        if ($strict) {
            $root['additionalProperties'] = false;
        }
        return $root;
    }

    /** Decode the model's JSON text, tolerating ```json fences / stray prose. */
    private static function decodeJson(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $data = json_decode($text, true);
        if (is_array($data)) {
            return $data;
        }
        // Fallback: pull the first {...} block out of fenced / chatty output.
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $data = json_decode($m[0], true);
            return is_array($data) ? $data : null;
        }
        return null;
    }
}
