<?php

declare(strict_types=1);

namespace OpenRouter\DTO;

/**
 * Result of POST /audio/transcriptions.
 *
 * `text` and `usage` are always present. `language`, `duration`, `segments` and
 * `words` are only filled when the request used `response_format: verbose_json`
 * and the provider reports them.
 */
final class TranscriptionResponse
{
    /**
     * @param array<int, array<string, mixed>> $segments each: start, end, text, optional speaker
     * @param array<int, array<string, mixed>> $words each: word, start, end, optional speaker/confidence
     * @param array<string, mixed> $usage seconds, input_tokens, output_tokens, total_tokens, cost
     * @param string $model the model that actually produced the transcript (relevant with fallbacks)
     * @param string|null $generationId from the X-Generation-Id response header
     * @param array<string, mixed> $raw the full decoded response body
     */
    public function __construct(
        public readonly string $text,
        public readonly ?string $language = null,
        public readonly ?float $duration = null,
        public readonly ?float $confidence = null,
        public readonly array $segments = [],
        public readonly array $words = [],
        public readonly array $usage = [],
        public readonly string $model = '',
        public readonly ?string $generationId = null,
        public readonly array $raw = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, string $model = '', ?string $generationId = null): self
    {
        return new self(
            text: trim((string) ($data['text'] ?? '')),
            language: isset($data['language']) ? (string) $data['language'] : null,
            duration: isset($data['duration']) ? (float) $data['duration'] : null,
            confidence: isset($data['confidence']) ? (float) $data['confidence'] : null,
            segments: is_array($data['segments'] ?? null) ? $data['segments'] : [],
            words: is_array($data['words'] ?? null) ? $data['words'] : [],
            usage: is_array($data['usage'] ?? null) ? $data['usage'] : [],
            model: $model,
            generationId: $generationId,
            raw: $data,
        );
    }

    /** Billed cost in USD, when the API reports it. */
    public function cost(): ?float
    {
        return isset($this->usage['cost']) ? (float) $this->usage['cost'] : null;
    }

    /** Seconds of audio billed, when the API reports it. */
    public function seconds(): ?float
    {
        return isset($this->usage['seconds']) ? (float) $this->usage['seconds'] : null;
    }
}
