<?php

use App\Models\SavedAd;
use App\Support\OlxProxyPool;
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
        'photos' => [
            ['link' => 'https://ireland.apollo.olxcdn.com/v1/files/test1-UA/image;s={width}x{height}'],
            ['link' => 'https://ireland.apollo.olxcdn.com/v1/files/test2-UA/image;s={width}x{height}'],
        ],
    ];
}

function fakeOlxOfferWithPhone(array $offer = []): void
{
    $payload = $offer === [] ? listingPayload() : $offer;

    Http::fake([
        '*/api/v1/offers/*/limited-phones*' => Http::response(['data' => ['phones' => ['+380501112233']]], 200),
        '*/api/v1/offers/*/phones*' => Http::response(['data' => ['phones' => ['+380501112233']]], 200),
        '*olx.ua/api/v1/offers/*' => Http::response(['data' => $payload], 200),
    ]);
}

beforeEach(function () {
    Cache::flush();

    // Isolate tests from whatever runtime proxies exist in storage/app/private/olx-proxies.txt.
    $this->app->instance(OlxProxyPool::class, new class extends OlxProxyPool
    {
        public function refreshIfStale(): int
        {
            return 0;
        }

        public function all(): array
        {
            return [];
        }
    });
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

const INLINE_LISTING_URL = 'https://www.olx.ua/d/uk/obyavlenie/test-inline-ID11yI74.html';

const INLINE_EXPECTED_OLX_ID = 939181894;

const SHORT_LISTING_URL = 'https://www.olx.ua/uk/893078204/';

const SHORT_EXPECTED_OLX_ID = 893078204;

test('admin saves listing via inline /savelisting <short url>', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    fakeOlxOfferWithPhone();

    SavedAd::where('olx_id', SHORT_EXPECTED_OLX_ID)
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)
        ->delete();

    send($bot, '/savelisting '.SHORT_LISTING_URL);

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage', 2);
    $reply->assertReplyText('🔄 Спроба 1: через проксі direct', 0);
    $reply->assertReplyText('✅ Оголошення збережене (2 фото, +380501112233).', 1);

    expect(SavedAd::where('source', 'manual')
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)
        ->where('olx_id', SHORT_EXPECTED_OLX_ID)->count())->toBe(1);

    /** @var SavedAd $ad */
    $ad = SavedAd::where('source', 'manual')->where('olx_id', SHORT_EXPECTED_OLX_ID)->first();

    expect($ad)->not->toBeNull()
        ->and($ad->title)->toBe('Тестове оголошення')
        ->and($ad->price)->toBe(10000)
        ->and($ad->phone)->toBe('+380501112233')
        ->and($ad->images)->toHaveCount(2);
});

test('admin saves listing via inline /savelisting <url> with query string', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    fakeOlxOfferWithPhone();

    SavedAd::where('olx_id', INLINE_EXPECTED_OLX_ID)
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)
        ->delete();

    send($bot, '/savelisting '.INLINE_LISTING_URL.'?reason=observed_ad');

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage', 2);
    $reply->assertReplyText('🔄 Спроба 1: через проксі direct', 0);
    $reply->assertReplyText('✅ Оголошення збережене (2 фото, +380501112233).', 1);
});

test('admin saves listing via inline /savelisting <url>', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    fakeOlxOfferWithPhone();

    SavedAd::where('olx_id', INLINE_EXPECTED_OLX_ID)
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)
        ->delete();

    send($bot, '/savelisting '.INLINE_LISTING_URL);

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage', 2);
    $reply->assertReplyText('🔄 Спроба 1: через проксі direct', 0);
    $reply->assertReplyText('✅ Оголошення збережене (2 фото, +380501112233).', 1);

    expect(SavedAd::where('source', 'manual')
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)
        ->where('olx_id', INLINE_EXPECTED_OLX_ID)->count())->toBe(1);

    /** @var SavedAd $ad */
    $ad = SavedAd::where('source', 'manual')->where('olx_id', INLINE_EXPECTED_OLX_ID)->first();

    expect($ad)->not->toBeNull()
        ->and($ad->title)->toBe('Тестове оголошення')
        ->and($ad->price)->toBe(10000)
        ->and($ad->phone)->toBe('+380501112233')
        ->and($ad->images)->toHaveCount(2);
});

