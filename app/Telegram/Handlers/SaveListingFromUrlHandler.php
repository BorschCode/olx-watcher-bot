<?php

namespace App\Telegram\Handlers;

use App\Models\Listing;
use App\Models\SavedAd;
use App\Support\OlxHttpClient;
use App\Support\OlxScraper;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;

class SaveListingFromUrlHandler
{
    private const string CACHE_PREFIX = 'olx_save_listing:';

    private const int CACHE_TTL_SECONDS = 600;

    public function __invoke(Nutgram $bot): void
    {
        $chatId = (string) $bot->chatId();
        $text = $bot->message()?->text ?? '';
        $adminChatId = (string) config('nutgram.admin_chat_id', '');
        $isAdmin = $adminChatId !== '' && $chatId === $adminChatId;

        if ($this->isSaveListingCommand($text)) {
            if (! $isAdmin) {
                Log::warning('Unauthorized manual save attempt', [
                    'chat_id' => $chatId,
                    'user_id' => $bot->userId(),
                ]);

                $bot->sendMessage(text: '⛔ Доступ заборонено.');

                return;
            }

            $url = $this->extractUrlFromCommand($text);

            if ($url !== null) {
                $this->processUrl($bot, $url);

                return;
            }

            Cache::put(self::cacheKey($chatId), true, now()->addSeconds(self::CACHE_TTL_SECONDS));

            $bot->sendMessage(
                text: '🔗 Надішліть посилання на оголошення OLX, яке бажаєте зберегти.',
            );

            return;
        }

        if (! $isAdmin) {
            return;
        }

        $pending = Cache::get(self::cacheKey($chatId));
        if (! $pending) {
            return;
        }

        Cache::forget(self::cacheKey($chatId));

        $this->processUrl($bot, $text);
    }

    private function isSaveListingCommand(string $text): bool
    {
        return preg_match('/^\/savelisting(@\w+)?(\s.+)?$/', $text) === 1;
    }

    private function extractUrlFromCommand(string $text): ?string
    {
        if (! preg_match('/^\/savelisting(@\w+)?\s+(\S+)$/', $text, $m)) {
            return null;
        }

        return $m[2];
    }

    private function processUrl(Nutgram $bot, string $text): void
    {
        $olxId = $this->extractOlxId($text);

        if ($olxId === null) {
            $bot->sendMessage(
                text: '❌ Некоректне посилання. Надішліть посилання на оголошення OLX, наприклад:'
                    ."\nhttps://www.olx.ua/d/uk/obyavlenie/...-ID11yI73.html",
            );

            return;
        }

        $chatId = (string) $bot->chatId();

        Log::info('SaveListingFromUrlHandler: fetching OLX offer', [
            'olx_id' => $olxId,
            'url' => $text,
            'telegram_chat_id' => $chatId,
        ]);

        $onAttempt = function (int $a, ?string $proxy) use ($bot, $chatId): void {
            $proxyLabel = $proxy !== null && $proxy !== '' ? $proxy : 'direct';
            $bot->sendMessage(
                chat_id: $chatId,
                text: "🔄 Спроба {$a}: через проксі {$proxyLabel}",
            );
        };

        // Same client as SyncOlxListings: free proxy pool + fingerprint retries.
        $client = new OlxHttpClient;

        $cached = Cache::get("olx_offer_{$olxId}")
            ?? $this->fetchFromOlxApi($client, (int) $olxId, $onAttempt);

        $phone = null;
        $phoneAttempted = false;
        $images = is_array($cached['images'] ?? null) ? $cached['images'] : [];

        // Photos + phone are the core of /savelisting.
        // Scrape HTML when the offer API fails or returns no gallery images.
        if ($cached === null || $images === []) {
            if ($cached === null) {
                $bot->sendMessage(
                    chat_id: $chatId,
                    text: '🧹 Перехід на фінальний крок: скрапінг HTML сторінки оголошення...',
                );
            }

            $scraped = OlxScraper::scrapeOlxListing($client, $text);
            $phone = $scraped['phone'];
            $phoneAttempted = true;

            if ($images === [] && $scraped['images'] !== []) {
                $images = $scraped['images'];
            }

            if ($cached === null) {
                if ($scraped['title'] === null && $scraped['price'] === null && $images === [] && $phone === null) {
                    Log::warning('SaveListingFromUrlHandler: OLX HTML scrape returned nothing', [
                        'olx_id' => $olxId,
                        'url' => $text,
                    ]);

                    $bot->sendMessage(text: '❌ Оголошення не знайдено або недоступне.');

                    return;
                }

                $cached = [
                    'offer' => [
                        'title' => $scraped['title'],
                        'url' => $text,
                    ],
                    'price' => $scraped['price'],
                    'images' => $images,
                ];
            }
        }

        if (! $phoneAttempted) {
            $phone = OlxScraper::fetchOlxPhones($client, (int) $olxId);
        }

        $offer = $cached['offer'];

        $savedAd = SavedAd::firstOrCreate(
            [
                'olx_id' => (int) $olxId,
                'source' => 'manual',
                'telegram_chat_id' => (string) $bot->chatId(),
            ],
            [
                'title' => $offer['title'] ?? '',
                'url' => $offer['url'] ?? $text,
                'phone' => $phone,
                'price' => $cached['price'],
                'images' => $images !== [] ? $images : null,
                'published_at' => $this->parseDate($offer['created_time'] ?? null),
                'refreshed_at' => $this->parseDate($offer['last_refresh_time'] ?? $offer['lastRefreshTime'] ?? null),
                'valid_until' => $this->parseDate($offer['price_valid_until'] ?? $offer['validToTime'] ?? null),
            ],
        );

        if (! $savedAd->wasRecentlyCreated) {
            $bot->sendMessage(text: '📌 Оголошення вже збережене раніше.');

            return;
        }

        Log::info('Ad saved manually', [
            'olx_id' => $olxId,
            'telegram_chat_id' => $bot->chatId(),
            'saved_ad_id' => $savedAd->id,
            'images_count' => is_array($savedAd->images) ? count($savedAd->images) : 0,
            'has_phone' => filled($savedAd->phone),
        ]);

        $photoLabel = is_array($savedAd->images) && $savedAd->images !== []
            ? count($savedAd->images).' фото'
            : 'без фото';
        $phoneLabel = filled($savedAd->phone) ? $savedAd->phone : 'телефон не знайдено';

        $bot->sendMessage(text: "✅ Оголошення збережене ({$photoLabel}, {$phoneLabel}).");
    }

