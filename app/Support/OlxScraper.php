<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

class OlxScraper
{
    private const string LISTING_URL_PATTERN = '/^https?:\/\/(www\.)?olx\.ua\/(?:d\/uk\/)?obyavlenie\/[^\/]*-ID([A-Za-z0-9]+)\.html/';

    /** @return array{url: string, olx_id: int|null} */
    public static function scrapeListingUrl(string $url): array
    {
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
     * Scrape OLX HTML listing page for title, price, images.
     *
     * @return array{title: string|null, price: int|null, images: string[]}
     */
    public static function scrapeOlxListing(OlxHttpClient $client, string $url): array
    {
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

                return ['title' => null, 'price' => null, 'images' => []];
            }

            return self::parseHtml((string) $response->body());
        } catch (\Throwable $e) {
            Log::warning('OLX HTML scrape threw', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return ['title' => null, 'price' => null, 'images' => []];
        }
    }

    /**
     * @return array{title: string|null, price: int|null, images: string[]}
     */
    private static function parseHtml(string $html): array
    {
        // JSON-LD Product offers the cleanest structured signal on OLX HTML pages.
        $jsonLd = self::extractJsonLd($html);

        if (is_array($jsonLd)) {
            $parsed = self::fromJsonLd($jsonLd);

            if ($parsed['title'] !== null || $parsed['price'] !== null || $parsed['images'] !== []) {
                return $parsed;
            }
        }

        return self::fromRegex($html);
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

        if (preg_match_all('/<link[^>]*rel=["\']canonical["\'][^>]*href=["\']([^"\']+)["\']/i', $html, $links)) {
            foreach ($links[1] as $link) {
                if (str_contains($link, 'olx.ua')) {
                    $images[] = $link;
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
