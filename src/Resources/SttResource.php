<?php

declare(strict_types=1);

namespace OpenRouter\Resources;

use OpenRouter\DTO\TranscriptionResponse;
use OpenRouter\Exceptions\ApiException;
use OpenRouter\Exceptions\OpenRouterException;

/**
 * POST /audio/transcriptions : speech-to-text.
 *
 * Uses the JSON form of the endpoint: the audio is sent base64-encoded as
 * `input_audio: {data, format}` (raw base64, not a data: URI).
 *
 * ```php
 * $t = $client->stt->createFromFile('clip.wav', ['model' => 'openai/whisper-1', 'language' => 'en']);
 * echo $t->text;
 * ```
 *
 * @see https://openrouter.ai/docs/guides/overview/multimodal/stt
 */
final class SttResource extends AbstractResource
{
    /** Audio formats the endpoint documents, keyed by file extension. */
    public const FORMATS = ['wav', 'mp3', 'flac', 'm4a', 'ogg', 'webm', 'aac'];

    /**
     * @param array<string, mixed> $params Required: model, input_audio {data, format}.
     *     Optional: language (ISO-639-1), prompt, temperature (0-1), response_format
     *     (json|verbose_json), timestamp_granularities, provider, diarize, keyterms,
     *     user, session_id, trace.
     */
    public function create(array $params): TranscriptionResponse
    {
        if (empty($params['model'])) {
            throw new \InvalidArgumentException('stt->create() requires a "model".');
        }
        if (empty($params['input_audio']['data']) || empty($params['input_audio']['format'])) {
            throw new \InvalidArgumentException('stt->create() requires "input_audio" with "data" and "format".');
        }

        $response = $this->transport->request('POST', '/audio/transcriptions', json: $params);
        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !array_key_exists('text', $decoded)) {
            throw new OpenRouterException('Unexpected transcription response: ' . substr($body, 0, 300));
        }

        $generationId = $response->getHeaderLine('X-Generation-Id') ?: null;

        return TranscriptionResponse::fromArray($decoded, (string) $params['model'], $generationId);
    }

    /**
     * Transcribe an audio file. The format is taken from the file extension unless given.
     *
     * @param array<string, mixed> $params as create(), without "input_audio"
     */
    public function createFromFile(string $path, array $params, ?string $format = null): TranscriptionResponse
    {
        return $this->create(['input_audio' => self::audioFromFile($path, $format)] + $params);
    }

    /**
     * Try each model in order, retrying transient failures (408/429/5xx and bad payloads) per model.
     * Other client errors skip straight to the next model.
     *
     * @param string[] $models primary first, then fallbacks
     * @param array<string, mixed> $params as create(), without "model"
     * @param int $retries attempts per model
     * @param int $backoffSeconds sleep multiplier between attempts (attempt * backoff)
     */
    public function createWithFallback(array $models, array $params, int $retries = 3, int $backoffSeconds = 4): TranscriptionResponse
    {
        $errors = [];
        foreach (array_values(array_unique(array_filter($models))) as $model) {
            for ($attempt = 1; $attempt <= $retries; $attempt++) {
                try {
                    return $this->create(['model' => $model] + $params);
                } catch (\InvalidArgumentException $e) {
                    throw $e;   // caller error: no model will accept it
                } catch (ApiException $e) {
                    $errors[] = "[$model #$attempt] " . $e->getMessage();
                    $code = $e->getStatusCode();
                    if ($code !== 408 && $code !== 429 && $code < 500) {
                        break;
                    }
                } catch (\Throwable $e) {
                    $errors[] = "[$model #$attempt] " . $e->getMessage();
                }
                if ($attempt < $retries && $backoffSeconds > 0) {
                    $this->transport->pause($backoffSeconds * $attempt * 1000);
                }
            }
        }

        throw new OpenRouterException("STT failed on all models:\n" . implode("\n", $errors));
    }

    /**
     * Models that support transcription (GET /audio/transcriptions/models). Raw decoded body.
     *
     * @return array<string, mixed>
     */
    public function models(): array
    {
        $response = $this->transport->request('GET', '/audio/transcriptions/models');
        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Build an `input_audio` object from raw audio bytes.
     *
     * @return array{data: string, format: string}
     */
    public static function audioFromBytes(string $bytes, string $format): array
    {
        return ['data' => base64_encode($bytes), 'format' => strtolower($format)];
    }

    /**
     * Build an `input_audio` object from a file. The format defaults to the file extension.
     *
     * @return array{data: string, format: string}
     */
    public static function audioFromFile(string $path, ?string $format = null): array
    {
        $format ??= strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($format === '') {
            throw new \InvalidArgumentException("Cannot infer audio format of $path; pass it explicitly.");
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new \InvalidArgumentException("Cannot read $path");
        }

        return self::audioFromBytes($bytes, $format);
    }
}