    private function extractOlxId(string $text): ?int
    {
        // Full listing URL: ...obyavlenie/<slug>-ID<base62>.html
        if (preg_match('/^https?:\/\/(www\.)?olx\.ua\/(?:d\/uk\/)?obyavlenie\/[^\/]*-ID([A-Za-z0-9]+)\.html/', $text, $m)) {
            $chars = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
            $result = 0;

            foreach (str_split($m[2]) as $char) {
                $pos = strpos($chars, $char);
                if ($pos === false) {
                    return null;
                }

                $result = $result * 62 + $pos;
            }

            return $result > 0 ? $result : null;
        }

        // Short numeric URL: olx.ua/uk/<numeric>/
        if (preg_match('/^https?:\/\/(www\.)?olx\.ua\/uk\/(\d+)\/?(?:\?.*)?$/', $text, $m)) {
            return (int) $m[2] > 0 ? (int) $m[2] : null;
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function fetchFromOlxApi(OlxHttpClient $client, int $olxId, ?callable $onAttempt = null): ?array
    {
        try {
            $response = $client->get(
                url: "https://www.olx.ua/api/v1/offers/{$olxId}",
                context: 'json',
                logKey: 'OLX API fetch failed in SaveListingFromUrlHandler',
                onAttempt: $onAttempt,
            );

            Log::debug('SaveListingFromUrlHandler: OLX API response', [
                'olx_id' => $olxId,
                'status' => $response->status(),
            ]);

            if (! $response->successful()) {
                Log::warning('SaveListingFromUrlHandler: OLX API request unsuccessful', [
                    'olx_id' => $olxId,
                    'status' => $response->status(),
                    'body' => Str::limit($response->body(), 200),
                ]);

                return null;
            }

            $offer = $response->json('data');

            if (! is_array($offer) || empty($offer)) {
                Log::warning('SaveListingFromUrlHandler: OLX API returned empty offer data', [
                    'olx_id' => $olxId,
                    'status' => $response->status(),
                ]);

                return null;
            }

            return [
                'offer' => $offer,
                'price' => Listing::extractPrice($offer),
                'images' => Listing::extractImages($offer),
            ];
        } catch (\Throwable $e) {
            Log::warning('OLX API fetch failed in SaveListingFromUrlHandler', [
                'olx_id' => $olxId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function parseDate(mixed $date): ?CarbonImmutable
    {
        if ($date === null) {
            return null;
        }

        try {
            return is_numeric($date)
                ? CarbonImmutable::createFromTimestamp((int) $date)
                : CarbonImmutable::parse((string) $date);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function cacheKey(string $chatId): string
    {
        return self::CACHE_PREFIX.$chatId;
    }
}
