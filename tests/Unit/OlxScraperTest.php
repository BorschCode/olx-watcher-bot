<?php

use App\Support\OlxHttpClient;
use App\Support\OlxScraper;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

test('scrape listing url extracts olx id from full url', function () {
    expect(OlxScraper::scrapeListingUrl('https://www.olx.ua/d/uk/obyavlenie/test-ID11yI73.html')['olx_id'])->toBe(939181893);
});

test('scrape listing url returns null id for non listing url', function () {
    expect(OlxScraper::scrapeListingUrl('https://www.olx.ua/uk/nedvizhimost/')['olx_id'])->toBeNull();
});

test('scrape olx listing parses json-ld product and phone', function () {
    Http::fake([
        '*/api/v1/offers/*/limited-phones*' => Http::response(['data' => ['phones' => ['+380501112233']]], 200),
        'https://www.olx.ua/*' => Http::response(
            '<html><head><script type="application/ld+json">'
            .'[{"@type":"Product","name":"Тестове оголошення","offers":{"price":10000},'
            .'"image":["https://example.com/img1.jpg","https://example.com/img2.jpg"]}]'
            .'</script></head><body></body></html>',
            200,
        ),
    ]);

    $client = new OlxHttpClient(maxRetries: 1);

    $result = OlxScraper::scrapeOlxListing($client, 'https://www.olx.ua/d/uk/obyavlenie/test-ID11yI73.html');

    expect($result['title'])->toBe('Тестове оголошення')
        ->and($result['price'])->toBe(10000)
        ->and($result['images'])->toEqual(['https://example.com/img1.jpg', 'https://example.com/img2.jpg'])
        ->and($result['phone'])->toBe('+380501112233');
});

test('scrape olx listing falls back to regex h1 and price', function () {
    Http::fake([
        '*/api/v1/offers/*/limited-phones*' => Http::response(['data' => ['phones' => []]], 200),
        '*/api/v1/offers/*/phones*' => Http::response(['data' => ['phones' => []]], 200),
        'https://www.olx.ua/*' => Http::response(
            '<html><head></head><body><h1>Продаю квартиру</h1>'
            .'<div>Ціна 25 000 грн</div></body></html>',
            200,
        ),
    ]);

    $client = new OlxHttpClient(maxRetries: 1);

    $result = OlxScraper::scrapeOlxListing($client, 'https://www.olx.ua/d/uk/obyavlenie/test-ID11yI73.html');

    expect($result['title'])->toBe('Продаю квартиру')
        ->and($result['price'])->toBe(25000)
        ->and($result['images'])->toEqual([])
        ->and($result['phone'])->toBeNull();
});

test('scrape olx listing extracts apollo cdn gallery images', function () {
    Http::fake([
        '*/api/v1/offers/*/limited-phones*' => Http::response(['data' => ['phones' => []]], 200),
        '*/api/v1/offers/*/phones*' => Http::response(['data' => ['phones' => []]], 200),
        'https://www.olx.ua/*' => Http::response(
            '<html><head></head><body>'
            .'"https:\/\/ireland.apollo.olxcdn.com\/v1\/files\/cover-UA\/image;s=800x600"'
            .'"https:\/\/ireland.apollo.olxcdn.com\/v1\/files\/gallery-UA\/image;s={width}x{height}"'
            .'</body></html>',
            200,
        ),
    ]);

    $client = new OlxHttpClient(maxRetries: 1);

    $result = OlxScraper::scrapeOlxListing($client, 'https://www.olx.ua/d/uk/obyavlenie/test-ID11yI73.html');

    expect($result['images'])->toEqual([
        'https://ireland.apollo.olxcdn.com/v1/files/cover-UA/image;s=644x461',
        'https://ireland.apollo.olxcdn.com/v1/files/gallery-UA/image;s=644x461',
    ]);
});

