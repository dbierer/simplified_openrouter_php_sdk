<?php
// Usage: OPENROUTER_API_KEY=... php examples/speech_to_text.php path/to/audio.wav [language]
require __DIR__ . '/../vendor/autoload.php';

use OpenRouter\Client;
use OpenRouter\Resources\SttResource;

$path = $argv[1] ?? exit("Usage: php examples/speech_to_text.php <audio file> [ISO-639-1 language]\n");
$language = $argv[2] ?? null;

$client = new Client(timeoutSeconds: 120.0);

// Single model:
$t = $client->stt->createFromFile($path, array_filter(['model' => 'openai/whisper-1', 'language' => $language]));
echo "[{$t->model}] {$t->text}\n";

// With fallbacks and verbose output (language, duration, segments):
$t = $client->stt->createWithFallback(
    ['openai/gpt-4o-transcribe', 'openai/whisper-1'],
    ['input_audio' => SttResource::audioFromFile($path), 'response_format' => 'verbose_json'],
);
printf("[%s] %s\nlanguage=%s duration=%s cost=%s\n", $t->model, $t->text, $t->language ?? '?', $t->duration ?? '?', $t->cost() ?? '?');
