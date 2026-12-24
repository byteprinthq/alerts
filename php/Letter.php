<?php

declare(strict_types=1);

namespace Alerts;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A mail through the panel's own mailer. Only made inside the queue, so it is sent at once. */
final class Letter extends Notification
{
    /** @param list<string> $lines */
    private function __construct(private readonly string $title, private readonly array $lines, private readonly string $link, private readonly string $language) {}

    public static function about(Place $place, Post $post): self
    {
        $line = Line::of($post, $place);

        return new self($line['title'], $line['lines'], $line['link'], $place->language);
    }

    /** Alerts stopped, and somebody has to know that no news is not good news. */
    public static function paused(Place $place, string $why): void
    {
        $say = fn (string $word): string => (string) trans("ext-alerts::said.$word", ['name' => Line::tidy($place->name), 'server' => Line::tidy($place->server->name ?? config('app.name', 'Pterodactyl'))], $place->language);
        $place->user->notifyNow(new self($say('paused'), [$say("paused_$why")], url($place->server === null ? '/panel/alerts' : "/server/{$place->server->uuidShort}/alerts"), $place->language));
    }

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $say = fn (string $word): string => (string) trans("ext-alerts::said.$word", [], $this->language);

        return (new MailMessage)->subject($this->title)->view(['ext-alerts::mail', 'ext-alerts::mail-text'], [
            'title' => $this->title, 'lines' => $this->lines, 'link' => $this->link, 'open' => $say('open'), 'why' => $say('why'), 'language' => $this->language, 'dir' => $this->language === 'ar' ? 'rtl' : 'ltr',
        ]);
    }
}
