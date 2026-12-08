<?php

namespace App\Console\Commands;

use App\Enums\HttpMethod;
use App\Enums\WatcherSource;
use App\Models\Listing;
use App\Models\Watcher;
use App\Support\OlxHttpClient;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Nutgram\Laravel\Facades\Telegram;
use SergiX44\Nutgram\Telegram\Types\Input\InputMediaPhoto;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class SyncOlxListings extends Command
{
    protected $signature = 'olx:sync {--watcher= : Sync only a specific watcher ID}';

    protected $description = 'Fetch new OLX listings for all watchers and send Telegram notifications';

    public const string LAST_RUN_CACHE_KEY = 'olx:sync:last_run_at';

    public const string NEXT_RUN_CACHE_KEY = 'olx:sync:next_run_at';

    private const int MIN_INTERVAL_SECONDS = 3600;

    private const int LIMIT = 40;

    private const string GRAPHQL_ENDPOINT = 'https://www.olx.ua/apigateway/graphql';

    private const string AUTORIA_SEARCH_ENDPOINT = 'https://developers.ria.com/auto/search';

    private const string AUTORIA_INFO_ENDPOINT = 'https://developers.ria.com/auto/info';

    private ?OlxHttpClient $olxHttp = null;

    private const string GRAPHQL_QUERY = <<<'GRAPHQL'
query ListingSearchQuery(
  $searchParameters: [SearchParameter!] = []
  $fetchPayAndShip: Boolean = false
) {
  clientCompatibleListings(searchParameters: $searchParameters) {
    __typename
    ... on ListingSuccess {
      __typename
      data {
        _nodeId
        id
        location {
          city { id name normalized_name }
          district { id name }
          region { id name normalized_name }
        }
        created_time
        last_refresh_time
        photos { link height width }
        title
        status
        url
        business
        params {
          key
          name
          type
          value {
            __typename
            ... on GenericParam { key label }
            ... on CheckboxesParam { label checkboxParamKey: key }
            ... on PriceParam {
              value type negotiable label currency
              converted_value converted_currency
            }
          }
        }
        description
        contact { name phone chat }
        promotion { highlighted top_ad urgent }
        protect_phone
        user { id name seller_type }
      }
      metadata {
        total_elements
        search_id
      }
      links {
        next { href }
      }
    }
    ... on ListingError {
      __typename
      error { code title detail status }
    }
  }
}
GRAPHQL;

    public function handle(): int
    {
        if ($this->shouldSkipScheduledRun()) {
            return self::SUCCESS;
        }

        $query = Watcher::active()->with(['filterOptions', 'category', 'city']);

        if ($watcherId = $this->option('watcher')) {
            $query->where('id', $watcherId);
        }

        $watchers = $query->get();

        if ($watchers->isEmpty()) {
            $this->info('No watchers configured.');
            $this->rememberScheduledRun();

            return self::SUCCESS;
        }

        Log::info('olx:sync started', [
            'watcher_count' => $watchers->count(),
            'watcher_ids' => $watchers->pluck('id')->all(),
        ]);

        foreach ($watchers as $watcher) {
            $this->syncWatcher($watcher);
        }

        Log::info('olx:sync finished', ['watcher_count' => $watchers->count()]);
        $this->rememberScheduledRun();

        return self::SUCCESS;
    }

    private function shouldSkipScheduledRun(): bool
    {
        if ($this->option('watcher')) {
            return false;
        }

        $lastRunAt = Cache::get(self::LAST_RUN_CACHE_KEY);

        if ($lastRunAt !== null && (now()->timestamp - (int) $lastRunAt) < self::MIN_INTERVAL_SECONDS) {
            $this->info('Skipped: last olx:sync run was less than 1 hour ago.');

            return true;
        }

        $nextRunAt = Cache::get(self::NEXT_RUN_CACHE_KEY);

        if ($nextRunAt !== null && now()->timestamp < (int) $nextRunAt) {
            $this->info('Skipped: waiting for the next random olx:sync slot.');

            return true;
        }

        return false;
    }

    private function rememberScheduledRun(): void
    {
        if ($this->option('watcher')) {
            return;
        }

        $ranAt = now()->timestamp;

        Cache::forever(self::LAST_RUN_CACHE_KEY, $ranAt);
        Cache::forever(
            self::NEXT_RUN_CACHE_KEY,
            $ranAt + self::MIN_INTERVAL_SECONDS + (random_int(0, 59) * 60),
        );
    }

    private function syncWatcher(Watcher $watcher): void
    {
        $label = "Watcher #{$watcher->id}".($watcher->category ? " – {$watcher->category->name}" : '');
        $this->info("Syncing: {$label}");

        Log::info('Watcher sync started', [
            'watcher_id' => $watcher->id,
            'source' => $watcher->source->value,
            'method' => $watcher->method?->value,
            'last_seen_id' => $watcher->last_seen_id,
            'url' => $watcher->url,
        ]);

        if ($watcher->source === WatcherSource::AutoRia) {
            $this->syncAutoRiaWatcher($watcher);

            return;
        }

        if ($watcher->method === null) {
            Log::warning('Watcher has no fetch method configured', [
                'watcher_id' => $watcher->id,
                'source' => $watcher->source->value,
                'url' => $watcher->url,
            ]);

            return;
        }

        $offers = match ($watcher->method) {
            HttpMethod::Get => $this->fetchViaRest($watcher),
            HttpMethod::GetHtml => $this->fetchViaHtmlLd($watcher),
            HttpMethod::Post => $this->fetchViaGraphql($watcher),
        };

        if ($offers === null) {
            Log::warning('Watcher fetch returned no data', [
                'watcher_id' => $watcher->id,
                'source' => $watcher->source->value,
                'method' => $watcher->method->value,
                'url' => $watcher->url,
            ]);

            return;
        }

        Log::info('Watcher fetch completed', [
            'watcher_id' => $watcher->id,
            'fetched' => count($offers),
            'ids' => array_column($offers, 'id'),
        ]);

        if ($watcher->method === HttpMethod::GetHtml) {
            // OLX mixes promoted/bumped old ads with new ones, so min_id server-side filtering
            // is unreliable. Filter client-side by last_seen_id, using continue (not break)
            // because results are not sorted strictly by ID.
            $newOffers = [];
            $latestId = null;

            foreach ($offers as $offer) {
                $olxId = (int) $offer['id'];

                if ($watcher->last_seen_id && $olxId <= $watcher->last_seen_id) {
                    continue;
                }

                $latestId = max($latestId ?? 0, $olxId);
                $newOffers[] = $offer;
            }

            if ($latestId !== null) {
                $updates = ['last_seen_id' => $latestId];

                if ($watcher->url !== null) {
                    $updates['url'] = $this->updateUrlMinId($watcher->url, $latestId);
                }

                $watcher->update($updates);

                Log::info('Watcher last_seen_id advanced', [
                    'watcher_id' => $watcher->id,
                    'new_last_seen_id' => $latestId,
                    'new_offer_ids' => array_column($newOffers, 'id'),
                ]);
            } else {
                Log::info('Watcher no new offers', [
                    'watcher_id' => $watcher->id,
                    'last_seen_id' => $watcher->last_seen_id,
                    'fetched' => count($offers),
                ]);
            }
        } else {
            $newOffers = [];
            $latestId = null;

            foreach ($offers as $offer) {
                $olxId = (int) $offer['id'];

                if ($watcher->last_seen_id && $olxId <= $watcher->last_seen_id) {
                    break;
                }

                $latestId ??= $olxId;
                $newOffers[] = $offer;
            }

            if ($latestId !== null) {
                $watcher->update(['last_seen_id' => $latestId]);
                Log::info('Watcher last_seen_id advanced', [
                    'watcher_id' => $watcher->id,
                    'previous_last_seen_id' => $watcher->last_seen_id,
                    'new_last_seen_id' => $latestId,
                    'new_offer_ids' => array_column($newOffers, 'id'),
                ]);
            } else {
                Log::info('Watcher no new offers', [
                    'watcher_id' => $watcher->id,
                    'last_seen_id' => $watcher->last_seen_id,
                    'fetched' => count($offers),
                ]);
            }
        }

        $notified = 0;

        foreach ($newOffers as $offer) {
            try {
                $this->sendNotification($watcher, $offer);
                $notified++;
                Log::info('Offer notified', ['watcher_id' => $watcher->id, 'offer_id' => $offer['id']]);
            } catch (\Throwable $e) {
                Log::error('Telegram notification failed', [
                    'watcher_id' => $watcher->id,
                    'offer_id' => $offer['id'],
                    'error' => $e->getMessage(),
                ]);
                $this->warn("  Notification failed for offer #{$offer['id']}: {$e->getMessage()}");
            }

            sleep(1);
        }

        $total = count($newOffers);
        $this->line("  Done. {$notified}/{$total} notified.");

        Log::info('Watcher sync finished', [
            'watcher_id' => $watcher->id,
            'notified' => $notified,
            'total_new' => $total,
        ]);
    }

    private function syncAutoRiaWatcher(Watcher $watcher): void
    {
        $ids = $this->fetchAutoRiaIds($watcher);

        if ($ids === null) {
            Log::warning('Auto.ria fetch returned no data', ['watcher_id' => $watcher->id]);

            return;
        }

        Log::info('Auto.ria IDs fetched', [
            'watcher_id' => $watcher->id,
            'total_ids' => count($ids),
        ]);

        $newIds = [];
        $latestId = null;

        foreach ($ids as $id) {
            $id = (int) $id;

            if ($watcher->last_seen_id && $id <= $watcher->last_seen_id) {
                continue;
            }

            $latestId = max($latestId ?? 0, $id);
            $newIds[] = $id;
        }

        if ($latestId !== null) {
            $watcher->update(['last_seen_id' => $latestId]);

            Log::info('Auto.ria watcher last_seen_id advanced', [
                'watcher_id' => $watcher->id,
                'new_last_seen_id' => $latestId,
                'new_ids' => $newIds,
            ]);
        } else {
            Log::info('Auto.ria watcher no new listings', [
                'watcher_id' => $watcher->id,
                'last_seen_id' => $watcher->last_seen_id,
            ]);
        }

        $notified = 0;

        foreach ($newIds as $riaId) {
            $info = $this->fetchAutoRiaInfo($riaId);

            if ($info === null) {
                Log::warning('Auto.ria info fetch failed', ['watcher_id' => $watcher->id, 'ria_id' => $riaId]);
                sleep(1);

                continue;
            }

            try {
                $this->sendAutoRiaNotification($watcher, $riaId, $info);
                $notified++;
                Log::info('Auto.ria offer notified', ['watcher_id' => $watcher->id, 'ria_id' => $riaId]);
            } catch (\Throwable $e) {
                Log::error('Auto.ria Telegram notification failed', [
                    'watcher_id' => $watcher->id,
                    'ria_id' => $riaId,
                    'error' => $e->getMessage(),
                ]);
                $this->warn("  Notification failed for ria #{$riaId}: {$e->getMessage()}");
            }

            sleep(1);
        }

        $total = count($newIds);
        $this->line("  Done. {$notified}/{$total} notified.");

        Log::info('Auto.ria watcher sync finished', [
            'watcher_id' => $watcher->id,
            'notified' => $notified,
            'total_new' => $total,
        ]);
    }

    /** @return int[]|null */
    private function fetchAutoRiaIds(Watcher $watcher): ?array
    {
        $apiKey = config('services.autoria.key');

        if (! $apiKey) {
            Log::error('AUTORIA_API_KEY is not configured');
            $this->error('  AUTORIA_API_KEY is not configured');

            return null;
        }

        if ($watcher->url === null) {
            $this->warn('  No URL configured for auto.ria watcher, skipping.');

            return null;
        }

        $separator = str_contains($watcher->url, '?') ? '&' : '?';
        $url = $watcher->url.$separator.http_build_query([
            'api_key' => $apiKey,
            'countpage' => 100,
            'page' => 0,
            'order_by' => 7,
        ]);

        $response = $this->fetchAutoRiaWithRetry($url);

        if ($response === null) {
            return null;
        }

        return array_map('intval', $response->json('result.search_result.ids', []));
    }

    /** @return array<string, mixed>|null */
    private function fetchAutoRiaInfo(int $riaId): ?array
    {
        $apiKey = config('services.autoria.key');

        $response = $this->fetchAutoRiaWithRetry(self::AUTORIA_INFO_ENDPOINT.'?'.http_build_query([
            'api_key' => $apiKey,
            'auto_id' => $riaId,
            'lang_id' => 4,
        ]));

        if ($response === null) {
            return null;
        }

        $data = $response->json();

        if (! is_array($data) || isset($data['error'])) {
            return null;
        }

        return $data;
    }

    private function fetchAutoRiaWithRetry(string $url, int $maxRetries = 3): ?Response
    {
        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $response = Http::get($url);

            if ($response->successful()) {
                return $response;
            }

            $apiError = $response->json('error') ?? $response->body();
            $status = $response->status();

            if ($status === SymfonyResponse::HTTP_TOO_MANY_REQUESTS) {
                $wait = $attempt * 10;
                Log::warning('Auto.ria rate limit hit, retrying', [
                    'attempt' => $attempt,
                    'wait_seconds' => $wait,
                    'message' => $apiError,
                ]);
                $this->warn("  Auto.ria rate limit (attempt {$attempt}/{$maxRetries}): {$apiError}");
                $this->warn("  Waiting {$wait}s…");
                sleep($wait);

                continue;
            }

            Log::error('Auto.ria API error', ['status' => $status, 'message' => $apiError]);
            $this->error("  Auto.ria API error {$status}: {$apiError}");

            return null;
        }

        $this->error("  Auto.ria rate limit persists after {$maxRetries} retries. Skipping.");

        return null;
    }

    /** @param array<string, mixed> $info */
    private function sendAutoRiaNotification(Watcher $watcher, int $riaId, array $info): void
    {
        $autoData = $info['autoData'] ?? [];

        $title = trim(($info['markName'] ?? '').' '.($info['modelName'] ?? ''));

        if ($autoData['year'] ?? null) {
            $title = "{$autoData['year']} {$title}";
        }

        $priceUsd = isset($info['USD']) ? (int) $info['USD'] : null;
        // raceInt is in thousands km; fall back to parsing the formatted string
        $mileageThousands = $autoData['raceInt'] ?? null;
        $mileage = $mileageThousands !== null
            ? number_format((int) $mileageThousands * 1000, 0, '.', ' ').' км'
            : (isset($autoData['race']) ? $autoData['race'] : null);
        $fuel = $autoData['fuelName'] ?? null;
        $gearbox = $autoData['gearboxName'] ?? null;
        $city = $info['locationCityName'] ?? ($info['stateData']['name'] ?? null);
        $addDate = $info['addDate'] ?? null;

        $rawLink = $info['linkToView'] ?? null;
        $url = $rawLink
            ? (str_starts_with($rawLink, 'http') ? $rawLink : 'https://auto.ria.com'.$rawLink)
            : "https://auto.ria.com/uk/auto_{$riaId}.html";

        $images = $this->extractAutoRiaImages($info['photoData'] ?? []);

        Cache::put("autoria_offer_{$riaId}", [
            'info' => $info,
            'watcher_id' => $watcher->id,
            'telegram_chat_id' => $watcher->telegram_chat_id,
            'title' => $title,
            'price_usd' => $priceUsd,
            'images' => $images,
        ], now()->addDays(7));

        $caption = implode("\n", array_filter([
            "🚗 <b>{$title}</b>",
            $priceUsd ? '💰 '.number_format($priceUsd, 0, '.', ' ').' $' : null,
            $mileage ? "🛣 {$mileage}" : null,
            ($fuel || $gearbox) ? '⛽ '.implode(' | ', array_filter([$fuel, $gearbox])) : null,
            $city ? "📍👁 {$city}" : null,
            $addDate ? "📅 Додано: {$addDate}" : null,
            "🔗 {$url}",
            "📍👁 Watcher #{$watcher->id}",
        ]));

        $replyMarkup = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('💾 Зберегти на потім', callback_data: "save_ria_{$riaId}"),
        );

        if (count($images) > 1) {
            $media = array_map(
                fn (string $imgUrl) => InputMediaPhoto::make(media: $imgUrl),
                array_slice($images, 0, 10),
            );

            $this->sendWithRetry(fn () => Telegram::sendMediaGroup(
                media: $media,
                chat_id: $watcher->telegram_chat_id,
            ));

            $this->sendWithRetry(fn () => Telegram::sendMessage(
                text: $caption,
                parse_mode: 'HTML',
                reply_markup: $replyMarkup,
                chat_id: $watcher->telegram_chat_id,
            ));
        } elseif ($images !== []) {
            $this->sendWithRetry(fn () => Telegram::sendPhoto(
                photo: $images[0],
                caption: $caption,
                parse_mode: 'HTML',
                reply_markup: $replyMarkup,
                chat_id: $watcher->telegram_chat_id,
            ));
        } else {
            $this->sendWithRetry(fn () => Telegram::sendMessage(
                text: $caption,
                parse_mode: 'HTML',
                reply_markup: $replyMarkup,
                chat_id: $watcher->telegram_chat_id,
            ));
        }
    }

    /**
     * Build full photo URLs from photoData.all IDs using seoLinkM as the URL template.
     * Pattern: https://cdn2.riastatic.com/photosnew/auto/photo/bmw_i3__594836112m.jpg
     *
     * @param  array<string, mixed>  $photoData
     * @return string[]
     */
    private function extractAutoRiaImages(array $photoData): array
    {
        $template = $photoData['seoLinkM'] ?? $photoData['seoLinkF'] ?? null;
        $ids = $photoData['all'] ?? [];

        if ($template === null || $ids === []) {
            return array_filter([$template]);
        }

        // Extract URL prefix and suffix around the first photo ID
        if (! preg_match('/^(.*?)(\d+)(m\.jpg)$/', $template, $m)) {
            return [$template];
        }

        [$base, $suffix] = [$m[1], $m[3]];

        return array_values(array_map(
            fn (int|string $id) => $base.$id.$suffix,
            $ids,
        ));
    }

    /** @return array<int, array<string, mixed>>|null */
    private function fetchViaRest(Watcher $watcher): ?array
    {
        $baseUrl = $watcher->final_url;

        if ($baseUrl === null) {
            $this->warn('  No URL configured, skipping.');

            return null;
        }

        $separator = str_contains($baseUrl, '?') ? '&' : '?';
        $url = $baseUrl.$separator.http_build_query(['offset' => 0, 'limit' => self::LIMIT]);

        $response = $this->olxHttp()->get(
            url: $url,
            context: 'json',
            watcherId: $watcher->id,
            logKey: 'OLX REST API error',
        );

        if (! $response->successful()) {
            $this->error("  REST API error {$response->status()}");

            return null;
        }

        return $response->json('data', []);
    }

    /** @return array<int, array<string, mixed>>|null */
    private function fetchViaGraphql(Watcher $watcher): ?array
    {
        $response = $this->olxHttp()->post(
            url: self::GRAPHQL_ENDPOINT,
            payload: [
                'query' => self::GRAPHQL_QUERY,
                'variables' => [
                    'searchParameters' => $watcher->buildSearchParameters(offset: 0, limit: self::LIMIT),
                    'fetchPayAndShip' => false,
                ],
            ],
            context: 'graphql',
            watcherId: $watcher->id,
            logKey: 'OLX GraphQL HTTP error',
        );

        if (! $response->successful()) {
            $this->error("  GraphQL HTTP error {$response->status()}");

            return null;
        }

        $result = $response->json('data.clientCompatibleListings');

        if (($result['__typename'] ?? null) === 'ListingError') {
            $error = $result['error'] ?? [];
            Log::error('OLX GraphQL listing error', ['watcher' => $watcher->id, 'error' => $error]);
            $this->error("  GraphQL error [{$error['code']}]: {$error['title']}");

            return null;
        }

        return $result['data'] ?? [];
    }

    /** @return array<int, array<string, mixed>>|null */
    private function fetchViaHtmlLd(Watcher $watcher): ?array
    {
        if ($watcher->url === null) {
            $this->warn('  No URL configured, skipping.');

            return null;
        }

        $response = $this->olxHttp()->get(
            url: $watcher->url,
            context: 'html',
            watcherId: $watcher->id,
            logKey: 'OLX HTML fetch error',
        );

        if (! $response->successful()) {
            $this->error("  HTML fetch error {$response->status()}");

            return null;
        }

        $html = $response->body();

        // Primary: window.__PRERENDERED_STATE__ – real integer IDs + full data
        $ads = $this->parsePrerenderedAds($html);
        if ($ads !== null) {
            return $ads;
        }

        // Fallback: LD+JSON Product schema
        preg_match_all(
            '/<script[^>]+type="application\/ld\+json"[^>]*>(.*?)<\/script>/s',
            $html,
            $matches,
        );

        foreach ($matches[1] as $jsonStr) {
            $data = json_decode($jsonStr, true);

            if (json_last_error() !== JSON_ERROR_NONE || ($data['@type'] ?? null) !== 'Product') {
                continue;
            }

            $ldOffers = $data['offers']['offers'] ?? [];

            if ($ldOffers === []) {
                continue;
            }

            return array_values(array_map(fn (array $offer): array => [
                'id' => $this->decodeOlxIdFromUrl($offer['url'] ?? ''),
                'title' => $offer['name'] ?? '',
                'url' => $offer['url'] ?? '',
                'price_valid_until' => $offer['priceValidUntil'] ?? null,
                'address' => $offer['address'] ?? null,
                'areaServed' => $offer['areaServed'] ?? null,
                'params' => [
                    ['key' => 'price', 'value' => ['value' => $offer['price'] ?? 0]],
                ],
                'photos' => array_map(
                    fn (string $img) => ['link' => $img],
                    $offer['image'] ?? [],
                ),
            ], $ldOffers));
        }

        $this->warn('  No usable data found in HTML response.');

        return null;
    }

    /** @return array<int, array<string, mixed>>|null */
    private function parsePrerenderedAds(string $html): ?array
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
        $ads = $data['listing']['listing']['ads'] ?? null;

        if (! is_array($ads)) {
            return null;
        }

        if ($ads === []) {
            return [];
        }

        return array_values(array_map(fn (array $ad): array => [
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
            'params' => $this->buildParamsFromPrerenderedAd($ad),
            'photos' => array_map(
                fn (string $url) => ['link' => $url],
                $ad['photos'] ?? [],
            ),
        ], $ads));
    }

    /** @param  array<string, mixed>  $ad
     * @return array<int, array<string, mixed>>
     */
    private function buildParamsFromPrerenderedAd(array $ad): array
    {
        $params = [];

        if (isset($ad['price']['regularPrice']['value'])) {
            $params[] = [
                'key' => 'price',
                'value' => ['value' => $ad['price']['regularPrice']['value']],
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

    private function decodeOlxIdFromUrl(string $url): int
    {
        if (! preg_match('/ID([A-Za-z0-9]+)\.html$/', $url, $m)) {
            return 0;
        }

        $chars = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $result = 0;

        foreach (str_split($m[1]) as $char) {
            $pos = strpos($chars, $char);
            if ($pos === false) {
                return 0;
            }
            $result = $result * 62 + $pos;
        }

        return $result;
    }

    private function updateUrlMinId(string $url, int $minId): string
    {
        if (str_contains($url, 'min_id=')) {
            return (string) preg_replace('/min_id=\d+/', "min_id={$minId}", $url);
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator."min_id={$minId}";
    }

    /** @return string Currency symbol for the watcher's URL (UAH → грн, USD → $, EUR → €). */
    private function currencySymbol(Watcher $watcher): string
    {
        $url = $watcher->url ?? '';

        if (preg_match('/[?&]currency=([^&]+)/i', $url, $m)) {
            return match (strtoupper((string) $m[1])) {
                'UAH' => 'грн',
                'USD' => '$',
                'EUR' => '€',
                default => $m[1],
            };
        }

        return 'грн';
    }

    /** @param array<string, mixed> $offer
     * @throws \Throwable
     */
    private function sendNotification(Watcher $watcher, array $offer): void
    {
        $price = Listing::extractPrice($offer);
        $rooms = Listing::extractRooms($offer);
        $totalArea = Listing::extractTotalArea($offer);
        $images = Listing::extractImages($offer);

        Cache::put("olx_offer_{$offer['id']}", [
            'offer' => $offer,
            'watcher_id' => $watcher->id,
            'category_id' => $watcher->category_id,
            'telegram_chat_id' => $watcher->telegram_chat_id,
            'price' => $price,
            'images' => $images,
        ], now()->addDays(7));

        $validUntilRaw = $offer['price_valid_until'] ?? null;
        $validUntil = $this->formatOfferDate($validUntilRaw);

        $createdAtRaw = $offer['created_time'] ?? null;
        if ($createdAtRaw === null && $validUntilRaw !== null) {
            try {
                $createdAtRaw = Carbon::parse((string) $validUntilRaw)->subDays(30);
            } catch (\Throwable) {
            }
        }
        $createdAt = $this->formatOfferDate($createdAtRaw);
        $refreshedAt = $this->formatOfferDate($offer['last_refresh_time'] ?? null);

        $watcher->loadMissing('category');

        $category = $watcher->category;
        $showLocation = $category === null || $category->show_location;
        $showRooms = $category === null || $category->show_rooms;
        $showSquareMeters = $category === null || $category->show_square_meters;
        $showSaleDate = $category === null || $category->show_sale_date;

        // Debug: log raw offer location input so a missing ad location can be traced
        // and the extraction logic improved for that offer's data shape.
        Log::debug('OLX offer location input', [
            'watcher_id' => $watcher->id,
            'offer_id' => $offer['id'] ?? null,
            'location' => $offer['location'] ?? null,
            'city' => $offer['city'] ?? null,
            'locationCityName' => $offer['locationCityName'] ?? null,
            'areaServed' => $offer['areaServed'] ?? null,
            'address' => $offer['address'] ?? null,
            'watcher_city' => $watcher->city?->name,
        ]);

        $locationLines = [];
        if ($showLocation) {
            // Source 1 — real location from the OLX ad/offer itself.
            $adLocation = Listing::extractLocation($offer);
            if ($adLocation !== null) {
                $locationLines[] = "🏘 {$adLocation}";
            }

            // Source 2 — watcher-configured city.
            $watcherCity = $watcher->city?->name;
            if ($watcherCity !== null && $watcherCity !== $adLocation) {
                $locationLines[] = "🔎 {$watcherCity}";
            }

            if ($locationLines === []) {
                $locationLine = '🔎 нерозпінані';
            } else {
                $locationLine = implode("\n", $locationLines);
            }
        } else {
            $locationLine = '';
        }

        $currencySymbol = $this->currencySymbol($watcher);

        $caption = implode("\n", array_filter([
            "🆕 <b>{$offer['title']}</b>",
            $price ? '💵 '.number_format($price, 0, '.', ' ').$currencySymbol : null,
            $showRooms && $rooms ? "🚪 Кімнат: {$rooms}" : null,
            $showSquareMeters && $totalArea ? "📏 Площа: {$totalArea}" : null,
            $locationLine,
            $createdAt ? "🗓 Опубліковано: {$createdAt}" : null,
            $refreshedAt && $refreshedAt !== $createdAt ? "🔁 Оновлено: {$refreshedAt}" : null,
            $showSaleDate && $validUntil ? "⌛ Активно до: {$validUntil}" : null,
            "🔗 {$offer['url']}",
            "📡 Watcher #{$watcher->id}",
        ]));

        $replyMarkup = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('💾 Зберегти на потім', callback_data: "save_{$offer['id']}"),
        );

        if (count($images) > 1) {
            $media = array_map(
                fn (string $url) => InputMediaPhoto::make(media: $url),
                array_slice($images, 0, 10),
            );

            $this->sendWithRetry(fn () => Telegram::sendMediaGroup(
                media: $media,
                chat_id: $watcher->telegram_chat_id,
            ));

            $this->sendWithRetry(fn () => Telegram::sendMessage(
                text: $caption,
                parse_mode: 'HTML',
                reply_markup: $replyMarkup,
                chat_id: $watcher->telegram_chat_id,
            ));
        } elseif ($images !== []) {
            $this->sendWithRetry(fn () => Telegram::sendPhoto(
                photo: $images[0],
                caption: $caption,
                parse_mode: 'HTML',
                reply_markup: $replyMarkup,
                chat_id: $watcher->telegram_chat_id,
            ));
        } else {
            $this->sendWithRetry(fn () => Telegram::sendMessage(
                text: $caption,
                parse_mode: 'HTML',
                reply_markup: $replyMarkup,
                chat_id: $watcher->telegram_chat_id,
            ));
        }
    }

    private function sendWithRetry(callable $send, int $maxRetries = 3): void
    {
        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            try {
                $send();

                return;
            } catch (\Throwable $e) {
                if ($attempt === $maxRetries) {
                    throw $e;
                }

                if (preg_match('/retry after (\d+)/i', $e->getMessage(), $m)) {
                    $wait = (int) $m[1] + 1;
                    $this->line("    Rate limited, retrying in {$wait}s…");
                    sleep($wait);
                } elseif (str_contains($e->getMessage(), 'timed out') || str_contains($e->getMessage(), 'cURL error 28')) {
                    $this->line('    Request timed out, retrying…');
                    sleep(3);
                } else {
                    throw $e;
                }
            }
        }
    }

    private function olxHttp(): OlxHttpClient
    {
        return $this->olxHttp ??= new OlxHttpClient;
    }

    private function formatOfferDate(mixed $date): ?string
    {
        if ($date === null) {
            return null;
        }

        try {
            if ($date instanceof Carbon) {
                return $date->format('d.m.Y H:i');
            }

            $carbon = is_numeric($date)
                ? Carbon::createFromTimestamp((int) $date)
                : Carbon::parse((string) $date);

            return $carbon->format('d.m.Y H:i');
        } catch (\Throwable) {
            return null;
        }
    }
}
