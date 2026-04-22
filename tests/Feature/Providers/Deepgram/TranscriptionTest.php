<?php

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Transcription;

beforeEach(function () {
    config(['ai.providers.deepgram' => [
        'driver' => 'deepgram',
        'key' => 'test-key',
        'url' => 'https://api.deepgram.com/v1',
    ]]);
});

test('transcription request posts to /listen with model, language, and diarize in the query string', function () {
    Http::fake(['*' => fakeDeepgramTranscriptionResponse()]);

    Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
        ->language('en')
        ->generate(provider: 'deepgram', model: 'nova-3');

    Http::assertSent(function (Request $request) {
        $parsed = parse_url($request->url());
        parse_str($parsed['query'] ?? '', $query);

        return ($parsed['scheme'].'://'.$parsed['host'].$parsed['path']) === 'https://api.deepgram.com/v1/listen'
            && ($query['model'] ?? null) === 'nova-3'
            && ($query['language'] ?? null) === 'en'
            && ($query['diarize'] ?? null) === 'false'
            && ($query['smart_format'] ?? null) === 'true'
            && ($query['punctuate'] ?? null) === 'true';
    });
});

test('transcription request sends audio binary as body with audio Content-Type', function () {
    Http::fake(['*' => fakeDeepgramTranscriptionResponse()]);

    Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
        ->generate(provider: 'deepgram', model: 'nova-3');

    Http::assertSent(function (Request $request) {
        return $request->body() === 'fake-audio'
            && str_contains($request->header('Content-Type')[0] ?? '', 'audio/mp3');
    });
});

test('transcription request sends diarize=true when enabled', function () {
    Http::fake(['*' => fakeDeepgramTranscriptionResponse(diarized: true)]);

    Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
        ->diarize()
        ->generate(provider: 'deepgram', model: 'nova-3');

    Http::assertSent(function (Request $request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

        return ($query['diarize'] ?? null) === 'true';
    });
});

test('transcription request sends Token authorization header', function () {
    Http::fake(['*' => fakeDeepgramTranscriptionResponse()]);

    Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
        ->generate(provider: 'deepgram', model: 'nova-3');

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Token test-key'));
});

test('transcription response returns plain text with no segments when diarize is off', function () {
    Http::fake(['*' => fakeDeepgramTranscriptionResponse()]);

    $response = Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
        ->generate(provider: 'deepgram', model: 'nova-3');

    expect($response->text)->toBe('Hello world')
        ->and($response->segments)->toHaveCount(0)
        ->and($response->meta->provider)->toBe('deepgram')
        ->and($response->meta->model)->toBe('nova-3');
});

test('transcription response builds segments from words when diarize is on', function () {
    Http::fake(['*' => fakeDeepgramTranscriptionResponse(diarized: true)]);

    $response = Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
        ->diarize()
        ->generate(provider: 'deepgram', model: 'nova-3');

    expect($response->segments)->toHaveCount(2)
        ->and($response->segments[0]->text)->toBe('Hello')
        ->and($response->segments[0]->speaker)->toBe('speaker_0')
        ->and($response->segments[0]->startSeconds)->toBe(0.0)
        ->and($response->segments[0]->endSeconds)->toBe(0.5)
        ->and($response->segments[1]->text)->toBe('world')
        ->and($response->segments[1]->speaker)->toBe('speaker_1');
});

test('transcription prefers punctuated_word over word for segment text', function () {
    Http::fake(['*' => Http::response([
        'results' => [
            'channels' => [[
                'alternatives' => [[
                    'transcript' => 'Hello, world.',
                    'words' => [
                        ['word' => 'hello', 'punctuated_word' => 'Hello,', 'speaker' => 0, 'start' => 0.0, 'end' => 0.5],
                        ['word' => 'world', 'punctuated_word' => 'world.', 'speaker' => 0, 'start' => 0.6, 'end' => 1.0],
                    ],
                ]],
            ]],
        ],
    ])]);

    $response = Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
        ->diarize()
        ->generate(provider: 'deepgram', model: 'nova-3');

    expect($response->segments->pluck('text')->all())->toBe(['Hello,', 'world.']);
});

test('transcription uses default model when none specified', function () {
    Http::fake(['*' => fakeDeepgramTranscriptionResponse()]);

    Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
        ->generate(provider: 'deepgram');

    Http::assertSent(function (Request $request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

        return ($query['model'] ?? null) === 'nova-3';
    });
});

test('transcription accepts a custom model (e.g. whisper-large)', function () {
    Http::fake(['*' => fakeDeepgramTranscriptionResponse()]);

    Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
        ->generate(provider: 'deepgram', model: 'whisper-large');

    Http::assertSent(function (Request $request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

        return ($query['model'] ?? null) === 'whisper-large';
    });
});

test('transcription throws when the API returns an error', function () {
    Http::fake(['*' => Http::response(['err_msg' => 'unauthorized'], 401)]);

    Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
        ->generate(provider: 'deepgram', model: 'nova-3');
})->throws(RequestException::class);

function fakeDeepgramTranscriptionResponse(bool $diarized = false)
{
    $alternative = ['transcript' => 'Hello world'];

    if ($diarized) {
        $alternative['words'] = [
            ['word' => 'Hello', 'speaker' => 0, 'start' => 0.0, 'end' => 0.5],
            ['word' => 'world', 'speaker' => 1, 'start' => 0.6, 'end' => 1.0],
        ];
    }

    return Http::response([
        'results' => [
            'channels' => [[
                'alternatives' => [$alternative],
            ]],
        ],
    ]);
}