test('non-admin inline /savelisting <url> is rejected', function () {
    SavedAd::where('olx_id', INLINE_EXPECTED_OLX_ID)
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)
        ->delete();

    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    fakeOlxOfferWithPhone();

    send($bot, '/savelisting '.INLINE_LISTING_URL);

    $reply = $bot->reply();

    $reply->assertCalled('sendMessage');
    $reply->assertReplyText('⛔ Доступ заборонено.');

    expect(SavedAd::count())->toBe(0);
});

test('admin saves listing successfully', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    fakeOlxOfferWithPhone();

    send($bot, '/savelisting');
    $bot->reply();
    send($bot, LISTING_URL);

    $bot->reply()->assertCalled('sendMessage', 2);

    expect(SavedAd::where('source', 'manual')
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)->count())->toBe(1);

    /** @var SavedAd $ad */
    $ad = SavedAd::where('source', 'manual')->first();

    expect($ad->olx_id)->toBe(EXPECTED_OLX_ID)
        ->and($ad->title)->toBe('Тестове оголошення')
        ->and($ad->price)->toBe(10000)
        ->and($ad->phone)->toBe('+380501112233')
        ->and($ad->images)->toHaveCount(2);
});

test('duplicate manual save is rejected', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    fakeOlxOfferWithPhone();

    SavedAd::factory()->create([
        'olx_id' => EXPECTED_OLX_ID,
        'source' => 'manual',
        'telegram_chat_id' => (string) TEST_CHAT_ID,
    ]);

    send($bot, '/savelisting');
    $bot->reply();
    send($bot, LISTING_URL);

    $bot->reply()->assertCalled('sendMessage', 2);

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

    $reply = $bot->reply();
    $reply->assertCalled('sendMessage', 3);
    $reply->assertReplyText('❌ Оголошення не знайдено або недоступне.', 2);
});

test('admin saves listing via html scrape when api fails', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    Http::fake(function ($request) {
        $url = $request->url();

        if (str_contains($url, '/limited-phones') || str_contains($url, '/phones')) {
            return Http::response(['data' => ['phones' => ['+380671234567']]], 200);
        }

        if (preg_match('#/api/v1/offers/\d+/?$#', parse_url($url, PHP_URL_PATH) ?? '')) {
            return Http::response([], 404);
        }

        return Http::response(
            '<html><head><script type="application/ld+json">'
            .'[{"@type":"Product","name":"Тестове оголошення","offers":{"price":10000},'
            .'"image":['
            .'"https://ireland.apollo.olxcdn.com/v1/files/img1-UA/image;s=100x75",'
            .'"https://ireland.apollo.olxcdn.com/v1/files/img2-UA/image;s=100x75"'
            .']}]'
            .'</script></head><body>'
            .'https://ireland.apollo.olxcdn.com/v1/files/img1-UA/image;s=644x461 '
            .'https://ireland.apollo.olxcdn.com/v1/files/img1-UA/image;s=800x600 '
            .'https://ireland.apollo.olxcdn.com/v1/files/img2-UA/image;s={width}x{height}'
            .'</body></html>',
            200,
        );
    });

    SavedAd::where('olx_id', EXPECTED_OLX_ID)
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)
        ->delete();

    send($bot, '/savelisting');
    $bot->reply();
    send($bot, LISTING_URL);

    $reply = $bot->reply();
    $reply->assertCalled('sendMessage', 3);
    $reply->assertReplyText('🔄 Спроба 1: через проксі direct', 0);
    $reply->assertReplyText('🧹 Перехід на фінальний крок: скрапінг HTML сторінки оголошення...', 1);
    $reply->assertReplyText('✅ Оголошення збережене (2 фото, +380671234567).', 2);

    expect(SavedAd::where('source', 'manual')
        ->where('telegram_chat_id', (string) TEST_CHAT_ID)
        ->where('olx_id', EXPECTED_OLX_ID)->count())->toBe(1);

    /** @var SavedAd $ad */
    $ad = SavedAd::where('source', 'manual')->where('olx_id', EXPECTED_OLX_ID)->first();

    expect($ad)->not->toBeNull()
        ->and($ad->title)->toBe('Тестове оголошення')
        ->and($ad->price)->toBe(10000)
        ->and($ad->phone)->toBe('+380671234567')
        ->and($ad->images)->toEqual([
            'https://ireland.apollo.olxcdn.com/v1/files/img1-UA/image;s=644x461',
            'https://ireland.apollo.olxcdn.com/v1/files/img2-UA/image;s=644x461',
        ]);
});

