<?php

use App\Models\SavedAd;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;

test('debug db insert path', function () {
    $log = storage_path('framework/testing/dbg4.txt');
    file_put_contents($log, "start\n");

    Cache::flush();
    Http::fake(['*olx.ua*' => Http::response(['data' => [
        'params' => [['key' => 'price', 'value' => ['value' => 10000]]],
        'title' => 'Тестове оголошення',
        'url' => 'https://www.olx.ua/d/uk/obyavlenie/test-ID11yI73.html'],
    ], 200)]);

    $bot = app(Nutgram::class);
    $chatId = (string) TEST_CHAT_ID;
    config(['nutgram.admin_chat_id' => $chatId]);

    $bot->hearMessage(['text' => '/savelisting', 'chat' => ['id' => TEST_CHAT_ID]]);
    $bot->reply();
    file_put_contents($log, 'cache='.var_export(Cache::get("olx_save_listing:{$chatId}"), true)."\n", FILE_APPEND);

    $bot->hearMessage(['text' => 'https://www.olx.ua/d/uk/obyavlenie/test-ID11yI73.html', 'chat' => ['id' => TEST_CHAT_ID]]);
    $bot->reply();
    file_put_contents($log, 'after='.DB::table('saved_ads')->count()."\n", FILE_APPEND);

    try {
        $ad = SavedAd::firstOrCreate(
            ['olx_id' => 939181893, 'source' => 'manual', 'telegram_chat_id' => $chatId],
            ['title' => 'x', 'url' => 'y', 'price' => 10000],
        );
        file_put_contents($log, 'manual firstorcreate ok, id='.var_export($ad->id, true)."\n", FILE_APPEND);
    } catch (Throwable $e) {
        file_put_contents($log, 'manual EXCEPTION: '.$e->getMessage()."\n", FILE_APPEND);
    }

    expect(true)->toBeTrue();
});
