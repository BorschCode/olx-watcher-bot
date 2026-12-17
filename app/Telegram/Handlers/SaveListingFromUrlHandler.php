<?php

namespace App\Telegram\Handlers;

use App\Models\Listing;
use App\Models\SavedAd;
use App\Support\OlxHttpClient;
use App\Support\OlxScraper;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;

class SaveListingFromUrlHandler
{
    private const string CACHE_PREFIX = 'olx_save_listing:';

    private const string PHONE_CACHE_PREFIX = 'olx_save_listing_phone:';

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

        $phonePending = Cache::get(self::phoneCacheKey($chatId));
        if ($phonePending !== null && $phonePending !== false) {
            $this->handleManualPhoneInput($bot, $text, (int) $phonePending);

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

        // Same client as SyncOlxListings: HTTPS-only proxy pool + fingerprint retries.
        $client = app(OlxHttpClient::class);

        $cached = Cache::get("olx_offer_{$olxId}")
            ?? $this->fetchFromOlxApi($client, (int) $olxId, $onAttempt);

        $phone = null;
        $phoneAttempted = false;
        $images = is_array($cached['images'] ?? null) ? $cached['images'] : [];

        // Photos + phone are the core of /savelisting.
        // Scrape HTML using the standard prerendered/JSON-LD parser when the offer API fails or returns no gallery images.
        if ($cached === null || $images === []) {
            if ($cached === null) {
                $bot->sendMessage(
                    chat_id: $chatId,
                    text: '🧹 Перехід на фінальний крок: скрапінг HTML сторінки оголошення...',
                );
            }

            $scraped = OlxScraper::scrapeOlxOffer($client, $text, (int) $olxId);

            if ($scraped === null) {
                if ($cached === null) {
                    Log::warning('SaveListingFromUrlHandler: OLX HTML scrape returned nothing', [
                        'olx_id' => $olxId,
                        'url' => $text,
                    ]);

                    $bot->sendMessage(text: '❌ Оголошення не знайдено або недоступне.');

                    return;
                }
            } else {
                $phone = $scraped['phone'];
                $phoneAttempted = true;

                if ($images === [] && $scraped['images'] !== []) {
                    $images = $scraped['images'];
                }

                if ($cached === null) {
                    $cached = $scraped;
                }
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
            $bot->sendMessage(text: '📌 Advertisement already saved previously.');

            return;
        }

        Log::info('Ad saved manually', [
            'olx_id' => $olxId,
            'telegram_chat_id' => $bot->chatId(),
            'saved_ad_id' => $savedAd->id,
            'images_count' => is_array($savedAd->images) ? count($savedAd->images) : 0,
            'has_phone' => filled($savedAd->phone),
        ]);

        $photoCount = is_array($savedAd->images) && $savedAd->images !== []
            ? count($savedAd->images)
            : 0;
        $photoLabel = $photoCount > 0 ? $photoCount.' photos' : 'no photos';

        if (filled($savedAd->phone)) {
            $bot->sendMessage(text: "✅ Advertisement saved successfully ({$photoLabel}, {$savedAd->phone}).");

            return;
        }

        $bot->sendMessage(
            text: "✅ Advertisement saved successfully ({$photoLabel}), but the seller's phone number could not be retrieved. You can enter it manually."
                ."\n\n📞 Please enter the seller's phone number. You can also cancel this step.",
        );

        Cache::put(
            self::phoneCacheKey((string) $bot->chatId()),
            $savedAd->id,
            now()->addSeconds(self::CACHE_TTL_SECONDS),
        );
    }

    /**
     * Handle manual phone number input for an advertisement saved without a phone.
     */
    private function handleManualPhoneInput(Nutgram $bot, string $text, int $savedAdId): void
    {
        $chatId = (string) $bot->chatId();

        if (strtolower(trim($text)) === '/cancel') {
            Cache::forget(self::phoneCacheKey($chatId));

            $bot->sendMessage(text: '👌 Advertisement kept without a phone number. You can add it later.');

            return;
        }

        $normalized = $this->normalizePhone($text);

        if ($normalized === null) {
            $bot->sendMessage(text: '❌ Invalid phone number. Please enter a valid phone number.');

            return;
        }

        $savedAd = SavedAd::where('id', $savedAdId)
            ->where('telegram_chat_id', $chatId)
            ->first();

        if ($savedAd === null) {
            Log::warning('Manual phone update: advertisement not found or does not belong to chat', [
                'saved_ad_id' => $savedAdId,
                'telegram_chat_id' => $chatId,
                'user_id' => $bot->userId(),
            ]);

            Cache::forget(self::phoneCacheKey($chatId));

            $bot->sendMessage(text: '❌ Advertisement not found. Please try saving it again.');

            return;
        }

        $savedAd->update(['phone' => $normalized]);

        Cache::forget(self::phoneCacheKey($chatId));

        Log::info('Manual phone number added to advertisement', [
            'saved_ad_id' => $savedAd->id,
            'olx_id' => $savedAd->olx_id,
            'telegram_chat_id' => $chatId,
            'phone' => $normalized,
        ]);

        $bot->sendMessage(text: '✅ Phone number successfully added to the advertisement.');
    }

    private function normalizePhone(string $phone): ?string
    {
        $cleaned = trim($phone);
        $cleaned = preg_replace('/[\s\-()]+/', '', $cleaned);

        if ($cleaned === '') {
            return null;
        }

        if (! str_starts_with($cleaned, '+')) {
            $cleaned = '+'.$cleaned;
        }

        if (! preg_match('/^\+\d{7,15}$/', $cleaned)) {
            return null;
        }

        return $cleaned;
    }

    private static function phoneCacheKey(string $chatId): string
    {
        return self::PHONE_CACHE_PREFIX.$chatId;
    }

    private static function cacheKey(string $chatId): string
    {
        return self::CACHE_PREFIX.$chatId;
    }

    private function extractOlxId(string $text): ?int
    {
        return OlxScraper::scrapeListingUrl($text)['olx_id'];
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
}
