<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\DB;
use App\Core\Env;
use App\Core\Log;

/**
 * Multi-provider AI gateway (spec section 17).
 * - Keys are stored encrypted and only decrypted for the outgoing request.
 * - Providers are tried in priority order; a failure falls through to the next one.
 * - Every call is logged to ai_usage (tokens, cost where known, error) without prompt text.
 */
final class Ai
{
    public const PROVIDERS = [
        'local' => ['label' => 'Free local AI (runs on this server)', 'default_model' => 'gemma3:4b', 'models' => ['gemma3:4b', 'qwen2.5:3b', 'llama3.2:3b'], 'no_key' => true],
        'anthropic' => ['label' => 'Anthropic Claude', 'default_model' => 'claude-opus-5-5', 'models' => ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5']],
        'openai' => ['label' => 'OpenAI', 'default_model' => '', 'models' => [], 'url' => 'https://api.openai.com/v1/chat/completions'],
        'gemini' => ['label' => 'Google Gemini', 'default_model' => '', 'models' => []],
        'deepseek' => ['label' => 'DeepSeek', 'default_model' => '', 'models' => [], 'url' => 'https://api.deepseek.com/chat/completions'],
        'groq' => ['label' => 'Groq', 'default_model' => '', 'models' => [], 'url' => 'https://api.groq.com/openai/v1/chat/completions'],
    ];

    /** USD per million tokens [input, output]. Only models whose prices we know; others show "not tracked". */
    private const PRICES = [
        'claude-opus-5-5' => [4.00, 20.00],
        'claude-sonnet-5-5' => [2.00, 10.00],
        'claude-haiku-5-5' => [0.10, 0.50],
    ];

    /** Models that accept Anthropic's server-side refusal fallback. */
    private const FALLBACK_MODELS = ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-opus-5', 'claude-fable-5-2', 'claude-fable-5-1'];

    public static function enabledProviders(): array
    {
        if (!DB::tableExists('ai_providers')) {
            return [];
        }
        return DB::all("SELECT * FROM ai_providers WHERE is_enabled = 1 AND api_key_enc IS NOT NULL AND model <> '' ORDER BY priority, id");
    }

    public static function configured(): bool
    {
        return (bool) self::enabledProviders();
    }

    /**
     * Ask for a JSON object matching $schema. Tries each enabled provider in order.
     *
     * @return array{data: array, provider: string, model: string}
     */
    public static function json(string $purpose, string $system, string $user, array $schema, string $effort = 'low', ?int $onlyProviderId = null): array
    {
        $providers = self::enabledProviders();
        if ($onlyProviderId !== null) {
            $providers = array_values(array_filter(
                DB::all('SELECT * FROM ai_providers WHERE id = ?', [$onlyProviderId]),
                fn($p) => $p['api_key_enc'] && $p['model'] !== ''
            ));
        }
        if (!$providers) {
            throw new AiUnavailable('No AI provider is set up. An administrator adds an API key in Settings → AI providers.');
        }
        $errors = [];
        foreach ($providers as $p) {
            $t0 = microtime(true);
            try {
                $r = self::call($p, $system, $user, $schema, $effort);
                self::usage($p['provider'], $r['model'], $purpose, $r['in'], $r['out'], true, null, $t0);
                DB::run('UPDATE ai_providers SET last_ok_at = UTC_TIMESTAMP() WHERE id = ?', [$p['id']]);
                return ['data' => $r['data'], 'provider' => $p['provider'], 'model' => $r['model']];
            } catch (\Throwable $e) {
                $msg = mb_substr($e->getMessage(), 0, 480);
                self::usage($p['provider'], $p['model'], $purpose, 0, 0, false, $msg, $t0);
                DB::run('UPDATE ai_providers SET last_error = ?, last_error_at = UTC_TIMESTAMP() WHERE id = ?', [$msg, $p['id']]);
                $errors[] = self::PROVIDERS[$p['provider']]['label'] . ': ' . $msg;
            }
        }
        throw new AiUnavailable(implode(' | ', $errors));
    }

    /** @return array{data: array, model: string, in: int, out: int} */
    private static function call(array $p, string $system, string $user, array $schema, string $effort): array
    {
        $key = $p['provider'] === 'local' ? '' : Crypto::decrypt($p['api_key_enc']);
        return match ($p['provider']) {
            'local' => self::local($p['model'], $system, $user, $schema),
            'anthropic' => self::anthropic($key, $p['model'], $system, $user, $schema, $effort),
            'gemini' => self::gemini($key, $p['model'], $system, $user, $schema),
            'openai', 'deepseek', 'groq' => self::openaiCompatible($p['provider'], $key, $p['model'], $system, $user, $schema),
            default => throw new \RuntimeException('Unknown provider'),
        };
    }

    private static function anthropic(string $key, string $model, string $system, string $user, array $schema, string $effort): array
    {
        $url = rtrim((string) Env::get('AI_ANTHROPIC_BASE_URL', 'https://api.anthropic.com'), '/') . '/v1/messages';
        $body = [
            'model' => $model,
            'max_tokens' => 16000,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
            'output_config' => ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        ];
        $headers = ['x-api-key: ' . $key, 'anthropic-version: 2026-10-21'];
        if (in_array($model, self::FALLBACK_MODELS, true)) {
            // If a safety classifier declines, the API retries on a suitable model within the same call.
            $body['fallbacks'] = 'default';
            $headers[] = 'anthropic-beta: server-side-fallback-2026-07-01';
        }
        $r = self::post($url, $headers, $body);
        $stop = $r['stop_reason'] ?? null;
        if ($stop === 'refusal') {
            throw new \RuntimeException('The model declined to process this email.');
        }
        if ($stop === 'max_tokens') {
            throw new \RuntimeException('The answer was cut off (too long).');
        }
        $text = '';
        foreach ($r['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'];
            }
        }
        return [
            'data' => self::decode($text),
            'model' => (string) ($r['model'] ?? $model),
            'in' => (int) (($r['usage']['input_tokens'] ?? 0) + ($r['usage']['cache_read_input_tokens'] ?? 0) + ($r['usage']['cache_creation_input_tokens'] ?? 0)),
            'out' => (int) ($r['usage']['output_tokens'] ?? 0),
        ];
    }

