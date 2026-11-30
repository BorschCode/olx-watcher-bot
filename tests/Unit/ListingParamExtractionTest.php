<?php

use App\Models\Listing;

test('extracts rooms and total area from prerendered state params', function () {
    $offer = [
        'params' => [
            ['key' => 'price', 'value' => ['value' => 10000]],
            [
                'key' => 'number_of_rooms',
                'name' => 'Кількість кімнат',
                'type' => 'input',
                'value' => '3',
                'normalizedValue' => '3',
            ],
            [
                'key' => 'total_area',
                'name' => 'Загальна площа',
                'type' => 'input',
                'value' => '75 м²',
                'normalizedValue' => '75',
            ],
        ],
    ];

    expect(Listing::extractRooms($offer))->toBe('3')
        ->and(Listing::extractTotalArea($offer))->toBe('75 м²')
        ->and(Listing::extractPrice($offer))->toBe(10000);
});

test('extracts rooms and total area from graphql params', function () {
    $offer = [
        'params' => [
            [
                'key' => 'number_of_rooms',
                'name' => 'Кількість кімнат',
                'type' => 'input',
                'value' => [
                    '__typename' => 'GenericParam',
                    'key' => '2',
                    'label' => '2',
                ],
            ],
            [
                'key' => 'total_area',
                'name' => 'Загальна площа',
                'type' => 'input',
                'value' => [
                    '__typename' => 'GenericParam',
                    'key' => '65',
                    'label' => '65 м²',
                ],
            ],
        ],
    ];

    expect(Listing::extractRooms($offer))->toBe('2')
        ->and(Listing::extractTotalArea($offer))->toBe('65 м²');
});

test('extracts rooms from number_of_rooms_string fallback', function () {
    $offer = [
        'params' => [
            [
                'key' => 'number_of_rooms_string',
                'name' => 'Кількість кімнат',
                'type' => 'select',
                'value' => [
                    '__typename' => 'GenericParam',
                    'key' => 'dvuhkomnatnye',
                    'label' => '2 кімнати',
                ],
            ],
        ],
    ];

    expect(Listing::extractRooms($offer))->toBe('2 кімнати');
});

test('returns null when estate params are missing', function () {
    $offer = [
        'params' => [
            ['key' => 'price', 'value' => ['value' => 5000]],
        ],
    ];

    expect(Listing::extractRooms($offer))->toBeNull()
        ->and(Listing::extractTotalArea($offer))->toBeNull();
});

test('extracts city from graphql location', function () {
    $offer = [
        'location' => [
            'city' => ['id' => 123, 'name' => 'Гнідин', 'normalized_name' => 'gnedin'],
            'region' => ['id' => 32, 'name' => 'Київська область', 'normalized_name' => 'kyivska_oblast'],
        ],
    ];

    expect(Listing::extractCity($offer))->toBe('Гнідин');
});

test('extracts city from flat city name', function () {
    $offer = [
        'city' => ['name' => 'Львів'],
    ];

    expect(Listing::extractCity($offer))->toBe('Львів');
});

test('extracts city from locationCityName (autoria fallback)', function () {
    $offer = [
        'locationCityName' => 'Одеса',
    ];

    expect(Listing::extractCity($offer))->toBe('Одеса');
});

test('extracts city from ld+json areaServed name', function () {
    $offer = [
        'areaServed' => ['name' => 'Жмеринка'],
    ];

    expect(Listing::extractCity($offer))->toBe('Жмеринка');
});

test('returns null when no city data present', function () {
    $offer = [
        'params' => [
            ['key' => 'price', 'value' => ['value' => 5000]],
        ],
    ];

    expect(Listing::extractCity($offer))->toBeNull();
});

test('extracts full address line from ld+json postal address without country', function () {
    $offer = [
        'address' => [
            '@type' => 'PostalAddress',
            'streetAddress' => 'вул. Болсуновська, 13-15',
            'addressLocality' => 'Київ',
            'addressRegion' => 'Київська область',
            'postalCode' => '01014',
            'addressCountry' => 'UA',
        ],
    ];

    expect(Listing::extractLocation($offer))->toBe('вул. Болсуновська, 13-15, Київ, Київська область, 01014');
});

