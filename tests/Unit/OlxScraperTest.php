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

test('scrape olx listing parses json-ld product', function () {
    Http::fake([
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
        ->and($result['images'])->toEqual(['https://example.com/img1.jpg', 'https://example.com/img2.jpg']);
});

test('scrape olx listing falls back to regex h1 and price', function () {
    Http::fake([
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
        ->and($result['images'])->toEqual([]);
});

test('scrape olx listing returns empty on unsuccessful response', function () {
    Http::fake([
        'https://www.olx.ua/*' => Http::response('blocked', 403),
    ]);

    $client = new OlxHttpClient(maxRetries: 1);

    $result = OlxScraper::scrapeOlxListing($client, 'https://www.olx.ua/d/uk/obyavlenie/test-ID11yI73.html');

    expect($result)->toEqual(['title' => null, 'price' => null, 'images' => []]);
});
