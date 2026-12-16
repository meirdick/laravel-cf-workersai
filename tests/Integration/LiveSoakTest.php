<?php

use Illuminate\Support\Facades\Event;
use Laravel\Ai\AiManager;
use Laravel\Ai\Audio;
use Laravel\Ai\Classification;
use Laravel\Ai\Classification\Boolean;
use Laravel\Ai\Contracts\Providers\ClassificationProvider;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Image;
use Laravel\Ai\Reranking;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Transcription;
use Meirdick\WorkersAi\Cloudflare\SdkCompat;
use Meirdick\WorkersAi\Events\WorkersAiUsageReported;
use Meirdick\WorkersAi\Extraction;
use Meirdick\WorkersAi\Extraction\Number;
use Meirdick\WorkersAi\Extraction\Text;
use Meirdick\WorkersAi\Providers\WorkersAiProvider;
use Tests\Fixtures\Agents\AssistantAgent;
use Tests\Fixtures\Agents\LongFormAgent;
use Tests\Fixtures\Agents\NonStrictAgent;
use Tests\Fixtures\Agents\RequiredToolAgent;

use function Laravel\Ai\agent;

/*
|--------------------------------------------------------------------------
| Live install-day catalog soak
|--------------------------------------------------------------------------
|
| Verifies that every default model shipped by WorkersAiProvider still exists
| in Cloudflare's catalog and returns real output on today's Laravel and
| laravel/ai, across direct, gateway, and gateway-header routes, plus a light
| repetition sweep on flaky paths (text, structured output, tool calling).
|
| Model IDs are read from WorkersAiProvider's own default*() methods so a
| retired default fails here even if no test constant changed.
|
| Run with:
|   WORKERS_AI_E2E_SOAK=1 WORKERS_AI_E2E_TOKEN=... WORKERS_AI_E2E_ACCOUNT=... \
|   WORKERS_AI_E2E_GATEWAY=... vendor/bin/pest tests/Integration/LiveSoakTest.php
*/

const SOAK_TOOL_MODEL = '@cf/meta/llama-4-scout-17b-16e-instruct';
const SOAK_INVOICE = 'Invoice INV-2291 from Northwind Supply, issued 2026-09-02, net 30. 4 pallets at $250.00 each, shipping $80.00.';

function soakEnabled(): bool
{
    return e2eCredentials() !== null && e2eEnv('WORKERS_AI_E2E_SOAK') !== null;
}

function soakGatewayConfig(): array
{
    return array_filter([
        'gateway' => e2eEnv('WORKERS_AI_E2E_GATEWAY'),
        'gateway_token' => e2eEnv('WORKERS_AI_E2E_GATEWAY_TOKEN'),
    ], fn (mixed $value): bool => $value !== null);
}

function soakHeaderConfig(): array
{
    return array_filter([
        'headers' => ['cf-aig-gateway-id' => e2eEnv('WORKERS_AI_E2E_GATEWAY')],
        'gateway_token' => e2eEnv('WORKERS_AI_E2E_GATEWAY_TOKEN'),
    ], fn (mixed $value): bool => $value !== null);
}

function soakProvider(): WorkersAiProvider
{
    /** @var WorkersAiProvider $provider */
    $provider = app(AiManager::class)->textProvider('workers-ai');

    return $provider;
}

function soakAssertTextDefault(string $slot): void
{
    $provider = soakProvider();
    $model = match ($slot) {
        'default' => $provider->defaultTextModel(),
        'cheapest' => $provider->cheapestTextModel(),
        'smartest' => $provider->smartestTextModel(),
    };

    $response = agent('Reply with exactly one word and nothing else.')
        ->prompt('Say pong.', provider: 'workers-ai', model: $model, timeout: 60);

    expect(strtolower($response->text))->toContain('pong')
        ->and(SdkCompat::promptTokens($response->usage))->toBeGreaterThan(0)
        ->and(SdkCompat::completionTokens($response->usage))->toBeGreaterThan(0);
}

function soakAssertEmbeddingsDefault(): void
{
    $provider = soakProvider();
    $response = Embeddings::for(['hello world'])->generate(provider: 'workers-ai');

    expect($response->embeddings)->toHaveCount(1)
        ->and($response->embeddings[0])->toHaveCount($provider->defaultEmbeddingsDimensions());
}

function soakAssertRerankingDefault(): void
{
    $response = Reranking::of([
        'A hammer drives nails into wood.',
        'Paris is the capital city of France.',
        'Bananas are yellow tropical fruit.',
    ])->rerank('What is the capital of France?', provider: 'workers-ai');

    expect($response->first()->index)->toBe(1)
        ->and($response->first()->score)->toBeGreaterThan(0.5);
}