test('extracts address line skipping missing parts from ld+json postal address', function () {
    $offer = [
        'address' => [
            'streetAddress' => 'вул. Болсуновська, 13-15',
            'addressLocality' => 'Київ',
            'addressRegion' => 'Київська область',
        ],
    ];

    expect(Listing::extractLocation($offer))->toBe('вул. Болсуновська, 13-15, Київ, Київська область');
});

test('extracts location from areaServed when no address present', function () {
    $offer = [
        'areaServed' => ['name' => 'Жмеринка'],
    ];

    expect(Listing::extractLocation($offer))->toBe('Жмеринка');
});

test('extracts graphql city and region without search-area city alone', function () {
    $offer = [
        'location' => [
            'city' => ['id' => 123, 'name' => 'Гостомель', 'normalized_name' => 'gomel'],
            'region' => ['id' => 32, 'name' => 'Київська область', 'normalized_name' => 'kyivska_oblast'],
        ],
    ];

    expect(Listing::extractLocation($offer))->toBe('Гостомель, Київська область');
});

test('extracts graphql city alone when region missing', function () {
    $offer = [
        'location' => [
            'city' => ['id' => 123, 'name' => 'Гнідин', 'normalized_name' => 'gnedin'],
        ],
    ];

    expect(Listing::extractLocation($offer))->toBe('Гнідин');
});

test('extracts olx prerendered location.cityName with regionName', function () {
    $offer = [
        'location' => [
            'cityName' => 'Бабинці',
            'cityId' => 31071,
            'regionName' => 'Київська область',
        ],
    ];

    expect(Listing::extractLocation($offer))->toBe('Бабинці, Київська область');
});

test('extracts olx prerendered location.cityName alone when region missing', function () {
    $offer = [
        'location' => [
            'cityName' => 'Баabinці',
        ],
    ];

    expect(Listing::extractLocation($offer))->toBe('Баabinці');
});

test('renders ad cityName+region then watcher city for different locations', function () {
    $offer = [
        'location' => [
            'cityName' => 'Гостомель',
            'regionName' => 'Київська область',
        ],
    ];
    $adLocation = Listing::extractLocation($offer);
    $watcherCity = 'Київ';

    $locationLines = [];
    if ($adLocation !== null) {
        $locationLines[] = "🗺 {$adLocation}";
    }
    if ($watcherCity !== null && $watcherCity !== $adLocation) {
        $locationLines[] = "📍👁 {$watcherCity}";
    }

    expect($locationLines)->toEqual([
        '🗺 Гостомель, Київська область',
        '📍👁 Київ',
    ]);
});

test('extracts olx prerendered location.settlement with region', function () {
    $offer = [
        'location' => [
            'settlement' => 'Білогородка',
            'region' => 'Київська область',
            'country' => 'Україна',
        ],
    ];

    expect(Listing::extractLocation($offer))->toBe('Білогородка, Київська область');
});

test('extracts flat city name fallback', function () {
    $offer = [
        'city' => ['name' => 'Львів'],
    ];

    expect(Listing::extractLocation($offer))->toBe('Львів');
});

test('returns null when no location data present', function () {
    $offer = [
        'params' => [
            ['key' => 'price', 'value' => ['value' => 5000]],
        ],
    ];

    expect(Listing::extractLocation($offer))->toBeNull();
});

test('rendered location lines show ad flag first then watcher city', function () {
    $adLocation = Listing::extractLocation([
        'location' => [
            'city' => ['id' => 123, 'name' => 'Гостомель'],
            'region' => ['id' => 32, 'name' => 'Київська область'],
        ],
    ]);
    $watcherCity = 'Київ';

    $locationLines = [];
    if ($adLocation !== null) {
        $locationLines[] = "🗺 {$adLocation}";
    }
    if ($watcherCity !== null && $watcherCity !== $adLocation) {
        $locationLines[] = "📍👁 {$watcherCity}";
    }

    expect($locationLines)->toEqual([
        '🗺 Гостомель, Київська область',
        '📍👁 Київ',
    ]);
});

