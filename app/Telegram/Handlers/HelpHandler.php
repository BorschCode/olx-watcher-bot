<?php

namespace App\Telegram\Handlers;

use App\Support\AppUrl;
use App\Telegram\Handlers\Concerns\LogsTelegramCommand;
use SergiX44\Nutgram\Nutgram;

class HelpHandler
{
    use LogsTelegramCommand;

    public function __invoke(Nutgram $bot): void
    {
        $command = $this->resolveCommand($bot);

        $this->runLoggedCommand($bot, $command, function () use ($bot): void {
            $appUrl = AppUrl::base();
            $watchersUrl = AppUrl::adminWatchers();

            $text = implode("\n", [
                '👋 <b>OLX Watcher Bot</b>',
                '',
                'Цей бот стежить за оголошеннями на OLX та надсилає сповіщення про нові.',
                '',
                '<b>Команди:</b>',
                '/saved — переглянути останні 10 збережених оголошень',
                '/save <посилання> — зберегти оголошення OLX за посиланням',
                '/savelisting [посилання] — зберегти оголошення OLX (адмін). Без посилання бот попросить надіслати його',
                '/myid — показати ваш Chat ID та User ID',
                '/help — показати цю довідку',
                '',
                '<b>Керування:</b>',
                "🌐 Додаток: <a href=\"{$appUrl}\">{$appUrl}</a>",
                "⚙️ Спостерігачі: <a href=\"{$watchersUrl}\">{$watchersUrl}</a>",
                '',
                '<b>Як зберегти оголошення?</b>',
                'Коли бот надсилає сповіщення, натисніть кнопку <i>💾 Зберегти на потім</i> під повідомленням.',
                '',
                'Або збережіть будь-яке оголошення за посиланням:',
                '/save <посилання на оголошення OLX>',
                'Приклад: /save https://www.olx.ua/d/uk/obyavlenie/odnopoverhoviy-budinok-ID11MU27.html',
                '',
                'Адміністратори також можуть використати:',
                '/savelisting <посилання на оголошення OLX>',
                'Приклад: /savelisting https://www.olx.ua/d/uk/obyavlenie/dvorvneviy-budinok-ID11Palx.html',
            ]);

            $bot->sendMessage(
                text: $text,
                parse_mode: 'HTML',
            );
        });
    }

    private function resolveCommand(Nutgram $bot): string
    {
        $text = $bot->message()?->text ?? '';

        if (preg_match('/^\/(\w+)/', $text, $matches) === 1) {
            return $matches[1];
        }

        return 'help';
    }
}
