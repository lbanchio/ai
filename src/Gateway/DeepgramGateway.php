<?php

namespace Laravel\Ai\Gateway;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Files\TranscribableAudio;
use Laravel\Ai\Contracts\Gateway\TranscriptionGateway;
use Laravel\Ai\Contracts\Providers\TranscriptionProvider;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TranscriptionSegment;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\TranscriptionResponse;

class DeepgramGateway implements TranscriptionGateway
{
    use Concerns\HandlesFailoverErrors;

    /**
     * Generate text from the given audio.
     */
    public function generateTranscription(
        TranscriptionProvider $provider,
        string $model,
        TranscribableAudio $audio,
        ?string $language = null,
        bool $diarize = false,
        int $timeout = 30
    ): TranscriptionResponse {
        $query = array_filter([
            'model' => $model,
            'language' => $language,
            'diarize' => $diarize ? 'true' : 'false',
            'smart_format' => 'true',
            'punctuate' => 'true',
        ], fn ($value) => $value !== null);

        $baseUrl = rtrim($provider->additionalConfiguration()['url'] ?? 'https://api.deepgram.com/v1', '/');

        $response = $this->withErrorHandling($provider->name(), fn () => Http::withHeaders([
            'Authorization' => 'Token '.$provider->providerCredentials()['key'],
            'Content-Type' => $audio->mimeType(),
        ])->withBody($audio->content(), $audio->mimeType())
            ->timeout($timeout)
            ->post($baseUrl.'/listen?'.http_build_query($query))
            ->throw());

        $json = $response->json();

        $alternative = $json['results']['channels'][0]['alternatives'][0] ?? [];
        $text = $alternative['transcript'] ?? '';
        $words = $diarize ? ($alternative['words'] ?? []) : [];

        return new TranscriptionResponse(
            $text,
            (new Collection($words))->map(fn ($word) => new TranscriptionSegment(
                $word['punctuated_word'] ?? $word['word'] ?? '',
                isset($word['speaker']) ? 'speaker_'.$word['speaker'] : '',
                (float) ($word['start'] ?? 0),
                (float) ($word['end'] ?? 0),
            ))->values(),
            new Usage,
            new Meta($provider->name(), $model),
        );
    }
}