test('rendered location lines show only watcher city when ad location missing', function () {
    $adLocation = Listing::extractLocation(['params' => [['key' => 'price', 'value' => ['value' => 5000]]]]);
    $watcherCity = 'Київ';

    $locationLines = [];
    if ($adLocation !== null) {
        $locationLines[] = "🗺 {$adLocation}";
    }
    if ($watcherCity !== null && $watcherCity !== $adLocation) {
        $locationLines[] = "📍👁 {$watcherCity}";
    }

    expect($locationLines)->toEqual(['📍👁 Київ']);
});

test('rendered location lines show only ad location when watcher city missing', function () {
    $adLocation = Listing::extractLocation([
        'areaServed' => ['name' => 'Жмеринка'],
    ]);
    $watcherCity = null;

    $locationLines = [];
    if ($adLocation !== null) {
        $locationLines[] = "🗺 {$adLocation}";
    }
    if ($watcherCity !== null && $watcherCity !== $adLocation) {
        $locationLines[] = "📍👁 {$watcherCity}";
    }

    expect($locationLines)->toEqual(['🗺 Жмеринка']);
});

test('rendered location lines dedupe watcher city identical to ad city', function () {
    $adLocation = Listing::extractLocation([
        'areaServed' => ['name' => 'Київ'],
    ]);
    $watcherCity = 'Київ';

    $locationLines = [];
    if ($adLocation !== null) {
        $locationLines[] = "🗺 {$adLocation}";
    }
    if ($watcherCity !== null && $watcherCity !== $adLocation) {
        $locationLines[] = "📍👁 {$watcherCity}";
    }

    expect($locationLines)->toEqual(['🗺 Київ']);
});

test('rendered location lines fallback to нет location when no location anywhere', function () {
    $adLocation = Listing::extractLocation(['params' => [['key' => 'price', 'value' => ['value' => 5000]]]]);
    $watcherCity = null;

    $locationLines = [];
    if ($adLocation !== null) {
        $locationLines[] = "🗺 {$adLocation}";
    }
    if ($watcherCity !== null && $watcherCity !== $adLocation) {
        $locationLines[] = "📍👁 {$watcherCity}";
    }

    $locationLine = $locationLines === [] ? '📍👁 нерозпінані' : implode("\n", $locationLines);

    expect($locationLine)->toBe('📍👁 нерозпінані');
});

test('extracts flat string city from offer', function () {
    expect(Listing::extractLocation(['city' => 'Гора']))->toBe('Гора');
});

test('extracts flat string city when location missing', function () {
    expect(Listing::extractLocation(['city' => 'Львів', 'params' => [['key' => 'price', 'value' => ['value' => 5000]]]]))->toBe('Львів');
});

test('extracts graphql city and region when city differs from watcher city', function () {
    $offer = [
        'location' => [
            'city' => ['id' => 123, 'name' => 'Гора', 'normalized_name' => 'hora'],
            'region' => ['id' => 32, 'name' => 'Київська область', 'normalized_name' => 'kyivska_oblast'],
        ],
    ];

    expect(Listing::extractLocation($offer))->toBe('Гора, Київська область');
});

test('rendered location lines show ad flag first then watcher city for different locations', function () {
    $offer = [
        'location' => [
            'city' => ['id' => 123, 'name' => 'Гора', 'normalized_name' => 'hora'],
            'region' => ['id' => 32, 'name' => 'Київська область', 'normalized_name' => 'kyivska_oblast'],
        ],
    ];
    $adLocation = Listing::extractLocation($offer);
    $watcherCity = 'Київ';

    $locationLines = [];
    if ($adLocation !== null) {
        $locationLines[] = "🗺 {$adLocation}";
    }
    if ($watcherCity !== null && $watcherCity !== $adLocation) {
        $locationLines[] = "📍👁 {$watcherCity}";
    }

    expect($locationLines)->toEqual([
        '🗺 Гора, Київська область',
        '📍👁 Київ',
    ]);
});
