<?php

use App\Models\SavedAd;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Testing\FakeNutgram;

const SAVE_LISTING_URL = 'https://www.olx.ua/d/uk/obyavlenie/odnopoverhoviy-budinok-120-m-7-5-sotki-3-spaln-blogorodka-ID11MU27.html?reason=observed_search&search_reason=search%7Corganic';

// base62 decode of the ID segment "11MU27"
const SAVE_EXPECTED_OLX_ID = 942564307;
const SAVE_TEST_CHAT_ID = 987654321;

function saveSend(FakeNutgram $bot, string $text): void
{
    $bot->hearMessage(['text' => $text, 'chat' => ['id' => SAVE_TEST_CHAT_ID]]);
}

function saveAdminChatId(): void
{
    config(['nutgram.admin_chat_id' => (string) SAVE_TEST_CHAT_ID]);
}

function saveListingPayload(): array
{
    return [
        'params' => [
            ['key' => 'price', 'value' => ['value' => 76000]],
            ['key' => 'number_of_rooms', 'value' => ['label' => '3']],
            ['key' => 'total_area', 'value' => ['label' => '120 м²']],
        ],
        'title' => 'odnopoverhoviy budinok 120 m',
        'url' => SAVE_LISTING_URL,
        'created_time' => 1795996800,
        'lastRefreshTime' => 1796083200,
        'validToTime' => 1798675200,
        'photos' => [
            ['link' => 'https://ireland.apollo.olxcdn.com/v1/files/test1-UA/image'],
            ['link' => 'https://ireland.apollo.olxcdn.com/v1/files/test2-UA/image'],
        ],
    ];
}

beforeEach(function () {
    Cache::flush();
});

test('non-admin cannot use /save', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    saveSend($bot, '/save '.SAVE_LISTING_URL);

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage');
    $reply->assertReplyText('⛔ Доступ заборонено.');
});

test('/save without url returns usage instructions', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    saveAdminChatId();

    saveSend($bot, '/save');

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage');
    $reply->assertReplyText(
        '📌 Надішніть посилання на оголошення OLX після команди /save.'
        ."\nПриклад: /save https://www.olx.ua/d/uk/obyavlenie/odnopoverhoviy-budinok-ID11MU27.html",
    );

    expect(SavedAd::count())->toBe(0);
});

test('/save with invalid url returns error', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    saveAdminChatId();

    saveSend($bot, '/save not-a-url');

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage');
    $reply->assertReplyText(
        '❌ Не вдалося визначити ID оголошення OLX з посилання.'
        ."\nПереконайтеся, що посилання має вигляд: ...-ID11MU27.html",
    );

    expect(SavedAd::count())->toBe(0);
});

test('/save with unsupported domain returns error', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    saveAdminChatId();

    saveSend($bot, '/save https://example.com/something');

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage');
    $reply->assertReplyText(
        '❌ Не вдалося визначити ID оголошення OLX з посилання.'
        ."\nПереконайтеся, що посилання має вигляд: ...-ID11MU27.html",
    );

    expect(SavedAd::count())->toBe(0);
});

test('/save with url without listing id returns error', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    saveAdminChatId();

    saveSend($bot, '/save https://www.olx.ua/uk/nedvizhimost/doma/');

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage');
    $reply->assertReplyText(
        '❌ Не вдалося визначити ID оголошення OLX з посилання.'
        ."\nПереконайтеся, що посилання має вигляд: ...-ID11MU27.html",
    );

    expect(SavedAd::count())->toBe(0);
});

test('admin saves listing successfully via /save', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    saveAdminChatId();

    Http::fake(['*olx.ua*' => Http::response(['data' => saveListingPayload()], 200)]);

    saveSend($bot, '/save '.SAVE_LISTING_URL);

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage');
    $reply->assertReplyText('✅ Оголошення збережене.');

    expect(SavedAd::where('source', 'manual')
        ->where('telegram_chat_id', (string) SAVE_TEST_CHAT_ID)->count())->toBe(1);

    /** @var SavedAd $ad */
    $ad = SavedAd::where('source', 'manual')->first();

    expect($ad->olx_id)->toBe(SAVE_EXPECTED_OLX_ID)
        ->and($ad->title)->toBe('odnopoverhoviy budinok 120 m')
        ->and($ad->price)->toBe(76000)
        ->and($ad->images)->toEqual(array_map(
            fn ($photo) => $photo['link'],
            saveListingPayload()['photos']
        ));
});

test('/save duplicate submission does not create duplicate', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    saveAdminChatId();

    Http::fake(['*olx.ua*' => Http::response(['data' => saveListingPayload()], 200)]);

    SavedAd::factory()->create([
        'olx_id' => SAVE_EXPECTED_OLX_ID,
        'source' => 'manual',
        'telegram_chat_id' => (string) SAVE_TEST_CHAT_ID,
    ]);

    saveSend($bot, '/save '.SAVE_LISTING_URL);

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage');
    $reply->assertReplyText('📌 Оголошення вже збережене раніше.');

    expect(SavedAd::where('source', 'manual')
        ->where('telegram_chat_id', (string) SAVE_TEST_CHAT_ID)->count())->toBe(1);
});

test('/save olx api failure returns not found message', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    saveAdminChatId();

    Http::fake(['*olx.ua*' => Http::response([], 404)]);

    saveSend($bot, '/save '.SAVE_LISTING_URL);

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage');
    $reply->assertReplyText('❌ Оголошення не знайдено або недоступне.');

    expect(SavedAd::count())->toBe(0);
});

test('/save supports url with query parameters', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    saveAdminChatId();

    Http::fake(['*olx.ua*' => Http::response(['data' => saveListingPayload()], 200)]);

    saveSend($bot, '/save '.SAVE_LISTING_URL);

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage');
    $reply->assertReplyText('✅ Оголошення збережене.');

    expect(SavedAd::where('source', 'manual')
        ->where('telegram_chat_id', (string) SAVE_TEST_CHAT_ID)->count())->toBe(1);
});
