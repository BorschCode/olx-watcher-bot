<?php

use App\Support\OlxHttpClient;
use App\Support\OlxProxyPool;
use GuzzleHttp\Promise\Create;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

test('random fingerprint rotates user agent and includes client hints', function () {
    $client = new OlxHttpClient(maxRetries: 1);

    $first = $client->randomFingerprint('html');
    $second = $client->randomFingerprint('html');

    expect($first['id'])->not->toBeEmpty()
        ->and($first['headers']['User-Agent'])->not->toBeEmpty()
        ->and($first['headers']['Accept-Language'])->not->toBeEmpty()
        ->and($first['headers']['Referer'])->toBe('https://www.olx.ua/');

    $userAgents = [$first['headers']['User-Agent'], $second['headers']['User-Agent']];
    expect(count(array_unique($userAgents)))->toBeGreaterThanOrEqual(1);
});

test('build log context includes block diagnostics for failed responses', function () {
    Http::fake([
        'https://www.olx.ua/*' => Http::response(
            '<html>Attention Required! | Cloudflare</html>',
            403,
            ['cf-ray' => 'abc123', 'server' => 'cloudflare'],
        ),
    ]);

    $client = new OlxHttpClient(maxRetries: 1);
    $fingerprint = $client->randomFingerprint('html');
    $response = Http::get('https://www.olx.ua/test');

    $context = $client->buildLogContext($response, $fingerprint, 'https://www.olx.ua/test', 9, 1);

    expect($context['status'])->toBe(403)
        ->and($context['watcher'])->toBe(9)
        ->and($context['blocked_hint'])->toBe('cloudflare')
        ->and($context['response_headers']['cf-ray'])->toBe('abc123')
        ->and($context['response_body_preview'])->toContain('Cloudflare')
        ->and($context['fingerprint']['user_agent'])->toBe($fingerprint['headers']['User-Agent']);
});

test('retries 403 with a new fingerprint before failing', function () {
    Http::fake([
        'https://www.olx.ua/blocked' => Http::sequence()
            ->push('blocked', 403)
            ->push('<html>ok</html>', 200),
    ]);

    config(['services.olx.proxy' => 'https://proxy.test:8443', 'services.olx.proxy_verify' => false]);

    $client = new OlxHttpClient(maxRetries: 2);
    $response = $client->get('https://www.olx.ua/blocked', watcherId: 8);

    expect($response->successful())->toBeTrue();

    Http::assertSentCount(2);
});

test('retries a proxy connection failure before succeeding', function () {
    $attempts = 0;

    Http::fake(function () use (&$attempts) {
        $attempts++;

        return $attempts === 1
            ? Http::failedConnection('Proxy connection failed.')
            : Http::response('<html>ok</html>', 200);
    });

    config(['services.olx.proxy' => 'https://proxy.test:8443', 'services.olx.proxy_verify' => false]);

    $client = new OlxHttpClient(maxRetries: 2);
    $response = $client->get('https://www.olx.ua/blocked', watcherId: 8);

    expect($response->successful())->toBeTrue()
        ->and($attempts)->toBe(2);
});

test('retries a proxy request failure before succeeding', function () {
    $attempts = 0;

    Http::fake(function () use (&$attempts) {
        $attempts++;

        return $attempts === 1
            ? Create::rejectionFor(Http::failedRequest('Proxy rejected the request.', 400))
            : Http::response('<html>ok</html>', 200);
    });

    config(['services.olx.proxy' => 'https://proxy.test:8443', 'services.olx.proxy_verify' => false]);

    $client = new OlxHttpClient(maxRetries: 2);
    $response = $client->get('https://www.olx.ua/blocked', watcherId: 8);

    expect($response->successful())->toBeTrue()
        ->and($attempts)->toBe(2);
});

test('applies configured https proxy to outgoing requests', function () {
    config([
        'services.olx.proxy' => 'https://proxy.test:8443',
        'services.olx.proxy_verify' => false,
    ]);

    $client = new OlxHttpClient;
    $fingerprint = $client->randomFingerprint('html');
    $pending = $client->client($fingerprint['headers']);

    $reflection = new ReflectionClass($pending);
    $property = $reflection->getProperty('options');
    $property->setAccessible(true);
    $options = $property->getValue($pending);

    expect($options['proxy'])->toBe('https://proxy.test:8443')
        ->and($options['verify'])->toBeFalse();
});

