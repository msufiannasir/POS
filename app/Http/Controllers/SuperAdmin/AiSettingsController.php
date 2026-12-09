<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Support\BillExtractor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * Platform-wide AI settings (super-admin only).
 *
 * Lets the super-admin choose the AI provider (Claude / OpenAI / Gemini) and set its API
 * key + model for the AI Bill Scanner, without editing the server .env by hand. Only the
 * whitelisted AI_* / ANTHROPIC_* / OPENAI_* / GEMINI_* keys can ever be written, and the
 * secrets are never returned to the browser — only a masked preview.
 *
 * WHO CAN USE the scanner (per shop) is a separate control: the `bill_scanner` feature flag
 * in Super-admin → Feature Control. This panel only holds the shared credentials.
 */
class AiSettingsController extends Controller
{
    /** provider => [env key name, env model name]. */
    private const MAP = [
        'claude' => ['ANTHROPIC_API_KEY', 'ANTHROPIC_MODEL'],
        'openai' => ['OPENAI_API_KEY', 'OPENAI_MODEL'],
        'gemini' => ['GEMINI_API_KEY', 'GEMINI_MODEL'],
    ];

    private const ALLOWED = [
        'AI_PROVIDER',
        'ANTHROPIC_API_KEY', 'ANTHROPIC_MODEL',
        'OPENAI_API_KEY', 'OPENAI_MODEL',
        'GEMINI_API_KEY', 'GEMINI_MODEL',
    ];

    /** Current provider + per-provider status. Secrets are masked, never raw. */
    public function show()
    {
        return response()->json([
            'success'   => true,
            'provider'  => BillExtractor::activeProvider(),
            'providers' => $this->statuses(),
        ]);
    }

    /** Save the active provider + its key/model into .env, then clear the config cache. */
    public function update(Request $request)
    {
        $request->validate([
            'provider' => 'required|in:claude,openai,gemini',
            'api_key'  => 'nullable|string|max:300|regex:/^[A-Za-z0-9._\-]*$/',   // allow "." (Google AQ.… keys)
            'clear'    => 'nullable|boolean',
            'model'    => 'nullable|string|max:80|regex:/^[A-Za-z0-9._\-]*$/',
        ]);

        $provider = $request->input('provider');
        [$keyEnv, $modelEnv] = self::MAP[$provider];

        $pairs = ['AI_PROVIDER' => $provider];

        // Key: explicit clear wins; otherwise only overwrite when a new key was typed.
        if ($request->boolean('clear')) {
            $pairs[$keyEnv] = '';
        } elseif (trim((string) $request->input('api_key')) !== '') {
            $pairs[$keyEnv] = trim((string) $request->input('api_key'));
        }

        // Model always written for the chosen provider (defaults per provider).
        $pairs[$modelEnv] = trim((string) $request->input('model')) ?: BillExtractor::defaultModel($provider);

        $this->putEnv($pairs);

        // Re-read config from .env next request. config:clear (NOT config:cache in a web
        // request — that races the frontend polls and can 500 the app).
        try {
            Artisan::call('config:clear');
        } catch (\Throwable $e) {
            // Non-fatal: value is written; it loads on next boot regardless.
        }

        // Re-report from the just-written values (config() is stale within this request).
        return response()->json([
            'success'   => true,
            'provider'  => $provider,
            'providers' => $this->statuses($pairs),
        ]);
    }

    /**
     * Build per-provider {configured, masked, model}. If $overrides is given (freshly
     * written env pairs), those take precedence over the stale in-request config.
     */
    private function statuses(array $overrides = []): array
    {
        $out = [];
        foreach (self::MAP as $provider => [$keyEnv, $modelEnv]) {
            $key = array_key_exists($keyEnv, $overrides)
                ? (string) $overrides[$keyEnv]
                : BillExtractor::keyFor($provider);
            $model = array_key_exists($modelEnv, $overrides)
                ? (string) $overrides[$modelEnv]
                : (BillExtractor::modelFor($provider) ?: BillExtractor::defaultModel($provider));

            $out[$provider] = [
                'configured' => $key !== '',
                'masked'     => $this->mask($key),
                'model'      => $model ?: BillExtractor::defaultModel($provider),
            ];
        }
        return $out;
    }

    /** Show "sk-ant…ABCD" — never the full secret. */
    private function mask(string $key): ?string
    {
        if ($key === '') {
            return null;
        }
        if (strlen($key) <= 10) {
            return str_repeat('•', max(0, strlen($key) - 2)) . substr($key, -2);
        }
        return substr($key, 0, 6) . '…' . substr($key, -4);
    }

    /** Update-or-append only the whitelisted keys in .env. */
    private function putEnv(array $pairs): void
    {
        $path = base_path('.env');
        $content = file_exists($path) ? file_get_contents($path) : '';

        foreach ($pairs as $key => $value) {
            if (!in_array($key, self::ALLOWED, true)) {
                continue; // never write anything outside the whitelist
            }
            $value = (string) $value;
            $line  = $key . '=' . (preg_match('/\s/', $value) ? '"' . $value . '"' : $value);
            $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';

            if (preg_match($pattern, $content)) {
                $content = preg_replace_callback($pattern, fn () => $line, $content);
            } else {
                $content = rtrim($content, "\n") . "\n" . $line . "\n";
            }
        }

        file_put_contents($path, $content);
    }
}