function soakAssertImageDefault(): void
{
    $bytes = (string) Image::of('A solid red square on a white background.')
        ->size('512x512')
        ->quality('low')
        ->timeout(120)
        ->generate(provider: 'workers-ai');

    $info = getimagesizefromstring($bytes);

    expect($info)->toBeArray()
        ->and($info[0])->toBe(512)
        ->and($info[1])->toBe(512);
}

function soakAssertAudioRoundTripDefault(): void
{
    $audio = (string) Audio::of('The total is forty two dollars.')
        ->timeout(90)
        ->generate(provider: 'workers-ai');

    expect(strlen($audio))->toBeGreaterThan(1000);

    $transcript = strtolower(
        Transcription::fromBase64(base64_encode($audio), 'audio/mpeg')
            ->timeout(90)
            ->generate(provider: 'workers-ai')
            ->text
    );

    expect($transcript)->toMatch('/42|forty[\s-]two/');
}

function soakAssertClassificationDefault(): void
{
    if (! interface_exists(ClassificationProvider::class)) {
        test()->markTestSkipped('Classification arrived in laravel/ai 1.0.');
    }

    $provider = soakProvider();

    foreach ([$provider->defaultClassificationModel(), $provider->cheapestClassificationModel()] as $model) {
        $response = Classification::of('Checkout has been failing for every customer for the last hour.')
            ->question('urgent', new Boolean('Does this need a human right now?'))
            ->classify(provider: 'workers-ai', model: $model);

        expect($response['urgent']->probability)->toBeGreaterThan(0.5)
            ->and($response['urgent']->isTrue())->toBeTrue();
    }
}

function soakAssertExtractionDefault(): void
{
    $invoice = Extraction::of(SOAK_INVOICE)
        ->fields([
            'invoice_number' => new Text,
            'total' => new Number(instructions: 'Amount due including shipping', decimals: 2, unit: 'USD'),
        ])
        ->extract();

    expect($invoice['invoice_number']->value())->toBe('INV-2291')
        ->and((float) $invoice['total']->value())->toBe(1080.0);
}

function soakAssertStreamWithUsage(): void
{
    $seen = [];
    Event::listen(WorkersAiUsageReported::class, function ($event) use (&$seen): void {
        $seen[] = $event;
    });

    $events = iterator_to_array((new AssistantAgent)->stream(
        'Count from 1 to 5, digits only.',
        provider: 'workers-ai',
    ));

    $deltas = array_filter($events, fn ($e) => $e instanceof TextDelta);
    $ends = array_values(array_filter($events, fn ($e) => $e instanceof StreamEnd));

    expect($deltas)->not->toBeEmpty()
        ->and($ends)->toHaveCount(1)
        ->and(SdkCompat::promptTokens($ends[0]->usage))->toBeGreaterThan(0)
        ->and(SdkCompat::completionTokens($ends[0]->usage))->toBeGreaterThan(0)
        ->and($seen)->toHaveCount(1)
        ->and($seen[0]->neurons)->toBeGreaterThan(0.0);
}

describe('catalog defaults (direct)', function () {
    beforeEach(fn () => configureLiveProvider());

    test('default, cheapest, and smartest text models respond', function (string $slot) {
        soakAssertTextDefault($slot);
    })->with(['default', 'cheapest', 'smartest']);

    test('default max_tokens exceeds Cloudflare 256-token cap when agent sets no cap', function () {
        $response = (new LongFormAgent)->prompt(
            'Write a detailed 450-word history of the printing press and its effect on European literacy.',
            provider: 'workers-ai',
            timeout: 90,
        );

        expect($response->text)->not->toBe('')
            ->and(SdkCompat::completionTokens($response->usage))->toBeGreaterThan(256);
    });

    test('default text model streams with usage and neurons', fn () => soakAssertStreamWithUsage());

    test('default embeddings model matches configured dimensions', fn () => soakAssertEmbeddingsDefault());

    test('default reranking model ranks the matching document first', fn () => soakAssertRerankingDefault());

    test('default image model decodes at the requested size', fn () => soakAssertImageDefault());

    test('default speech and transcription models round-trip', fn () => soakAssertAudioRoundTripDefault());

    test('default and cheapest classification models answer', fn () => soakAssertClassificationDefault());

    test('default extraction model extracts typed invoice fields', fn () => soakAssertExtractionDefault());

    test('tool-call loop returns the tool result in the answer', function () {
        $response = (new RequiredToolAgent)->prompt(
            'Generate a secure random number for me using your tool, then tell me the exact number.',
            provider: 'workers-ai',
            model: SOAK_TOOL_MODEL,
        );

        expect($response->toolResults)->not->toBeEmpty()
            ->and($response->text)->toContain('72019');
    });
})->skip(fn () => ! soakEnabled(), 'Set WORKERS_AI_E2E_SOAK=1 (plus token and account) to run the catalog soak.');