    /** Characters of conversation to send. A small local model on a small server needs short prompts. */
    public static function promptBudget(): int
    {
        $first = self::enabledProviders()[0]['provider'] ?? '';
        return $first === 'local' ? 10000 : 40000;
    }

    /** Ollama on the same server (http://127.0.0.1:11434). Free and private; nothing leaves the VPS. */
    private static function local(string $model, string $system, string $user, array $schema): array
    {
        $url = rtrim((string) Env::get('AI_LOCAL_URL', 'http://127.0.0.1:11434'), '/') . '/api/chat';
        $body = [
            'model' => $model,
            'stream' => false,
            'keep_alive' => '30m',
            'format' => $schema,
            'options' => ['temperature' => 0.3, 'num_ctx' => 8192, 'num_predict' => 1200, 'repeat_penalty' => 1.15],
            'messages' => [
                ['role' => 'system', 'content' => $system . "\n\nReply with one JSON object only, matching this JSON Schema:\n" . json_encode($schema)],
                ['role' => 'user', 'content' => $user],
            ],
        ];
        $r = self::post($url, [], $body, 900);
        if (($r['done_reason'] ?? '') === 'length') {
            throw new \RuntimeException('The answer was cut off (too long).');
        }
        return [
            'data' => self::decode((string) ($r['message']['content'] ?? '')),
            'model' => $model . ' (local)',
            'in' => (int) ($r['prompt_eval_count'] ?? 0),
            'out' => (int) ($r['eval_count'] ?? 0),
        ];
    }

