<?php

namespace App\Services\AI;

use App\Models\AiGenerationSession;
use App\Models\AiProvider;
use App\Models\AiRequestLog;
use App\Models\MediaFile;
use App\Services\AI\Adapters\AIAdapterInterface;
use App\Services\AI\Adapters\ClaudeAdapter;
use App\Services\AI\Adapters\FakeBulkAdapter;
use App\Services\AI\Adapters\GeminiAdapter;
use App\Services\AI\Adapters\OpenAIAdapter;
use App\Services\Media\MediaDiskService;
use App\Services\Settings\UploadSettingService;
use App\Support\EncodingGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class AIManager
{
    private AIProviderPool $pool;

    public function __construct(AIProviderPool $pool)
    {
        $this->pool = $pool;
    }

    /**
     * Generate content via unified AI gateway.
     */
    public function generate(array $payload, array $options = []): array
    {
        if (! ($options['reuse_completed'] ?? false)) {
            return $this->generateRequest($payload, $options);
        }
        $context = $options['context_id'] ?? throw new \RuntimeException('CONTENT_OPERATION_ID_REQUIRED');
        $fingerprint = hash('sha256', json_encode([$payload, $options], JSON_THROW_ON_ERROR));
        $lock = Cache::lock('ai-content-'.hash('sha256', $context), 180);
        if (! $lock->get()) {
            throw new \RuntimeException('CONTENT_OPERATION_IN_PROGRESS');
        }
        try {
            $session = AiGenerationSession::firstOrCreate(['context_id' => $context], [
                'status' => 'active', 'task_type' => $options['task_type'] ?? 'content',
            ]);
            if ($session->request_sha256 && ! hash_equals($session->request_sha256, $fingerprint)) {
                throw new \RuntimeException('CONTENT_OPERATION_PAYLOAD_CHANGED');
            }
            if ($session->result_json !== null) {
                return $session->result_json;
            }
            $session->update(['request_sha256' => $fingerprint]);
            $result = $this->generateRequest($payload, $options);
            $session->refresh()->update(['result_json' => $result, 'status' => 'completed']);

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function generateRequest(array $payload, array $options): array
    {
        if (isset($options['max_input_bytes']) && strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > $options['max_input_bytes']) {
            throw new \RuntimeException('CONTENT_CONTEXT_TOO_LARGE');
        }
        if (array_intersect((array) ($options['required_capabilities'] ?? []), ['vision', 'image_generation', 'image_editing', 'research']) !== []) {
            throw new \RuntimeException('UNSUPPORTED_TEXT_ADAPTER_CAPABILITY');
        }
        // A byte bound is conservative for multilingual input; do not divide by
        // four when enforcing a configured context/cost ceiling.
        $options['estimated_input_tokens'] ??= strlen(json_encode($payload, JSON_THROW_ON_ERROR));
        $taskType = $options['task_type'] ?? 'general';
        $contextId = $options['context_id'] ?? null;
        $allowFallback = $options['allow_fallback'] ?? ($taskType === 'product_content' ? (bool) config('ai.production.allow_fallback', false) : true);
        $maxAttempts = $options['max_attempts'] ?? (int) config('ai.production.max_attempts', 3);

        $session = null;
        $provider = null;

        // 1. Context Consistency
        if ($contextId) {
            $session = AiGenerationSession::firstOrCreate(
                ['context_id' => $contextId],
                ['status' => 'active', 'task_type' => $taskType]
            );

            if ($session->provider_id && $session->status === 'active') {
                $provider = AiProvider::find($session->provider_id);
            }
        }

        $attempts = 0;
        $lastError = null;

        while ($attempts < $maxAttempts) {
            $attempts++;

            // 2. Select Provider
            if (! $provider || $provider->status !== 'active'
                || ! app(ProviderCapabilities::class)->eligible($provider, $options)
                || ($provider->rate_limited_until && $provider->rate_limited_until->isFuture())
                || ($provider->daily_limit !== null && $provider->daily_used >= $provider->daily_limit)
                || ($provider->minute_limit !== null && $provider->minute_used >= $provider->minute_limit)) {
                $provider = $this->pool->selectProvider($taskType, $options);

                if (! $provider) {
                    throw new \RuntimeException('No AI providers available for the requested capability, routing policy and budget.');
                }

                if ($session) {
                    $session->update([
                        'provider_id' => $provider->id,
                        'provider' => $provider->provider,
                        'model' => $provider->model,
                    ]);
                }
            }

            // 3. Adapter Execution
            $adapter = $this->getAdapter($provider);

            try {
                app(AITechnicalLogger::class)->event('ai_gateway', 'provider_request_sent', 'AI provider request sent.', [
                    'provider' => $provider->provider,
                    'provider_id' => $provider->id,
                    'model' => $provider->model,
                    'task_type' => $taskType,
                    'context_id' => $contextId,
                    'attempt' => $attempts,
                ]);
                $result = $adapter->generate($provider, $payload, $options);
                if (isset($result['content']) && is_string($result['content'])) {
                    $result['content'] = EncodingGuard::ensureUtf8(
                        $result['content'],
                        autoFixMojibake: true,
                        rejectBroken: true,
                        context: 'AI provider response'
                    );
                }

                // 4. Success
                $this->pool->markSuccess($provider, [
                    'total_tokens' => $result['tokens_used'] ?? 0,
                ]);

                $this->logRequest($provider, 'success', $taskType, $contextId, $result, null);
                app(AITechnicalLogger::class)->event('ai_gateway', 'provider_response_received', 'AI provider response received.', [
                    'provider' => $provider->provider,
                    'provider_id' => $provider->id,
                    'model' => $provider->model,
                    'task_type' => $taskType,
                    'context_id' => $contextId,
                    'attempt' => $attempts,
                    'tokens_used' => $result['tokens_used'] ?? 0,
                    'latency_ms' => $result['latency_ms'] ?? 0,
                    'json_keys' => array_keys($result['json'] ?? []),
                    'finish_reason' => $result['finish_reason'] ?? null,
                    'raw_response_length' => $result['raw_response_length'] ?? null,
                    'response_fingerprint' => $result['response_fingerprint'] ?? null,
                    'provider_request_id' => $result['provider_request_id'] ?? null,
                    'schema_version' => config('ai_product_allowed_fields.schema_version', 'content-layer-runtime-contract-v1'),
                ]);

                return [
                    'success' => true,
                    'provider' => $provider->provider,
                    'provider_id' => $provider->id,
                    'model' => $provider->model,
                    'content' => $result['content'],
                    'json' => $result['json'] ?? [],
                    'tokens_used' => $result['tokens_used'] ?? 0,
                    'latency_ms' => $result['latency_ms'] ?? 0,
                    'finish_reason' => $result['finish_reason'] ?? null,
                    'raw_response_length' => $result['raw_response_length'] ?? null,
                    'response_fingerprint' => $result['response_fingerprint'] ?? null,
                    'provider_request_id' => $result['provider_request_id'] ?? null,
                    'routing' => ['mode' => $options['routing_mode'] ?? 'auto',
                        'capabilities' => $options['required_capabilities'] ?? ['text'],
                        'estimated_max_cost_usd' => app(ProviderCapabilities::class)->estimate($provider, $options)],
                ];

            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                $isRateLimit = false;

                // Try parse error
                $errorData = json_decode($lastError, true);
                if (is_array($errorData) && ! empty($errorData['is_rate_limit'])) {
                    $isRateLimit = true;
                } elseif (stripos($lastError, '429') !== false) {
                    $isRateLimit = true;
                }

                if ($isRateLimit) {
                    $this->pool->markRateLimited($provider);
                    $this->logRequest($provider, 'rate_limited', $taskType, $contextId, [], $lastError);
                    app(AITechnicalLogger::class)->event('ai_gateway', 'job_retried', 'AI provider rate limited; fallback/retry triggered.', [
                        'provider' => $provider->provider,
                        'model' => $provider->model,
                        'task_type' => $taskType,
                        'context_id' => $contextId,
                        'attempt' => $attempts,
                        'failed_reason' => 'provider_rate_limit',
                        'error' => $lastError,
                    ], null, 'warning');
                } else {
                    $this->pool->markFailure($provider, $lastError);
                    $this->logRequest($provider, 'failed', $taskType, $contextId, [], $lastError);
                    app(AITechnicalLogger::class)->event('ai_gateway', 'job_failed', 'AI provider request failed.', [
                        'provider' => $provider->provider,
                        'model' => $provider->model,
                        'task_type' => $taskType,
                        'context_id' => $contextId,
                        'attempt' => $attempts,
                        'failed_reason' => app(AITechnicalLogger::class)->classifyFailure($e),
                        'error' => $lastError,
                    ], null, 'error');
                }

                if (! $allowFallback) {
                    break;
                }

                // Force pick another provider for next attempt
                $provider = null;
                $this->logRequest(null, 'fallback', $taskType, $contextId, [], 'Fallback triggered');
            }
        }

        throw new \RuntimeException("AI Generation failed after {$attempts} attempts. Last error: ".$lastError);
    }

    private function getAdapter(AiProvider $provider): AIAdapterInterface
    {
        return match ($provider->provider) {
            'fake' => new FakeBulkAdapter,
            'gemini' => new GeminiAdapter,
            'claude' => new ClaudeAdapter,
            'openai', 'groq', 'ollama' => new OpenAIAdapter,
            'custom' => str_starts_with((string) $provider->model, 'fake-') ? new FakeBulkAdapter : new OpenAIAdapter,
            default => throw new \InvalidArgumentException("Unsupported provider: {$provider->provider}")
        };
    }

    public function generateImage(string $prompt, array $options): MediaFile
    {
        $options = array_merge($options, ['required_capabilities' => ['image_generation']]);
        if (! isset($options['max_cost_usd'])) {
            throw new \RuntimeException('IMAGE_BUDGET_REQUIRED');
        }
        $provider = $this->pool->selectProvider('image_generation', $options);
        if (! $provider) {
            throw new \RuntimeException('IMAGE_CAPABILITY_UNAVAILABLE');
        }
        $usagePermission = $provider->routing_config_json['output_permission'] ?? null;
        if (! in_array($usagePermission, ['owned', 'licensed'], true) || empty($provider->routing_config_json['output_rights_source'])) {
            throw new \RuntimeException('IMAGE_OUTPUT_RIGHTS_UNCONFIRMED');
        }
        $size = $provider->routing_config_json['image_size'] ?? '1024x1024';
        $requestKey = hash('sha256', json_encode([$prompt, $size, $provider->id, $provider->model, $options['context_id'] ?? null]));
        $lock = Cache::lock('ai-image-'.$requestKey, 180);
        if (! $lock->get()) {
            throw new \RuntimeException('IMAGE_OPERATION_IN_PROGRESS');
        }
        try {
            $existing = MediaFile::where('content_evidence_json->request_key', $requestKey)->first();
            if ($existing && Storage::disk($existing->disk)->exists($existing->path)) {
                $verified = app(ContentMediaResolver::class)->candidates([], [$existing->id]);
                if ($verified === []) {
                    throw new \RuntimeException('IMAGE_CACHED_BYTES_CHANGED');
                }

                return $existing;
            }
            $endpoint = rtrim($provider->endpoint ?: 'https://api.openai.com/v1', '/');
            if (str_ends_with($endpoint, '/chat/completions')) {
                $endpoint = substr($endpoint, 0, -strlen('/chat/completions'));
            }
            if (! str_ends_with($endpoint, '/v1')) {
                $endpoint .= '/v1';
            }
            $body = ['model' => $provider->model, 'prompt' => $prompt, 'n' => 1, 'size' => $size];
            if (($provider->routing_config_json['image_response_format'] ?? 'b64_json') === 'b64_json') {
                $body['response_format'] = 'b64_json';
            }
            $response = Http::withToken($provider->api_key)->acceptJson()
                ->withOptions(['allow_redirects' => false])->connectTimeout(10)->timeout(120)
                ->post($endpoint.'/images/generations', $body);
            if (! $response->successful()) {
                $this->logRequest($provider, 'failed', 'image_generation', $options['context_id'] ?? null, [], 'IMAGE_PROVIDER_HTTP_'.$response->status());
                throw new \RuntimeException('IMAGE_PROVIDER_HTTP_'.$response->status());
            }
            $bytes = base64_decode((string) $response->json('data.0.b64_json'), true);
            $uploads = app(UploadSettingService::class);
            if (! $bytes || strlen($bytes) > $uploads->imageMaxSizeKb() * 1024 || ! @getimagesizefromstring($bytes)) {
                throw new \RuntimeException('IMAGE_PAYLOAD_INVALID');
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            if (! in_array($mime, $uploads->allowedImageTypes(), true)) {
                throw new \RuntimeException('IMAGE_MIME_NOT_ALLOWED');
            }
            $extension = match ($mime) {
                'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => throw new \RuntimeException('IMAGE_MIME_NOT_SUPPORTED')
            };
            $temporary = tempnam(sys_get_temp_dir(), 'studio-image-');
            try {
                file_put_contents($temporary, $bytes);
                $file = new UploadedFile($temporary, 'illustration.'.$extension, $mime, null, true);
                $mediaService = app(MediaDiskService::class);
                $path = $mediaService->putUploadedFile($file, 'ai-illustrations');
                $media = MediaFile::create([
                    'disk' => $mediaService->getUploadDisk(), 'path' => $path, 'mime_type' => $mime,
                    'size' => strlen($bytes), 'original_name' => 'Minh họa AI.'.$extension,
                    'source_type' => 'ai_illustration',
                    'content_evidence_json' => ['classification' => 'generated_illustration', 'permission' => $usagePermission,
                        'rights_source' => $provider->routing_config_json['output_rights_source'],
                        'source' => 'AI provider '.$provider->id, 'unit_role' => 'general', 'alt' => 'Hình minh họa HVAC tạo bằng AI',
                        'sha256' => hash('sha256', $bytes), 'request_key' => $requestKey,
                        'provider_id' => $provider->id, 'model' => $provider->model,
                        'estimated_max_cost_usd' => app(ProviderCapabilities::class)->estimate($provider, $options),
                        'context_id' => $options['context_id'] ?? null],
                ]);
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
            $this->pool->markSuccess($provider);
            $this->logRequest($provider, 'success', 'image_generation', $options['context_id'] ?? null, [], null);

            return $media;
        } finally {
            $lock->release();
        }
    }

    private function logRequest(?AiProvider $provider, string $status, string $taskType, ?string $contextId, array $result, ?string $error): void
    {
        AiRequestLog::create([
            'ai_provider_id' => $provider?->id,
            'provider' => $provider?->provider ?? 'system',
            'model' => $provider?->model ?? 'unknown',
            'task_type' => $taskType,
            'context_id' => $contextId,
            'status' => $status,
            'latency_ms' => $result['latency_ms'] ?? null,
            'tokens_total' => $result['tokens_used'] ?? null,
            'error_message' => $error,
        ]);
    }
}
