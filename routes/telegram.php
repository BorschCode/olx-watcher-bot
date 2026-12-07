<?php

/** @var Nutgram $bot */

use App\Telegram\Handlers\HelpHandler;
use App\Telegram\Handlers\MyIdHandler;
use App\Telegram\Handlers\SaveAutoRiaListingHandler;
use App\Telegram\Handlers\SavedAdsHandler;
use App\Telegram\Handlers\SaveListingByUrlHandler;
use App\Telegram\Handlers\SaveListingFromUrlHandler;
use App\Telegram\Handlers\SaveListingHandler;
use App\Telegram\Handlers\TrackPriceHandler;
use App\Telegram\Middleware\LogTelegramUpdate;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;

$bot->middleware(LogTelegramUpdate::class);

if (app()->runningInConsole()) {
    Log::info('Telegram bot handlers registered for polling', [
        'bot_username' => config('nutgram.config.bot_name'),
        'token_configured' => filled(config('nutgram.token')),
    ]);
}

$bot->onCommand('start', HelpHandler::class)
    ->description('Показати довідку');
$bot->onCommand('help', HelpHandler::class)
    ->description('Показати довідку');
$bot->onCommand('saved', SavedAdsHandler::class)
    ->description('Останні збережені оголошення');
$bot->onText('/save(?:\s.+)?$', SaveListingByUrlHandler::class);
// /savelisting [url] — admin manual save. When a URL is attached it is processed inline,
// otherwise the bot asks the user to send one in the next message.
$bot->onText('.*', SaveListingFromUrlHandler::class);
$bot->onCommand('myid', MyIdHandler::class)
    ->description('Показати Chat ID та User ID');

$bot->onCallbackQueryData('save_{olxId}', SaveListingHandler::class);
$bot->onCallbackQueryData('save_ria_{riaId}', SaveAutoRiaListingHandler::class);
$bot->onCallbackQueryData('track_price_{id}', TrackPriceHandler::class);

$bot->fallback(function (Nutgram $bot): void {
    $update = $bot->update();

    Log::warning('Telegram update had no matching handler', [
        'update_id' => isset($update->update_id) ? $update->update_id : null,
        'update_type' => $update?->getType()?->value,
        'chat_id' => $bot->chatId(),
        'user_id' => $bot->userId(),
        'text' => $bot->message()?->text,
        'callback_data' => $bot->callbackQuery()?->data,
    ]);
});
