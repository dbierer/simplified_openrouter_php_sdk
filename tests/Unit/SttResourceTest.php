<?php

declare(strict_types=1);

namespace OpenRouter\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use OpenRouter\Client;
use OpenRouter\Exceptions\BadRequestException;
use OpenRouter\Exceptions\OpenRouterException;
use OpenRouter\Http\RetryConfig;
use OpenRouter\Resources\SttResource;
use OpenRouter\Tests\Support\MockClientFactory;
use PHPUnit\Framework\TestCase;

final class SttResourceTest extends TestCase
{
    private function ok(array $body = [], array $headers = []): Response
    {
        $body += ['text' => ' Hello world. ', 'usage' => ['seconds' => 2.5, 'cost' => 0.0003]];

        return new Response(200, ['Content-Type' => 'application/json'] + $headers, json_encode($body));
    }

    private function client(MockClientFactory $f): Client
    {
        return new Client(apiKey: 'k', retryConfig: new RetryConfig(maxAttempts: 1), httpClient: $f->guzzle);
    }

    private function audio(): array
    {
        return SttResource::audioFromBytes('RIFFfake', 'WAV');
    }

    public function testCreateSendsJsonAndParsesResponse(): void
    {
        $f = new MockClientFactory([$this->ok([], ['X-Generation-Id' => 'gen-123'])]);
        $r = $this->client($f)->stt->create([
            'model' => 'openai/whisper-1',
            'input_audio' => $this->audio(),
            'language' => 'en',
        ]);

        $req = $f->lastRequest();
        $sent = json_decode((string) $req->getBody(), true);
        self::assertSame('POST', $req->getMethod());
        self::assertSame('/api/v1/audio/transcriptions', $req->getUri()->getPath());
        self::assertSame('application/json', $req->getHeaderLine('Content-Type'));
        self::assertSame(['data' => base64_encode('RIFFfake'), 'format' => 'wav'], $sent['input_audio']);
        self::assertSame('en', $sent['language']);

        self::assertSame('Hello world.', $r->text);
        self::assertSame('openai/whisper-1', $r->model);
        self::assertSame('gen-123', $r->generationId);
        self::assertSame(2.5, $r->seconds());
        self::assertSame(0.0003, $r->cost());
        self::assertNull($r->language);
    }

    public function testVerboseJsonFields(): void
    {
        $f = new MockClientFactory([$this->ok([
            'language' => 'km',
            'duration' => 6.4,
            'segments' => [['start' => 0.0, 'end' => 6.4, 'text' => 'x']],
            'words' => [['word' => 'x', 'start' => 0.0, 'end' => 0.5]],
        ])]);
        $r = $this->client($f)->stt->create([
            'model' => 'm', 'input_audio' => $this->audio(), 'response_format' => 'verbose_json',
        ]);

        self::assertSame('km', $r->language);
        self::assertSame(6.4, $r->duration);
        self::assertCount(1, $r->segments);
        self::assertCount(1, $r->words);
    }

    public function testCreateFromFileInfersFormat(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'stt') . '.mp3';
        file_put_contents($path, 'ID3fake');
        try {
            $f = new MockClientFactory([$this->ok()]);
            $this->client($f)->stt->createFromFile($path, ['model' => 'm']);
            $sent = json_decode((string) $f->lastRequest()->getBody(), true);

            self::assertSame('mp3', $sent['input_audio']['format']);
            self::assertSame(base64_encode('ID3fake'), $sent['input_audio']['data']);
            self::assertSame('m', $sent['model']);
        } finally {
            @unlink($path);
        }
    }

    public function testMissingAudioIsRejectedBeforeSending(): void
    {
        $f = new MockClientFactory([]);
        $this->expectException(\InvalidArgumentException::class);
        $this->client($f)->stt->create(['model' => 'm']);
    }

    public function testMissingModelIsRejectedBeforeSending(): void
    {
        $f = new MockClientFactory([]);
        $this->expectException(\InvalidArgumentException::class);
        $this->client($f)->stt->create(['input_audio' => $this->audio()]);
    }

    public function testUnexpectedBodyThrows(): void
    {
        $f = new MockClientFactory([new Response(200, ['Content-Type' => 'application/json'], '{"x":1}')]);
        $this->expectException(OpenRouterException::class);
        $this->client($f)->stt->create(['model' => 'm', 'input_audio' => $this->audio()]);
    }

    public function testApiErrorMapsToException(): void
    {
        $f = new MockClientFactory([new Response(400, [], '{"error":{"message":"bad format"}}')]);
        $this->expectException(BadRequestException::class);
        $this->client($f)->stt->create(['model' => 'm', 'input_audio' => $this->audio()]);
    }

    public function testFallbackAfterClientError(): void
    {
        $f = new MockClientFactory([new Response(400, [], '{"error":{"message":"no"}}'), $this->ok()]);
        $r = $this->client($f)->stt->createWithFallback(['a', 'b'], ['input_audio' => $this->audio()], retries: 3, backoffSeconds: 0);

        self::assertSame('b', $r->model);
        self::assertCount(2, $f->history);
    }

    public function testRetriesTransientOnSameModel(): void
    {
        $f = new MockClientFactory([new Response(429, [], '{"error":{"message":"slow"}}'), $this->ok()]);
        $r = $this->client($f)->stt->createWithFallback(['a', 'b'], ['input_audio' => $this->audio()], retries: 2, backoffSeconds: 0);

        self::assertSame('a', $r->model);
    }

    public function testFallbackThrowsWhenAllModelsFail(): void
    {
        $f = new MockClientFactory([
            new Response(400, [], '{"error":{"message":"no"}}'),
            new Response(400, [], '{"error":{"message":"nope"}}'),
        ]);
        $this->expectException(OpenRouterException::class);
        $this->expectExceptionMessage('STT failed on all models');
        $this->client($f)->stt->createWithFallback(['a', 'b'], ['input_audio' => $this->audio()], backoffSeconds: 0);
    }

    public function testModelsListing(): void
    {
        $f = new MockClientFactory([new Response(200, [], '{"data":[{"id":"openai/whisper-1"}]}')]);
        $models = $this->client($f)->stt->models();

        self::assertSame('/api/v1/audio/transcriptions/models', $f->lastRequest()->getUri()->getPath());
        self::assertSame('openai/whisper-1', $models['data'][0]['id']);
    }
}