    private static function openaiCompatible(string $provider, string $key, string $model, string $system, string $user, array $schema): array
    {
        $body = ['model' => $model, 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]];
        if ($provider === 'openai') {
            $body['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => 'result', 'strict' => true, 'schema' => $schema]];
        } else {
            $body['messages'][0]['content'] .= "\n\nReply with one JSON object only, matching this JSON Schema:\n" . json_encode($schema);
            $body['response_format'] = ['type' => 'json_object'];
        }
        $r = self::post(self::PROVIDERS[$provider]['url'], ['Authorization: Bearer ' . $key], $body);
        $choice = $r['choices'][0] ?? [];
        if (($choice['finish_reason'] ?? '') === 'length') {
            throw new \RuntimeException('The answer was cut off (too long).');
        }
        if (!empty($choice['message']['refusal'])) {
            throw new \RuntimeException('The model declined to process this email.');
        }
        return [
            'data' => self::decode((string) ($choice['message']['content'] ?? '')),
            'model' => (string) ($r['model'] ?? $model),
            'in' => (int) ($r['usage']['prompt_tokens'] ?? 0),
            'out' => (int) ($r['usage']['completion_tokens'] ?? 0),
        ];
    }

    private static function gemini(string $key, string $model, string $system, string $user, array $schema): array
    {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system . "\n\nReply with one JSON object only, matching this JSON Schema:\n" . json_encode($schema)]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
            'generationConfig' => ['responseMimeType' => 'application/json'],
        ];
        $r = self::post($url, ['x-goog-api-key: ' . $key], $body);
        $cand = $r['candidates'][0] ?? null;
        if (!$cand) {
            throw new \RuntimeException('No answer returned' . (isset($r['promptFeedback']['blockReason']) ? ' (blocked: ' . $r['promptFeedback']['blockReason'] . ')' : ''));
        }
        if (($cand['finishReason'] ?? '') === 'MAX_TOKENS') {
            throw new \RuntimeException('The answer was cut off (too long).');
        }
        $text = implode('', array_map(fn($p) => $p['text'] ?? '', $cand['content']['parts'] ?? []));
        return [
            'data' => self::decode($text),
            'model' => $model,
            'in' => (int) ($r['usageMetadata']['promptTokenCount'] ?? 0),
            'out' => (int) ($r['usageMetadata']['candidatesTokenCount'] ?? 0),
        ];
    }

    private static function post(string $url, array $headers, array $body, int $timeout = 240): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new \RuntimeException('Could not reach the AI service: ' . $err . (str_contains($url, '127.0.0.1') ? ' (is the local AI installed and running?)' : ''));
        }
        $data = json_decode((string) $raw, true);
        if ($code < 200 || $code >= 300) {
            $msg = $data['error']['message'] ?? $data['error']['status'] ?? (is_string($data['error'] ?? null) ? $data['error'] : null) ?? mb_substr((string) $raw, 0, 200);
            $hint = match (true) {
                $code === 401 || $code === 403 => ' (check the API key)',
                $code === 404 => ' (check the model name)',
                $code === 429 => ' (rate limit or credit exhausted)',
                $code === 529 || $code >= 500 => ' (provider temporarily unavailable)',
                default => '',
            };
            throw new \RuntimeException("HTTP {$code}: {$msg}{$hint}");
        }
        if (!is_array($data)) {
            throw new \RuntimeException('The AI service returned an unreadable response.');
        }
        return $data;
    }

    private static function decode(string $text): array
    {
        $text = trim($text);
        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $text);
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            throw new \RuntimeException('The AI answer was not valid JSON.');
        }
        return $data;
    }

    private static function usage(string $provider, string $model, string $purpose, int $in, int $out, bool $ok, ?string $error, float $t0): void
    {
        $price = self::PRICES[$model] ?? null;
        $cost = $price ? round($in / 1e6 * $price[0] + $out / 1e6 * $price[1], 5) : null;
        try {
            DB::run(
                'INSERT INTO ai_usage (provider, model, purpose, input_tokens, output_tokens, cost_usd, ok, error, duration_ms, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
                [$provider, mb_substr($model, 0, 100), $purpose, $in, $out, $cost, $ok ? 1 : 0, $error, (int) ((microtime(true) - $t0) * 1000)]
            );
        } catch (\Throwable $e) {
            Log::error('AI usage log failed', ['error' => $e->getMessage()]);
        }
    }
}
