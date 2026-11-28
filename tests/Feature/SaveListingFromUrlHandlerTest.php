<?php

use App\Models\SavedAd;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Testing\FakeNutgram;

const LISTING_URL = 'https://www.olx.ua/d/uk/obyavlenie/test-ID11yI73.html';

// base62 decode of the ID segment "11yI73" used in LISTING_URL
const EXPECTED_OLX_ID = 939181893;
const TEST_CHAT_ID = 123456789;

function send(FakeNutgram $bot, string $text): void
{
    $bot->hearMessage(['text' => $text, 'chat' => ['id' => TEST_CHAT_ID]]);
}

function adminChatId(): void
{
    config(['nutgram.admin_chat_id' => (string) TEST_CHAT_ID]);
}

function listingPayload(): array
{
    return [
        'params' => [
            ['key' => 'price', 'value' => ['value' => 10000]],
        ],
        'title' => 'Тестове оголошення',
        'url' => LISTING_URL,
    ];
}

beforeEach(function () {
    Cache::flush();
    Http::fake();
});

test('non-admin cannot start manual save', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    send($bot, '/savelisting');

    $bot->reply()->assertCalled('sendMessage');
});

test('admin is asked to send listing url', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    send($bot, '/savelisting');

    $bot->reply()->assertCalled('sendMessage');
});

test('admin sends invalid url gets error message', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    send($bot, '/savelisting');
    $bot->reply();
    send($bot, 'not-a-url');

    $bot->reply()->assertCalled('sendMessage');
});

test('admin saves listing successfully', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    Http::fake(['*olx.ua*' => Http::response(['data' => listingPayload()], 200)]);

    send($bot, '/savelisting');
    $bot->reply();
    send($bot, LISTING_URL);

    $bot->reply()->assertCalled('sendMessage');

    expect(SavedAd::where('source', 'manual')
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)->count())->toBe(1);

    /** @var SavedAd $ad */
    $ad = SavedAd::where('source', 'manual')->first();

    expect($ad->olx_id)->toBe(EXPECTED_OLX_ID)
        ->and($ad->title)->toBe('Тестове оголошення')
        ->and($ad->price)->toBe(10000);
});

test('duplicate manual save is rejected', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    Http::fake(['*olx.ua*' => Http::response(['data' => listingPayload()], 200)]);

    SavedAd::factory()->create([
        'olx_id' => EXPECTED_OLX_ID,
        'source' => 'manual',
        'telegram_chat_id' => (string) TEST_CHAT_ID,
    ]);

    send($bot, '/savelisting');
    $bot->reply();
    send($bot, LISTING_URL);

    $bot->reply()->assertCalled('sendMessage');

    expect(SavedAd::where('source', 'manual')
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)->count())->toBe(1);
});

test('olx api failure returns not found message', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    Http::fake(['*olx.ua*' => Http::response([], 404)]);

    send($bot, '/savelisting');
    $bot->reply();
    send($bot, LISTING_URL);

    $bot->reply()->assertCalled('sendMessage');
});