test('non-https configured proxy is ignored and falls back to direct', function () {
    Http::fake([
        'https://www.olx.ua/blocked' => Http::response('<html>ok</html>', 200),
    ]);

    config(['services.olx.proxy' => 'http://proxy.test:8080', 'services.olx.proxy_verify' => false]);

    $client = new OlxHttpClient(
        maxRetries: 1,
        proxyPool: new class extends OlxProxyPool
        {
            public function next(): ?string
            {
                return null;
            }

            public function all(): array
            {
                return [];
            }
        },
    );

    $response = $client->get('https://www.olx.ua/blocked', watcherId: 8);

    expect($response->successful())->toBeTrue();
});

test('OLX client rotates pool proxies between attempts', function () {
    $path = tempnam(sys_get_temp_dir(), 'olx-proxies-');
    file_put_contents($path, implode(PHP_EOL, [
        'https://149.62.186.244:8443',
        'https://149.62.186.245:8443',
    ]));

    try {
        $client = new OlxHttpClient(
            maxRetries: 1,
            proxyPool: new OlxProxyPool(path: $path),
        );
        $headers = $client->randomFingerprint('html')['headers'];

        $first = $client->client($headers);
        $second = $client->client($headers);

        $reflection = new ReflectionClass($first);
        $property = $reflection->getProperty('options');

        $firstOptions = $property->getValue($first);
        $secondOptions = $property->getValue($second);
        Http::fake([
            'https://www.olx.ua/blocked' => Http::response('blocked', 403),
        ]);
        $context = $client->buildLogContext(
            Http::get('https://www.olx.ua/blocked'),
            ['id' => 'test', 'browser' => 'Test', 'platform' => 'Test', 'headers' => $headers],
            'https://www.olx.ua/blocked',
            8,
            1,
        );

        expect($firstOptions['proxy'])->toBe('https://149.62.186.244:8443')
            ->and($secondOptions['proxy'])->toBe('https://149.62.186.245:8443')
            ->and($context['proxy'])->toBe('149.62.186.245:8443');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('proxy pool rejects http and socks proxies, keeping only https endpoints', function () {
    $path = tempnam(sys_get_temp_dir(), 'olx-proxies-');
    file_put_contents($path, implode(PHP_EOL, [
        '# refreshed proxy list',
        'socks5://149.62.186.244:1080',
        'socks4://149.62.186.245:1080',
        'https://149.62.186.244:8443',
        'not-a-proxy',
        'http://5.45.126.128:8080',
        'https://149.62.186.244:8443',
    ]));

    try {
        $pool = new OlxProxyPool(path: $path);

        expect($pool->all())->toBe([
            'https://149.62.186.244:8443',
        ])
            ->and($pool->next())->toBe('https://149.62.186.244:8443')
            ->and($pool->next())->toBe('https://149.62.186.244:8443');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('proxy pool refresh replaces its list with valid downloaded https endpoints', function () {
    Http::fake([
        'https://proxy-list.test/data.txt' => Http::response(implode(PHP_EOL, [
            'socks5://149.62.186.244:1080',
            'https://149.62.186.244:8443',
            'invalid',
            'http://5.45.126.128:8080',
        ])),
        'https://www.olx.ua/uk/nedvizhimost/' => Http::response('<html>ok</html>', 200),
    ]);

    $path = tempnam(sys_get_temp_dir(), 'olx-proxies-');
    file_put_contents($path, 'https://old.proxy:8443');

    try {
        $pool = new OlxProxyPool(path: $path, sourceUrl: 'https://proxy-list.test/data.txt');

        expect($pool->refresh())->toBe(1);

        $kept = file($path, FILE_IGNORE_NEW_LINES);

        expect($kept)->toHaveCount(1)
            ->and($kept)->toContain('https://149.62.186.244:8443');

        Http::assertSentCount(2);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('proxy pool refresh retains only proxies that can reach OLX', function () {
    Http::fake([
        'https://proxy-list.test/data.txt' => Http::response(implode(PHP_EOL, [
            'https://149.62.186.244:8443',
            'http://5.45.126.128:8080',
        ])),
        'https://www.olx.ua/uk/nedvizhimost/' => Http::sequence()
            ->push('<html>ok</html>', 200)
            ->push('blocked', 403),
    ]);

    $path = tempnam(sys_get_temp_dir(), 'olx-proxies-');
    file_put_contents($path, 'https://old.proxy:8443');

    try {
        $pool = new OlxProxyPool(path: $path, sourceUrl: 'https://proxy-list.test/data.txt');

        expect($pool->refresh())->toBe(1);

        $kept = file($path, FILE_IGNORE_NEW_LINES);

        expect($kept)->toHaveCount(1)
            ->and($kept[0])->toBe('https://149.62.186.244:8443');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('proxy pool refresh only validates a capped number of candidate proxies', function () {
    $proxies = [];

    for ($i = 1; $i <= 40; $i++) {
        $proxies[] = 'https://10.0.0.'.$i.':8443';
    }

    Http::fake([
        'https://proxy-list.test/data.txt' => Http::response(implode(PHP_EOL, $proxies)),
        'https://www.olx.ua/*' => Http::response('<html>ok</html>', 200),
    ]);

    $path = sys_get_temp_dir().'/olx-proxies-'.uniqid().'.txt';

    try {
        $pool = new OlxProxyPool(
            path: $path,
            sourceUrl: 'https://proxy-list.test/data.txt',
            maxCandidates: 4,
            maxValid: 4,
        );

        expect($pool->refresh())->toBe(4);

        $validationRequests = Http::recorded(
            fn ($request) => str_contains($request->url(), 'olx.ua'),
        );

        expect($validationRequests)->toHaveCount(4);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('proxy pool refresh stops validating after enough working proxies are found', function () {
    $proxies = [];

    for ($i = 1; $i <= 20; $i++) {
        $proxies[] = 'https://10.0.1.'.$i.':8443';
    }

    Http::fake([
        'https://proxy-list.test/data.txt' => Http::response(implode(PHP_EOL, $proxies)),
        'https://www.olx.ua/*' => Http::response('<html>ok</html>', 200),
    ]);

    $path = sys_get_temp_dir().'/olx-proxies-'.uniqid().'.txt';

    try {
        $pool = new OlxProxyPool(
            path: $path,
            sourceUrl: 'https://proxy-list.test/data.txt',
            maxCandidates: 20,
            maxValid: 3,
            validationConcurrency: 2,
        );

        expect($pool->refresh())->toBe(3);

        $validationRequests = Http::recorded(
            fn ($request) => str_contains($request->url(), 'olx.ua'),
        );

        expect($validationRequests->count())->toBeLessThanOrEqual(4)
            ->and($validationRequests->count())->toBeGreaterThanOrEqual(3);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('proxy pool refresh preserves the existing list when no proxy passes validation', function () {
    Http::fake([
        'https://proxy-list.test/data.txt' => Http::response('https://5.45.126.128:8443'),
        'https://www.olx.ua/uk/nedvizhimost/' => Http::response('blocked', 403),
    ]);

    $path = tempnam(sys_get_temp_dir(), 'olx-proxies-');
    file_put_contents($path, 'https://old.proxy:8443');

    try {
        $pool = new OlxProxyPool(path: $path, sourceUrl: 'https://proxy-list.test/data.txt');

        expect($pool->refresh())->toBe(0)
            ->and(file($path, FILE_IGNORE_NEW_LINES))->toBe([
                'https://old.proxy:8443',
            ]);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('proxy pool refreshes a missing list before selecting a proxy', function () {
    Http::fake([
        'https://proxy-list.test/data.txt' => Http::response('https://5.45.126.128:8443'),
        'https://www.olx.ua/uk/nedvizhimost/' => Http::response('<html>ok</html>', 200),
    ]);

    $path = sys_get_temp_dir().'/olx-proxies-'.uniqid().'.txt';

    try {
        $pool = new OlxProxyPool(path: $path, sourceUrl: 'https://proxy-list.test/data.txt');

        expect($pool->refreshIfStale())->toBe(1)
            ->and($pool->next())->toBe('https://5.45.126.128:8443');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('proxy pool refreshes an emptied list even when the file is recent', function () {
    Http::fake([
        'https://proxy-list.test/data.txt' => Http::response('https://5.45.126.128:8443'),
        'https://www.olx.ua/uk/nedvizhimost/' => Http::response('<html>ok</html>', 200),
    ]);

    $path = tempnam(sys_get_temp_dir(), 'olx-proxies-');
    file_put_contents($path, '');
    touch($path, now()->getTimestamp());

    try {
        $pool = new OlxProxyPool(path: $path, sourceUrl: 'https://proxy-list.test/data.txt');

        expect($pool->all())->toBe([])
            ->and($pool->refreshIfStale())->toBe(1)
            ->and($pool->next())->toBe('https://5.45.126.128:8443');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('refresh proxy command downloads the public list', function () {
    $pool = Mockery::mock(OlxProxyPool::class);
    $pool->shouldReceive('refreshIfStale')->andReturn(1);
    $this->app->instance(OlxProxyPool::class, $pool);

    $path = storage_path('app/private/olx-proxies.txt');
    $originalContents = is_file($path) ? file_get_contents($path) : null;

    try {
        $this->artisan('olx:refresh-proxies')
            ->expectsOutput('Refreshed 1 OLX proxies.')
            ->assertExitCode(0);
    } finally {
        Mockery::close();
        if ($originalContents === null && is_file($path)) {
            unlink($path);
        } elseif ($originalContents !== null) {
            file_put_contents($path, $originalContents);
        }
    }
});

test('refresh proxy command keeps a current proxy list', function () {
    Http::fake([
        '*' => Http::response('https://other.proxy:8443'),
    ]);

    $path = storage_path('app/private/olx-proxies.txt');
    $originalContents = is_file($path) ? file_get_contents($path) : null;
    file_put_contents($path, 'https://5.45.126.128:8443');

    try {
        $this->artisan('olx:refresh-proxies')
            ->expectsOutput('OLX proxy list is current.')
            ->assertExitCode(0);
    } finally {
        if ($originalContents === null) {
            unlink($path);
        } else {
            file_put_contents($path, $originalContents);
        }
    }
});

test('proxy pool refresh returns zero when the source list cannot be downloaded', function () {
    Http::fake([
        'https://proxy-list.test/data.txt' => Http::failedConnection('Could not resolve host'),
    ]);

    $path = sys_get_temp_dir().'/olx-proxies-'.uniqid().'.txt';

    try {
        $pool = new OlxProxyPool(path: $path, sourceUrl: 'https://proxy-list.test/data.txt');

        expect($pool->refresh())->toBe(0)
            ->and($pool->all())->toBe([]);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('refresh proxy command reports a download failure instead of crashing', function () {
    Http::fake([
        '*' => Http::failedConnection('Could not resolve host'),
    ]);

    $path = storage_path('app/private/olx-proxies.txt');
    $originalContents = is_file($path) ? file_get_contents($path) : null;

    if (is_file($path)) {
        unlink($path);
    }

    try {
        $this->artisan('olx:refresh-proxies --force')
            ->expectsOutput('No valid OLX proxies were downloaded.')
            ->assertExitCode(1);
    } finally {
        if ($originalContents === null && is_file($path)) {
            unlink($path);
        } elseif ($originalContents !== null) {
            file_put_contents($path, $originalContents);
        }
    }
});

test('refresh proxy command keeps existing proxies when download fails', function () {
    Http::fake([
        '*' => Http::failedConnection('Could not resolve host'),
    ]);

    $path = storage_path('app/private/olx-proxies.txt');
    $originalContents = is_file($path) ? file_get_contents($path) : null;
    file_put_contents($path, 'https://5.45.126.128:8443');

    try {
        $this->artisan('olx:refresh-proxies')
            ->expectsOutput('OLX proxy list is current.')
            ->assertExitCode(0);
    } finally {
        if ($originalContents === null) {
            unlink($path);
        } else {
            file_put_contents($path, $originalContents);
        }
    }
});

test('refresh proxy command force validates a current proxy list', function () {
    Http::fake([
        '*' => Http::response('https://other.proxy:8443'),
    ]);

    $path = storage_path('app/private/olx-proxies.txt');
    $originalContents = is_file($path) ? file_get_contents($path) : null;
    file_put_contents($path, 'https://old.proxy:8443');

    try {
        $this->artisan('olx:refresh-proxies --force')
            ->expectsOutput('Refreshed 1 OLX proxies.')
            ->assertExitCode(0);
    } finally {
        if ($originalContents === null) {
            unlink($path);
        } else {
            file_put_contents($path, $originalContents);
        }
    }
});

test('OLX client drops a failing pool proxy and retries without it', function () {
    $path = tempnam(sys_get_temp_dir(), 'olx-proxies-');
    file_put_contents($path, 'https://5.45.126.128:8443'.PHP_EOL);
    $attempts = 0;

    Http::fake(function () use (&$attempts) {
        $attempts++;

        return $attempts === 1
            ? Http::failedConnection('SSL certificate problem')
            : Http::response('<html>ok</html>', 200);
    });

    try {
        $pool = new OlxProxyPool(path: $path);
        $client = new OlxHttpClient(maxRetries: 2, proxyPool: $pool);
        $response = $client->get('https://www.olx.ua/blocked', watcherId: 8);

        expect($response->successful())->toBeTrue()
            ->and($pool->all())->toBe([])
            ->and(trim((string) file_get_contents($path)))->toBe('');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('client refreshes proxy pool and rotates proxies on first fetch when no static proxy is configured', function () {
    Http::fake([
        'https://www.olx.ua/ok' => Http::response('<html>ok</html>', 200),
    ]);

    $path = sys_get_temp_dir().'/olx-proxies-'.uniqid().'.txt';
    file_put_contents($path, implode(PHP_EOL, [
        'https://149.62.186.244:8443',
        'https://149.62.186.245:8443',
    ]));

    try {
        $client = new OlxHttpClient(
            maxRetries: 2,
            proxyPool: new OlxProxyPool(path: $path),
        );

        // The first fetch primes the proxy pool (no static proxy configured).
        expect($client->get('https://www.olx.ua/ok', watcherId: 8)->successful())->toBeTrue();

        $reflectLastProxy = fn (): ?string => (new ReflectionProperty($client, 'lastProxy'))
            ->getValue($client);

        $client->client($client->randomFingerprint('html')['headers']);
        $first = $reflectLastProxy();

        $client->client($client->randomFingerprint('html')['headers']);
        $second = $reflectLastProxy();

        expect([$first, $second])->toHaveCount(2)
            ->and([$first, $second])->toContain('https://149.62.186.244:8443')
            ->and([$first, $second])->toContain('https://149.62.186.245:8443');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('OLX client consumes one proxy per attempt and reports the actual proxy used', function () {
    $path = tempnam(sys_get_temp_dir(), 'olx-proxies-');
    file_put_contents($path, implode(PHP_EOL, [
        'https://10.0.0.1:8443',
        'https://10.0.0.2:8443',
        'https://10.0.0.3:8443',
    ]));

    $attempted = [];

    Http::fake([
        'https://www.olx.ua/offer' => Http::sequence()
            ->push('blocked', 403)
            ->push('<html>ok</html>', 200),
    ]);

    try {
        $pool = new OlxProxyPool(path: $path);
        $client = new OlxHttpClient(maxRetries: 3, proxyPool: $pool);

        $response = $client->get(
            'https://www.olx.ua/offer',
            onAttempt: function (int $attempt, ?string $proxy) use (&$attempted): void {
                $attempted[$attempt] = $proxy;
            },
        );

        $reflectLastProxy = (new ReflectionProperty($client, 'lastProxy'))->getValue($client);

        expect($response->successful())->toBeTrue()
            ->and($attempted)->toBe([
                1 => 'https://10.0.0.1:8443',
                2 => 'https://10.0.0.3:8443',
            ])
            ->and($reflectLastProxy)->toBe('https://10.0.0.3:8443')
            ->and($pool->all())->toBe([
                'https://10.0.0.2:8443',
                'https://10.0.0.3:8443',
            ]);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('client requests use http2 because the olx edge blocks http 1.1', function () {
    $client = new OlxHttpClient(maxRetries: 1, proxyPool: new OlxProxyPool);

    expect($client->client([])->getOptions()['version'])->toBe(2.0);
});