describe('catalog defaults (via AI Gateway)', function () {
    beforeEach(fn () => configureLiveProvider(soakGatewayConfig()));

    test('default, cheapest, and smartest text models respond', function (string $slot) {
        soakAssertTextDefault($slot);
    })->with(['default', 'cheapest', 'smartest']);

    test('default text model streams with usage and neurons', fn () => soakAssertStreamWithUsage());

    test('default embeddings model matches configured dimensions', fn () => soakAssertEmbeddingsDefault());

    test('default reranking model ranks the matching document first', fn () => soakAssertRerankingDefault());

    test('default image model decodes at the requested size', fn () => soakAssertImageDefault());

    test('default speech and transcription models round-trip', fn () => soakAssertAudioRoundTripDefault());

    test('default and cheapest classification models answer', fn () => soakAssertClassificationDefault());

    test('default extraction model extracts typed invoice fields', fn () => soakAssertExtractionDefault());
})->skip(
    fn () => ! soakEnabled() || e2eEnv('WORKERS_AI_E2E_GATEWAY') === null,
    'Set WORKERS_AI_E2E_SOAK=1 and WORKERS_AI_E2E_GATEWAY (plus token and account) to run the gateway soak.'
);

describe('catalog defaults (gateway header on direct API)', function () {
    beforeEach(fn () => configureLiveProvider(soakHeaderConfig()));

    test('default text model responds', fn () => soakAssertTextDefault('default'));

    test('default embeddings model matches configured dimensions', fn () => soakAssertEmbeddingsDefault());

    test('default reranking model ranks the matching document first', fn () => soakAssertRerankingDefault());

    test('default image model decodes at the requested size', fn () => soakAssertImageDefault());

    test('default extraction model extracts typed invoice fields', fn () => soakAssertExtractionDefault());
})->skip(
    fn () => ! soakEnabled() || e2eEnv('WORKERS_AI_E2E_GATEWAY') === null,
    'Set WORKERS_AI_E2E_SOAK=1 and WORKERS_AI_E2E_GATEWAY (plus token and account) to run the header-route soak.'
);

describe('flakiness repetition soak (direct)', function () {
    beforeEach(fn () => configureLiveProvider());

    test('cheapest text model never returns silently empty', function (int $rep) {
        $response = (new AssistantAgent)->prompt(
            'Name one fact about the Mediterranean Sea in one sentence.',
            provider: 'workers-ai',
            model: soakProvider()->cheapestTextModel(),
        );

        expect($response->text)->not->toBe('')
            ->and($response->steps->last()->finishReason)->toBe(FinishReason::Stop)
            ->and(SdkCompat::completionTokens($response->usage))->toBeGreaterThan(0);
    })->with(range(1, 3));

    test('structured output returns schema-shaped JSON', function (int $rep) {
        $response = (new NonStrictAgent)->prompt(
            'What is the capital of France? Respond with just the city name as the answer.',
            provider: 'workers-ai',
        );

        expect($response['answer'])->toBeString()->not->toBe('')
            ->and(strtolower($response['answer']))->toContain('paris');
    })->with(range(1, 3));

    test('tool-call loop completes reliably', function (int $rep) {
        $response = (new RequiredToolAgent)->prompt(
            'Generate a secure random number for me using your tool, then tell me the exact number.',
            provider: 'workers-ai',
            model: SOAK_TOOL_MODEL,
        );

        expect($response->toolResults)->not->toBeEmpty()
            ->and($response->text)->toContain('72019');
    })->with(range(1, 3));
})->skip(fn () => ! soakEnabled(), 'Set WORKERS_AI_E2E_SOAK=1 (plus token and account) to run the catalog soak.');

describe('flakiness repetition soak (via AI Gateway)', function () {
    beforeEach(fn () => configureLiveProvider(soakGatewayConfig()));

    test('cheapest text model never returns silently empty', function (int $rep) {
        $response = (new AssistantAgent)->prompt(
            'Name one fact about the Mediterranean Sea in one sentence.',
            provider: 'workers-ai',
            model: soakProvider()->cheapestTextModel(),
        );

        expect($response->text)->not->toBe('')
            ->and($response->steps->last()->finishReason)->toBe(FinishReason::Stop)
            ->and(SdkCompat::completionTokens($response->usage))->toBeGreaterThan(0);
    })->with(range(1, 3));

    test('structured output returns schema-shaped JSON', function (int $rep) {
        $response = (new NonStrictAgent)->prompt(
            'What is the capital of France? Respond with just the city name as the answer.',
            provider: 'workers-ai',
        );

        expect($response['answer'])->toBeString()->not->toBe('')
            ->and(strtolower($response['answer']))->toContain('paris');
    })->with(range(1, 3));
})->skip(
    fn () => ! soakEnabled() || e2eEnv('WORKERS_AI_E2E_GATEWAY') === null,
    'Set WORKERS_AI_E2E_SOAK=1 and WORKERS_AI_E2E_GATEWAY (plus token and account) to run the gateway soak.'
);
