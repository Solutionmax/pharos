<?php

namespace App\Services;

use App\Models\Incident;
use App\Support\Duration;
use App\Support\Gsm;

/**
 * The words of a text, in the page's language. Each is one segment: the title
 * is shortened first, then the page's name, and a link goes in whole or not at all.
 */
class TextBody
{
    /** What a title, and a page's name, keep before the other one is shortened. */
    private const LEAST = 30;

    public function __construct(private Branding $branding) {}

    public function welcome(): string
    {
        return $this->inPageLanguage(fn () => $this->fit('', '', fn (string $page) => __(':page: you now get a text when an incident is reported, and when it is resolved. Reply STOP to stop.', ['page' => $page])));
    }

    public function code(string $code): string
    {
        return $this->inPageLanguage(fn () => $this->fit('', '', fn (string $page) => __(':page: your code is :code. It works for 10 minutes.', ['page' => $page, 'code' => $code])));
    }

    public function reported(Incident $incident): string
    {
        return $this->inPageLanguage(fn () => $this->fit($incident->name, $this->link($incident), fn (string $page, string $title) => $page.': '.$title));
    }

    public function resolved(Incident $incident): string
    {
        return $this->inPageLanguage(function () use ($incident) {
            $lasted = Duration::human((int) $incident->occurred_at->diffInSeconds($incident->resolved_at ?? now(), true));

            return $this->fit($incident->name, $this->link($incident), fn (string $page, string $title) => __(':page: Resolved after :time: :title', ['page' => $page, 'time' => $lasted, 'title' => $title]));
        });
    }

    /** Without https://, which a phone adds itself; http stays, or the phone would open the wrong one. */
    private function link(Incident $incident): string
    {
        return (string) preg_replace('#^https://#', '', PageUrls::route('public.incident', $incident));
    }

    /** @param  callable(string, string): string  $say */
    private function fit(string $title, string $link, callable $say): string
    {
        $page = Gsm::clean($this->branding->name());
        $title = rtrim(Gsm::clean($title), '. ');
        // Measured with one letter for a name or a title, as the words and spaces around it depend on there being one.
        $probe = $title === '' ? '' : 'x';
        $room = fn (string $page = '') => Gsm::SEGMENT - Gsm::length($this->compose($say, $page ?: 'x', $probe, $link)) + strlen($probe) + ($page === '' ? 1 : 0);

        // No room for a word beside the link, or a link that would not survive: without it.
        if ($link !== '' && (Gsm::clean($link) !== $link || $room() < self::LEAST)) {
            return $this->fit($title, '', $say);
        }

        // The page's name gives way when the title would keep next to nothing.
        $page = Gsm::cut($page, max(10, $room() - min(self::LEAST, Gsm::length($title))));
        $title = Gsm::cut($title, max(0, $room($page)));

        return $this->compose($say, $page, $title, $link);
    }

    /** @param  callable(string, string): string  $say */
    private function compose(callable $say, string $page, string $title, string $link): string
    {
        $text = Gsm::clean($say($page, $title));
        if ($title !== '' || $link !== '') {
            $text = (str_ends_with($text, '...') ? $text : rtrim($text, '. ').'.');
        }

        return trim($text.' '.$link);
    }

    private function inPageLanguage(callable $callback): string
    {
        return Localization::run(Localization::page(), $callback);
    }
}
