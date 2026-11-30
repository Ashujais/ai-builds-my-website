<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;

class GeminiClient
{
    public function isConfigured(): bool
    {
        return trim((string) config('services.gemini.api_key', '')) !== '';
    }

    public function model(): string
    {
        return (string) config('services.gemini.model', 'gemini-2.5-flash');
    }

    /**
     * Send a structured JSON generation request to Google Gemini API with graceful error handling.
     *
     * @param  array<string, mixed>  $options
     * @return array{
     *     ok: bool,
     *     data: ?array<string, mixed>,
     *     raw_text: ?string,
     *     error: ?string,
     *     status_code: ?int,
     *     duration_ms: int,
     *     model: string
     * }
     */
    public function generateStructuredJson(string $systemInstruction, string $userPrompt, array $options = []): array
    {
        $model = (string) ($options['model'] ?? $this->model());
        $apiKey = trim((string) config('services.gemini.api_key', ''));
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $timeout = (int) ($options['timeout'] ?? config('services.gemini.timeout', 35));

        if ($apiKey === '') {
            return [
                'ok' => false,
                'data' => null,
                'raw_text' => null,
                'error' => 'GEMINI_API_KEY is not configured. Using grounded template fallback.',
                'status_code' => null,
                'duration_ms' => 0,
                'model' => $model,
            ];
        }

        $endpoint = "{$baseUrl}/models/{$model}:generateContent";
        $payload = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => $systemInstruction],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $userPrompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => (float) ($options['temperature'] ?? 0.25),
                'responseMimeType' => 'application/json',
            ],
        ];

        return $this->dispatchRequest($endpoint, $apiKey, $payload, $timeout, $model);
    }

    /**
     * Analyze an uploaded image (e.g. menu scan or business photo) via Gemini multimodal API.
     *
     * @return array{
     *     ok: bool,
     *     data: ?array<string, mixed>,
     *     raw_text: ?string,
     *     error: ?string,
     *     status_code: ?int,
     *     duration_ms: int,
     *     model: string
     * }
     */
    public function analyzeImageStructuredJson(string $filePath, string $mimeType, string $systemInstruction, string $userPrompt): array
    {
        $model = $this->model();
        $apiKey = trim((string) config('services.gemini.api_key', ''));
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $timeout = (int) config('services.gemini.timeout', 35);

        if ($apiKey === '') {
            return [
                'ok' => false,
                'data' => null,
                'raw_text' => null,
                'error' => 'GEMINI_API_KEY is not configured.',
                'status_code' => null,
                'duration_ms' => 0,
                'model' => $model,
            ];
        }

        if (! is_file($filePath)) {
            return [
                'ok' => false,
                'data' => null,
                'raw_text' => null,
                'error' => 'Image file not found on disk.',
                'status_code' => null,
                'duration_ms' => 0,
                'model' => $model,
            ];
        }

        $bytes = file_get_contents($filePath);
        if (! is_string($bytes) || $bytes === '') {
            return [
                'ok' => false,
                'data' => null,
                'raw_text' => null,
                'error' => 'Could not read image bytes.',
                'status_code' => null,
                'duration_ms' => 0,
                'model' => $model,
            ];
        }

        $endpoint = "{$baseUrl}/models/{$model}:generateContent";
        $payload = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => $systemInstruction],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        [
                            'inlineData' => [
                                'mimeType' => $mimeType,
                                'data' => base64_encode($bytes),
                            ],
                        ],
                        ['text' => $userPrompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.15,
                'responseMimeType' => 'application/json',
            ],
        ];

        return $this->dispatchRequest($endpoint, $apiKey, $payload, $timeout, $model);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     ok: bool,
     *     data: ?array<string, mixed>,
     *     raw_text: ?string,
     *     error: ?string,
     *     status_code: ?int,
     *     duration_ms: int,
     *     model: string
     * }
     */
    private function dispatchRequest(string $endpoint, string $apiKey, array $payload, int $timeout, string $model): array
    {
        $startedAt = microtime(true);

        try {
            $response = Http::timeout($timeout)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, $payload);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'data' => null,
                'raw_text' => null,
                'error' => 'AI service unreachable: '.$this->sanitizeErrorMessage($e->getMessage(), $apiKey),
                'status_code' => null,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'model' => $model,
            ];
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        $statusCode = $response->status();

        if (! $response->successful()) {
            $apiError = data_get($response->json(), 'error.message');
            $friendlyError = match ($statusCode) {
                401, 403 => 'Gemini API key was rejected or lacks permission.',
                429 => 'Gemini API rate limit or free-tier quota exceeded.',
                500, 502, 503, 504 => "Gemini AI service is temporarily unavailable (HTTP {$statusCode}).",
                default => "Gemini API returned HTTP {$statusCode}".(is_string($apiError) ? ": {$apiError}" : '.'),
            };

            return [
                'ok' => false,
                'data' => null,
                'raw_text' => null,
                'error' => $this->sanitizeErrorMessage($friendlyError, $apiKey),
                'status_code' => $statusCode,
                'duration_ms' => $durationMs,
                'model' => $model,
            ];
        }

        $json = $response->json();
        $rawText = data_get($json, 'candidates.0.content.parts.0.text');
        if (! is_string($rawText) || trim($rawText) === '') {
            $finishReason = (string) data_get($json, 'candidates.0.finishReason', 'unknown');

            return [
                'ok' => false,
                'data' => null,
                'raw_text' => null,
                'error' => "Gemini returned an empty response (finish reason: {$finishReason}).",
                'status_code' => $statusCode,
                'duration_ms' => $durationMs,
                'model' => $model,
            ];
        }

        $decoded = $this->decodeJsonSafely($rawText);
        if (! is_array($decoded)) {
            return [
                'ok' => false,
                'data' => null,
                'raw_text' => $rawText,
                'error' => 'Gemini returned invalid JSON output.',
                'status_code' => $statusCode,
                'duration_ms' => $durationMs,
                'model' => $model,
            ];
        }

        return [
            'ok' => true,
            'data' => $decoded,
            'raw_text' => $rawText,
            'error' => null,
            'status_code' => $statusCode,
            'duration_ms' => $durationMs,
            'model' => $model,
        ];
    }

    /**
     * @return ?array<string, mixed>
     */
    private function decodeJsonSafely(string $rawText): ?array
    {
        $trimmed = trim($rawText);
        if (str_starts_with($trimmed, '```')) {
            $trimmed = (string) preg_replace('/^```(?:json)?\s*|\s*```$/s', '', $trimmed);
            $trimmed = trim($trimmed);
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        // Try extracting first outer JSON object
        if (preg_match('/\{.*\}/s', $trimmed, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    private function sanitizeErrorMessage(string $message, string $apiKey): string
    {
        if ($apiKey !== '') {
            $message = str_replace($apiKey, '[REDACTED]', $message);
        }

        return mb_substr($message, 0, 500);
    }
}
