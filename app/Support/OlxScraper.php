<?php

namespace App\Support;

use App\Models\Listing;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OlxScraper
{
    private const string LISTING_URL_PATTERN = '/^https?:\/\/(www\.)?olx\.ua\/(?:d\/uk\/)?obyavlenie\/[^\/]*-ID([A-Za-z0-9]+)\.html/';

    private const string SHORT_LISTING_URL_PATTERN = '/^https?:\/\/(www\.)?olx\.ua\/uk\/(\d+)\/?(?:\?.*)?$/';

    /** @return array{url: string, olx_id: int|null} */
    public static function scrapeListingUrl(string $url): array
    {
        if (preg_match(self::SHORT_LISTING_URL_PATTERN, $url, $m)) {
            $id = (int) $m[2];

            return ['url' => $url, 'olx_id' => $id > 0 ? $id : null];
        }

        if (! preg_match(self::LISTING_URL_PATTERN, $url, $m)) {
            return ['url' => $url, 'olx_id' => null];
        }

        $chars = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $result = 0;

        foreach (str_split($m[2]) as $char) {
            $pos = strpos($chars, $char);
            if ($pos === false) {
                return ['url' => $url, 'olx_id' => null];
            }
            $result = $result * 62 + $pos;
        }

        return ['url' => $url, 'olx_id' => $result > 0 ? $result : null];
    }

    /**
     * Scrape OLX HTML listing page for title, price, images and phone.
     *
     * @return array{title: string|null, price: int|null, images: string[], phone: string|null}
     */
    public static function scrapeOlxListing(OlxHttpClient $client, string $url): array
    {
        $scraped = self::scrapeOlxOffer($client, $url);

        if ($scraped === null) {
            return ['title' => null, 'price' => null, 'images' => [], 'phone' => null];
        }

        return [
            'title' => $scraped['offer']['title'] ?? null,
            'price' => $scraped['price'],
            'images' => $scraped['images'],
            'phone' => $scraped['phone'],
        ];
    }

    /**
     * Extract the first OLX listing URL from arbitrary message text.
     */
    public static function extractListingUrlFromText(string $text): ?string
    {
        if (preg_match('/https?:\/\/(?:www\.)?olx\.ua\/\S+/i', $text, $m)) {
            return rtrim($m[0], ".,);]>\r\n");
        }

        return null;
    }

    /**
     * Fetch an OLX offer via the REST offer API using OlxHttpClient (proxy pool + fingerprint retries).
     *
     * @return array{
     *     offer: array<string, mixed>,
     *     price: int|null,
     *     images: string[],
     *     phone: string|null,
     * }|null
     */
    public static function fetchOlxApiOffer(OlxHttpClient $client, int $olxId, ?callable $onAttempt = null): ?array
    {
        try {
            $response = $client->get(
                url: "https://www.olx.ua/api/v1/offers/{$olxId}",
                context: 'json',
                logKey: 'OLX API fetch failed',
                onAttempt: $onAttempt,
            );

            if (! $response->successful()) {
                Log::warning('OLX API offer request unsuccessful', [
                    'olx_id' => $olxId,
                    'status' => $response->status(),
                    'body' => Str::limit($response->body(), 200),
                ]);

                return null;
            }

            $offer = $response->json('data');

            if (! is_array($offer) || empty($offer)) {
                Log::warning('OLX API offer returned empty data', [
                    'olx_id' => $olxId,
                    'status' => $response->status(),
                ]);

                return null;
            }

            return [
                'offer' => $offer,
                'price' => Listing::extractPrice($offer),
                'images' => Listing::extractImages($offer),
                'phone' => null,
            ];
        } catch (\Throwable $e) {
            Log::warning('OLX API offer fetch threw', [
                'olx_id' => $olxId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Scrape OLX HTML listing page and return a normalized offer payload matching SyncOlxListings.
     *
     * @return array{
     *     offer: array<string, mixed>,
     *     price: int|null,
     *     images: string[],
     *     phone: string|null,
     * }|null
     */
    public static function scrapeOlxOffer(OlxHttpClient $client, string $url, ?int $olxId = null, bool $fetchPhone = true): ?array
    {
        $olxId ??= self::scrapeListingUrl($url)['olx_id'];

        try {
            $response = $client->get(
                url: $url,
                context: 'html',
                logKey: 'OLX HTML scrape failed',
            );

            if (! $response->successful() || $response->body() === '') {
                Log::warning('OLX HTML scrape unsuccessful', [
                    'url' => $url,
                    'status' => $response->status(),
                    'body_length' => strlen($response->body() ?? ''),
                ]);

                return null;
            }

            $parsed = self::parseHtml((string) $response->body());

            // Phone numbers are revealed via a separate OLX endpoint when absent from HTML state.
            $phone = $parsed['phone'] ?? ($fetchPhone && $olxId !== null
                ? self::fetchOlxPhones($client, $olxId)
                : null);

            if (
                $parsed['title'] === null
                && $parsed['price'] === null
                && $parsed['images'] === []
                && $phone === null
            ) {
                return null;
            }

            return [
                'offer' => [
                    'title' => $parsed['title'],
                    'url' => $parsed['url'] ?? $url,
                    'created_time' => $parsed['created_time'],
                    'last_refresh_time' => $parsed['last_refresh_time'],
                    'price_valid_until' => $parsed['price_valid_until'],
                ],
                'price' => $parsed['price'],
                'images' => $parsed['images'],
                'phone' => $phone,
            ];
        } catch (\Throwable $e) {
            Log::warning('OLX HTML scrape threw', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Extract and decode OLX's `window.__PRERENDERED_STATE__` JSON blob from HTML.
     *
     * @return array<string, mixed>|null
     */
    public static function extractPrerenderedState(string $html): ?array
    {
        if (! preg_match('/window\.__PRERENDERED_STATE__\s*=\s*"/', $html, $matches, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $quotePos = $matches[0][1] + strlen($matches[0][0]) - 1;

        // Scan past the opening quote, respecting backslash escapes, to find the closing quote
        $i = $quotePos + 1;
        $len = strlen($html);
        while ($i < $len) {
            $c = $html[$i];
            if ($c === '\\') {
                $i += 2;
            } elseif ($c === '"') {
                break;
            } else {
                $i++;
            }
        }

        $jsonStringLiteral = substr($html, $quotePos, $i - $quotePos + 1);
        $innerJson = json_decode($jsonStringLiteral);

        if (! is_string($innerJson)) {
            return null;
        }

        $data = json_decode($innerJson, true);

        return is_array($data) ? $data : null;
    }

    /**
     * Normalize a single prerendered OLX ad payload to match the REST/GraphQL offer shape.
     *
     * @param  array<string, mixed>  $ad
     * @return array<string, mixed>
     */
    public static function normalizePrerenderedAd(array $ad): array
    {
        $photos = is_array($ad['photos'] ?? null) ? $ad['photos'] : [];

        return [
            'id' => (int) ($ad['id'] ?? 0),
            'title' => $ad['title'] ?? '',
            'url' => $ad['url'] ?? '',
            'created_time' => $ad['createdTime'] ?? null,
            'last_refresh_time' => $ad['lastRefreshTime'] ?? null,
            'price_valid_until' => $ad['validToTime'] ?? null,
            'address' => $ad['address'] ?? null,
            'areaServed' => $ad['areaServed'] ?? null,
            'location' => $ad['location'] ?? null,
            'city' => $ad['city'] ?? null,
            'params' => self::buildParamsFromPrerenderedAd($ad),
            'photos' => array_values(array_filter(array_map(
                static function (mixed $photo): ?array {
                    if (is_string($photo) && $photo !== '') {
                        return ['link' => $photo];
                    }

                    if (is_array($photo) && is_string($photo['link'] ?? null) && $photo['link'] !== '') {
                        return ['link' => $photo['link']];
                    }

                    return null;
                },
                $photos,
            ))),
        ];
    }

    /**
     * @param  array<string, mixed>  $ad
     * @return array<int, array<string, mixed>>
     */
    public static function buildParamsFromPrerenderedAd(array $ad): array
    {
        $params = [];
        $priceValue = $ad['price']['regularPrice']['value'] ?? $ad['price']['value'] ?? null;

        if ($priceValue !== null) {
            $params[] = [
                'key' => 'price',
                'value' => ['value' => $priceValue],
            ];
        }

        foreach ($ad['params'] ?? [] as $param) {
            if (! is_array($param) || ($param['key'] ?? '') === 'price') {
                continue;
            }

            $params[] = $param;
        }

        return $params;
    }

    /**
     * Fetch revealed phone numbers for an offer from OLX.
     *
     * Tries both limited-phones and phones endpoints used by OLX frontends.
     *
     * @return string|null First phone number, or null when unavailable.
     */
    public static function fetchOlxPhones(OlxHttpClient $client, int $olxId): ?string
    {
        $endpoints = [
            "https://www.olx.ua/api/v1/offers/{$olxId}/limited-phones/",
            "https://www.olx.ua/api/v1/offers/{$olxId}/phones/",
        ];

        foreach ($endpoints as $url) {
            try {
                $response = $client->get(
                    url: $url,
                    context: 'json',
                    logKey: 'OLX phones fetch failed',
                );

                if (! $response->successful()) {
                    continue;
                }

                $data = $response->json();
                $phones = $data['data']['phones'] ?? $data['phones'] ?? null;

                if (! is_array($phones) || $phones === []) {
                    continue;
                }

                foreach ($phones as $phone) {
                    if (is_string($phone) && $phone !== '') {
                        return $phone;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('OLX phones fetch threw', [
                    'olx_id' => $olxId,
                    'url' => $url,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return null;
    }

    /**
     * @return array{
     *     title: string|null,
     *     url: string|null,
     *     price: int|null,
     *     images: string[],
     *     phone: string|null,
     *     created_time: mixed,
     *     last_refresh_time: mixed,
     *     price_valid_until: mixed,
     * }
     */
    private static function parseHtml(string $html): array
    {
        $empty = [
            'title' => null,
            'url' => null,
            'price' => null,
            'images' => [],
            'phone' => null,
            'created_time' => null,
            'last_refresh_time' => null,
            'price_valid_until' => null,
        ];

        // Primary: window.__PRERENDERED_STATE__ (same parser used by SyncOlxListings).
        $parsed = self::fromPrerenderedState($html) ?? $empty;

        // Fallback 1: JSON-LD Product schema.
        if ($parsed['title'] === null && $parsed['price'] === null && $parsed['images'] === []) {
            $jsonLd = self::extractJsonLd($html);
            if (is_array($jsonLd)) {
                $parsed = array_merge($empty, self::fromJsonLd($jsonLd));
            }
        }

        // Fallback 2: Regex H1/title, price, og:image.
        if ($parsed['title'] === null && $parsed['price'] === null && $parsed['images'] === []) {
            $parsed = array_merge($empty, self::fromRegex($html));
        }

        $parsed['images'] = self::normalizeImages($parsed['images']);

        // CDN HTML embeds every size variant (and related-ad thumbs). Only use it
        // when structured signals gave us no gallery images.
        if ($parsed['images'] === []) {
            $parsed['images'] = self::normalizeImages(self::extractCdnImages($html));
        }

        return $parsed;
    }

    /**
     * @return array{
     *     title: string|null,
     *     url: string|null,
     *     price: int|null,
     *     images: string[],
     *     phone: string|null,
     *     created_time: mixed,
     *     last_refresh_time: mixed,
     *     price_valid_until: mixed,
     * }|null
     */
    private static function fromPrerenderedState(string $html): ?array
    {
        $state = self::extractPrerenderedState($html);

        if ($state === null) {
            return null;
        }

        $ad = $state['ad']['ad'] ?? $state['ad'] ?? null;

        if (! is_array($ad) || (! isset($ad['title']) && ! isset($ad['photos']) && ! isset($ad['price']))) {
            return null;
        }

        $offer = self::normalizePrerenderedAd($ad);
        $title = trim((string) ($offer['title'] ?? ''));
        $url = trim((string) ($offer['url'] ?? ''));

        $contact = is_array($ad['contact'] ?? null) ? $ad['contact'] : [];
        $rawPhone = $contact['phone'] ?? ($ad['phones'][0] ?? null);
        $phone = is_string($rawPhone) && trim($rawPhone) !== '' ? trim($rawPhone) : null;

        return [
            'title' => $title !== '' ? $title : null,
            'url' => $url !== '' ? $url : null,
            'price' => Listing::extractPrice($offer),
            'images' => Listing::extractImages($offer),
            'phone' => $phone,
            'created_time' => $offer['created_time'] ?? null,
            'last_refresh_time' => $offer['last_refresh_time'] ?? null,
            'price_valid_until' => $offer['price_valid_until'] ?? null,
        ];
    }

    /**
     * Collect OLX CDN image URLs from raw HTML (gallery photos).
     *
     * @return string[]
     */
    private static function extractCdnImages(string $html): array
    {
        $images = [];

        if (preg_match_all(
            '/https?:\\\\?\/\\\\?\/[^"\'\s<>]*apollo\.olxcdn\.com[^"\'\s<>]*/i',
            $html,
            $matches,
        )) {
            foreach ($matches[0] as $raw) {
                $url = self::normalizeImageUrl($raw);

                if (str_contains($url, 'apollo.olxcdn.com') && str_contains($url, '/image')) {
                    $images[] = $url;
                }
            }
        }

        return $images;
    }

    /**
     * Keep one URL per photo (OLX repeats the same file at many sizes).
     *
     * @param  string[]  $images
     * @return string[]
     */
    private static function normalizeImages(array $images): array
    {
        $unique = [];

        foreach ($images as $image) {
            if (! is_string($image) || $image === '') {
                continue;
            }

            $normalized = self::normalizeImageUrl($image);
            $key = self::imageDedupeKey($normalized) ?? $normalized;

            if (! isset($unique[$key])) {
                $unique[$key] = $normalized;
            }
        }

        return array_values($unique);
    }

    private static function normalizeImageUrl(string $url): string
    {
        $url = stripcslashes($url);
        $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5);
        $url = preg_replace('#^(https?://[^/]+):443/#i', '$1/', $url) ?? $url;
        $url = preg_replace('/;s=\{width\}x\{height\}/', ';s=644x461', $url) ?? $url;
        $url = preg_replace('/;s=\d+x\d+/', ';s=644x461', $url) ?? $url;

        return str_replace(
            ['{width}x{height}', '{width}', '{height}'],
            ['644x461', '644', '461'],
            $url,
        );
    }

    private static function imageDedupeKey(string $url): ?string
    {
        if (preg_match('#apollo\.olxcdn\.com(?::\d+)?/v1/files/([^/]+)/image#i', $url, $m)) {
            return strtolower($m[1]);
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function extractJsonLd(string $html): ?array
    {
        if (preg_match('/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $m)) {
            $decoded = json_decode((string) $m[1], true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $jsonLd
     * @return array{title: string|null, price: int|null, images: string[]}
     */
    private static function fromJsonLd(array $jsonLd): array
    {
        $products = self::collectProducts($jsonLd);

        foreach ($products as $product) {
            if (! is_array($product)) {
                continue;
            }

            $title = (string) ($product['name'] ?? '');
            $title = $title !== '' ? $title : null;

            $offers = $product['offers'] ?? null;
            $price = self::extractJsonLdPrice($offers);

            $image = $product['image'] ?? null;
            $images = self::collectImages($image ?? []);

            if ($title !== null || $price !== null || $images !== []) {
                return [
                    'title' => $title,
                    'price' => $price,
                    'images' => $images,
                ];
            }
        }

        return ['title' => null, 'price' => null, 'images' => []];
    }

    /**
     * @param  array<string, mixed>  $jsonLd
     * @return list<array<string, mixed>>
     */
    private static function collectProducts(array $jsonLd): array
    {
        $products = [];

        foreach ($jsonLd as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (($item['@type'] ?? null) === 'Product') {
                $products[] = $item;
            }

            if (isset($item['@graph']) && is_array($item['@graph'])) {
                foreach ($item['@graph'] as $graphItem) {
                    if (is_array($graphItem) && (($graphItem['@type'] ?? null) === 'Product')) {
                        $products[] = $graphItem;
                    }
                }
            }
        }

        return $products;
    }

    /**
     * @param  array<string, mixed>|null  $offers
     */
    private static function extractJsonLdPrice($offers): ?int
    {
        $offersArr = is_array($offers) ? [$offers] : [];

        foreach ($offersArr as $offer) {
            if (! is_array($offer)) {
                continue;
            }

            foreach (['price', 'priceSpecification'] as $key) {
                $value = $offer[$key] ?? null;

                if (is_array($value)) {
                    foreach ($value as $nested) {
                        if (is_array($nested)) {
                            $price = self::priceFromValue($nested['price'] ?? null);
                            if ($price !== null) {
                                return $price;
                            }
                        }
                    }
                }

                if (($price = self::priceFromValue($value)) !== null) {
                    return $price;
                }
            }
        }

        return null;
    }

    private static function priceFromValue(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return (int) $value ?: null;
        }

        $clean = preg_replace('/[^0-9.,]/', '', (string) $value);
        $clean = str_replace(',', '.', $clean);

        return $clean !== '' ? (int) floatval($clean) : null;
    }

    /**
     * @param  list<array<string, mixed>>|array<string, mixed>|string|null  $image
     * @return string[]
     */
    private static function collectImages($image): array
    {
        $images = [];

        if (is_string($image)) {
            $images[] = $image;
        } elseif (is_array($image)) {
            foreach ($image as $entry) {
                if (is_string($entry)) {
                    $images[] = $entry;
                } elseif (is_array($entry)) {
                    $url = $entry['url'] ?? $entry['contentUrl'] ?? null;
                    if (is_string($url) && $url !== '') {
                        $images[] = $url;
                    }
                }
            }
        }

        return $images;
    }

    /**
     * @return array{title: string|null, price: int|null, images: string[]}
     */
    private static function fromRegex(string $html): array
    {
        $title = null;

        if (preg_match('/<h1[^>]*>(.*?)<\/h1>/is', $html, $m)) {
            $title = trim(strip_tags($m[1]));
        }

        if ($title === null && preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
            $title = trim(strip_tags($m[1]));
        }

        $title = $title !== '' ? $title : null;

        $price = null;

        if (preg_match('/(\d[\d\s]*)\s*(грн|₴|uah|usd|€|\$)/iu', $html, $m)) {
            $price = (int) str_replace(' ', '', $m[1]);
            if ($price <= 0) {
                $price = null;
            }
        }

        $images = [];

        // og:image / twitter:image meta tags are the most reliable image signals in OLX HTML.
        if (preg_match_all('/<meta[^>]+(?:property|name)=["\'](?:og:image|twitter:image)["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $metaImages)) {
            foreach ($metaImages[1] as $image) {
                if (str_contains($image, 'http')) {
                    $images[] = $image;
                }
            }
        }

        return [
            'title' => $title,
            'price' => $price,
            'images' => array_unique(array_filter($images)),
        ];
    }
}