test('admin saves listing via https proxy pool and prerendered state html fallback when api returns 403', function () {
    /** @var FakeNutgram $bot */
    $bot = app(Nutgram::class);

    adminChatId();

    $path = tempnam(sys_get_temp_dir(), 'olx-proxies-');
    file_put_contents($path, implode(PHP_EOL, [
        'socks5://46.33.34.225:1080',
        'https://47.85.161.37:8443',
        'http://65.108.159.129:5153',
        'http://45.194.2.104:8080',
    ]));

    $this->app->instance(OlxProxyPool::class, new OlxProxyPool(path: $path));

    $prerenderedState = json_encode([
        'ad' => [
            'ad' => [
                'id' => EXPECTED_OLX_ID,
                'title' => 'Окремий будинок',
                'url' => LISTING_URL,
                'createdTime' => '2026-12-01T10:00:00+02:00',
                'lastRefreshTime' => '2026-12-05T12:00:00+02:00',
                'validToTime' => '2026-12-31T10:00:00+02:00',
                'price' => ['regularPrice' => ['value' => 85000]],
                'photos' => [
                    'https://ireland.apollo.olxcdn.com/v1/files/house1-UA/image;s={width}x{height}',
                ],
                'contact' => ['phone' => '+380501234567'],
            ],
        ],
    ]);

    $html = '<html><body><script>window.__PRERENDERED_STATE__ = '.json_encode($prerenderedState).';</script></body></html>';

    Http::fake(function ($request) use ($html) {
        if (str_contains($request->url(), '/api/v1/offers/')) {
            return Http::response('CloudFront 403', 403);
        }

        return Http::response($html, 200);
    });

    try {
        SavedAd::where('olx_id', EXPECTED_OLX_ID)
            ->where('telegram_chat_id', (string) TEST_CHAT_ID)
            ->delete();

        send($bot, '/savelisting '.LISTING_URL);

        $reply = $bot->reply();
        $reply->assertCalled('sendMessage', 5);
        $reply->assertReplyText('🔄 Спроба 1: через проксі https://47.85.161.37:8443', 0);
        $reply->assertReplyText('🔄 Спроба 2: через проксі http://45.194.2.104:8080', 1);
        $reply->assertReplyText('🔄 Спроба 3: через проксі http://65.108.159.129:5153', 2);
        $reply->assertReplyText('🧹 Перехід на фінальний крок: скрапінг HTML сторінки оголошення...', 3);
        $reply->assertReplyText('✅ Оголошення збережене (1 фото, +380501234567).', 4);

        /** @var SavedAd $ad */
        $ad = SavedAd::where('source', 'manual')->where('olx_id', EXPECTED_OLX_ID)->first();

        expect($ad)->not->toBeNull()
            ->and($ad->title)->toBe('Окремий будинок')
            ->and($ad->price)->toBe(85000)
            ->and($ad->phone)->toBe('+380501234567')
            ->and($ad->images)->toEqual([
                'https://ireland.apollo.olxcdn.com/v1/files/house1-UA/image;s=644x461',
            ])
            ->and($ad->published_at?->toDateTimeString())->toBe('2026-12-01 10:00:00');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});