test('scrape olx listing dedupes the same photo at multiple sizes', function () {
    Http::fake([
        '*/api/v1/offers/*/limited-phones*' => Http::response(['data' => ['phones' => []]], 200),
        '*/api/v1/offers/*/phones*' => Http::response(['data' => ['phones' => []]], 200),
        'https://www.olx.ua/*' => Http::response(
            '<html><head><script type="application/ld+json">'
            .'[{"@type":"Product","name":"Квартира","offers":{"price":10000},'
            .'"image":['
            .'"https://ireland.apollo.olxcdn.com/v1/files/photo1-UA/image;s=100x75",'
            .'"https://ireland.apollo.olxcdn.com/v1/files/photo2-UA/image;s=100x75"'
            .']}]'
            .'</script></head><body>'
            .'https://ireland.apollo.olxcdn.com:443/v1/files/photo1-UA/image;s=644x461 '
            .'https://ireland.apollo.olxcdn.com/v1/files/photo1-UA/image;s=800x600 '
            .'https://ireland.apollo.olxcdn.com/v1/files/photo2-UA/image;s=1280x960 '
            .'https://ireland.apollo.olxcdn.com/v1/files/photo2-UA/image;s={width}x{height}'
            .'</body></html>',
            200,
        ),
    ]);

    $client = new OlxHttpClient(maxRetries: 1);

    $result = OlxScraper::scrapeOlxListing($client, 'https://www.olx.ua/d/uk/obyavlenie/test-ID11yI73.html');

    expect($result['images'])->toEqual([
        'https://ireland.apollo.olxcdn.com/v1/files/photo1-UA/image;s=644x461',
        'https://ireland.apollo.olxcdn.com/v1/files/photo2-UA/image;s=644x461',
    ]);
});

test('scrape olx listing returns empty on unsuccessful response', function () {
    Http::fake([
        'https://www.olx.ua/*' => Http::response('blocked', 403),
    ]);

    $client = new OlxHttpClient(maxRetries: 1);

    $result = OlxScraper::scrapeOlxListing($client, 'https://www.olx.ua/d/uk/obyavlenie/test-ID11yI73.html');

    expect($result)->toEqual(['title' => null, 'price' => null, 'images' => [], 'phone' => null]);
});

test('fetch olx phones tries limited-phones endpoint', function () {
    Http::fake([
        '*/limited-phones*' => Http::response(['data' => ['phones' => ['+380991112233']]], 200),
    ]);

    $client = new OlxHttpClient(maxRetries: 1);

    expect(OlxScraper::fetchOlxPhones($client, 123))->toBe('+380991112233');
});

test('scrape olx offer parses prerendered state using standard parser logic', function () {
    $prerenderedState = json_encode([
        'ad' => [
            'ad' => [
                'id' => 943274040,
                'title' => 'Будинок Гостомель',
                'url' => 'https://www.olx.ua/d/uk/obyavlenie/budinok-ID11PSFq.html',
                'createdTime' => '2026-12-01T10:00:00+02:00',
                'lastRefreshTime' => '2026-12-05T12:00:00+02:00',
                'validToTime' => '2026-12-31T10:00:00+02:00',
                'price' => ['regularPrice' => ['value' => 95000]],
                'photos' => [
                    'https://ireland.apollo.olxcdn.com/v1/files/pre1-UA/image;s={width}x{height}',
                    'https://ireland.apollo.olxcdn.com/v1/files/pre2-UA/image;s=1280x960',
                ],
                'contact' => ['phone' => '+380671112233'],
            ],
        ],
    ]);

    $html = '<html><body><script>window.__PRERENDERED_STATE__ = '.json_encode($prerenderedState).';</script></body></html>';

    Http::fake([
        'https://www.olx.ua/*' => Http::response($html, 200),
    ]);

    $client = new OlxHttpClient(maxRetries: 1);
    $result = OlxScraper::scrapeOlxOffer($client, 'https://www.olx.ua/d/uk/obyavlenie/budinok-ID11PSFq.html');

    expect($result)->not->toBeNull()
        ->and($result['offer']['title'])->toBe('Будинок Гостомель')
        ->and($result['offer']['created_time'])->toBe('2026-12-01T10:00:00+02:00')
        ->and($result['offer']['last_refresh_time'])->toBe('2026-12-05T12:00:00+02:00')
        ->and($result['offer']['price_valid_until'])->toBe('2026-12-31T10:00:00+02:00')
        ->and($result['price'])->toBe(95000)
        ->and($result['phone'])->toBe('+380671112233')
        ->and($result['images'])->toEqual([
            'https://ireland.apollo.olxcdn.com/v1/files/pre1-UA/image;s=644x461',
            'https://ireland.apollo.olxcdn.com/v1/files/pre2-UA/image;s=644x461',
        ]);
});
