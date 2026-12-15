<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OlxProxyPool
{
    private const string SOURCE_URL = 'https://cdn.jsdelivr.net/gh/proxyscrape/free-proxy-list@main/proxies/protocols/https/data.txt';

    private const int REFRESH_INTERVAL_SECONDS = 86400;

    private const string VALIDATION_URL = 'https://www.olx.ua/uk/nedvizhimost/';

    private const int VALIDATION_TIMEOUT_SECONDS = 5;

    private const int VALIDATION_CONNECT_TIMEOUT_SECONDS = 3;

    private const int VALIDATION_CONCURRENCY = 25;

    private const int MAX_CANDIDATES = 150;

    private const int MAX_VALID = 30;

    /** @var list<string>|null */
    private ?array $proxies = null;

    private int $position = 0;

    public function __construct(
        private ?string $path = null,
        private string $sourceUrl = self::SOURCE_URL,
        private int $maxCandidates = self::MAX_CANDIDATES,
        private int $maxValid = self::MAX_VALID,
        private int $validationConcurrency = self::VALIDATION_CONCURRENCY,
    ) {
        $this->path ??= storage_path('app/private/olx-proxies.txt');
    }

    public function next(): ?string
    {
        $proxies = $this->all();

        if ($proxies === []) {
            return null;
        }

        $proxy = $proxies[$this->position % count($proxies)];
        $this->position++;

        return $proxy;
    }

    /** @return list<string> */
    public function all(): array
    {
        if ($this->proxies !== null) {
            return $this->proxies;
        }

        if (! is_file($this->path)) {
            return $this->proxies = [];
        }

        $lines = file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return $this->proxies = $this->parse($lines === false ? [] : $lines);
    }

    /**
     * Drop a proxy that failed so later attempts rotate to another one or go direct.
     */
    public function forget(string $proxy): void
    {
        $remaining = array_values(array_filter(
            $this->all(),
            fn (string $candidate): bool => $candidate !== $proxy,
        ));

        if (count($remaining) === count($this->all())) {
            return;
        }

        $this->proxies = $remaining;

        if (is_file($this->path)) {
            file_put_contents($this->path, $remaining === [] ? '' : implode(PHP_EOL, $remaining).PHP_EOL);
        }
    }

    public function refresh(): int
    {
        try {
            $response = Http::timeout(20)
                ->connectTimeout(5)
                ->get($this->sourceUrl);

            if (! $response->successful()) {
                Log::warning('OLX proxy list download returned an unsuccessful response', [
                    'url' => $this->sourceUrl,
                    'status' => $response->status(),
                ]);

                return 0;
            }

            $proxies = $this->validate($this->candidates($this->parse(preg_split('/\R/', $response->body()) ?: [])));
        } catch (ConnectionException|RequestException $exception) {
            Log::warning('Failed to refresh OLX proxy list', [
                'url' => $this->sourceUrl,
                'error' => $exception->getMessage(),
            ]);

            return 0;
        }

        if ($proxies === []) {
            return 0;
        }

        $directory = dirname($this->path);
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $temporaryPath = $this->path.'.tmp';
        file_put_contents($temporaryPath, implode(PHP_EOL, $proxies).PHP_EOL);
        rename($temporaryPath, $this->path);

        $this->proxies = $proxies;
        $this->position = 0;

        return count($proxies);
    }

    /**
     * @param  list<string>  $proxies
     * @return list<string>
     */
    private function candidates(array $proxies): array
    {
        if ($proxies === []) {
            return [];
        }

        shuffle($proxies);

        return array_values(array_slice($proxies, 0, $this->maxCandidates));
    }

    /**
     * @param  list<string>  $proxies
     * @return list<string>
     */
    private function validate(array $proxies): array
    {
        if ($proxies === []) {
            return [];
        }

        $valid = [];

        foreach (array_chunk($proxies, $this->validationConcurrency) as $chunk) {
            $responses = Http::pool(function (Pool $pool) use ($chunk): array {
                return array_map(
                    fn (string $proxy) => $pool
                        ->as($proxy)
                        ->timeout(self::VALIDATION_TIMEOUT_SECONDS)
                        ->connectTimeout(self::VALIDATION_CONNECT_TIMEOUT_SECONDS)
                        ->withOptions([
                            'proxy' => $proxy,
                            'verify' => $this->proxyVerify(),
                        ])
                        ->get(self::VALIDATION_URL),
                    $chunk,
                );
            }, $this->validationConcurrency);

            foreach ($chunk as $proxy) {
                if (($responses[$proxy] ?? null) instanceof Response && $responses[$proxy]->successful()) {
                    $valid[] = $proxy;

                    if (count($valid) >= $this->maxValid) {
                        return $valid;
                    }
                }
            }
        }

        return $valid;
    }

    public function refreshIfStale(): int
    {
        // An emptied list (all dead proxies forgotten) must refresh even if the
        // file mtime is recent — otherwise OLX requests stay on direct IP.
        if ($this->all() === []) {
            $this->proxies = null;

            return $this->refresh();
        }

        $lastModified = is_file($this->path) ? filemtime($this->path) : false;

        if ($lastModified !== false && $lastModified >= now()->subSeconds(self::REFRESH_INTERVAL_SECONDS)->getTimestamp()) {
            return 0;
        }

        return $this->refresh();
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function parse(array $lines): array
    {
        return array_values(array_unique(array_filter(
            array_map('trim', $lines),
            fn (string $proxy): bool => $this->isValid($proxy),
        )));
    }

    private function isValid(string $proxy): bool
    {
        $parts = parse_url($proxy);

        return $parts !== false
            && in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            && isset($parts['host'], $parts['port']);
    }

    private function proxyVerify(): bool
    {
        return (bool) config('services.olx.proxy_verify', true);
    }
}
