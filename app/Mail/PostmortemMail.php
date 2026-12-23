<?php

namespace App\Mail;

use App\Mail\Concerns\Branded;
use App\Models\Incident;
use App\Models\Subscriber;
use App\Services\Clock;
use App\Services\MailTemplates;
use App\Services\PublicComponents;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/** What happened, why, and what changes: sent once per incident, and only when the operator asks. */
class PostmortemMail extends Mailable
{
    use Branded;

    /** @var array{subject: string, html: string, text: string}|null */
    protected ?array $rendered = null;

    public function __construct(public Incident $incident, public Subscriber $subscriber)
    {
        $this->captureBrandContext();
    }

    public function envelope(): Envelope
    {
        return $this->inBrandContext(fn () => new Envelope(
            from: $this->brandedFrom(),
            replyTo: $this->brandedReplyTo(),
            subject: $this->rendered()['subject'],
        ));
    }

    public function content(): Content
    {
        return $this->inBrandContext(fn () => $this->templateContent($this->rendered()));
    }

    public function headers(): Headers
    {
        return $this->inBrandContext(fn () => new Headers(text: [
            'List-Unsubscribe' => '<'.$this->subscriber->unsubscribeUrl().'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]));
    }

    protected function rendered(): array
    {
        return $this->rendered ??= app(MailTemplates::class)->render('incident_postmortem', [
            'brand' => $this->branding()->name(),
            'incident' => $this->incident->name,
            // Inserted as Markdown; the renderer escapes anything that looks like a tag.
            'message' => $this->incident->postmortemMarkdown(),
            'components' => PublicComponents::query()->whereIn('id', $this->incident->components->modelKeys())->pluck('name')->implode(', '),
            'link' => $this->subscriber->pageUrl($this->incident).'#postmortem',
            'home' => $this->subscriber->pageUrl(),
            'unsubscribe' => $this->subscriber->unsubscribeUrl(),
            'preferences' => $this->subscriber->preferencesUrl(),
            'when' => $this->incident->occurred_at->translatedFormat('j F Y, H:i'),
            'name' => MailTemplates::nameFor($this->subscriber->email),
            'date' => Clock::now()->translatedFormat('j F Y'),
            'why' => MailTemplates::why($this->subscriber, $this->incident->occurred_at),
            // A postmortem is not a state: grey.
            'tone' => 'n',
        ]);
    }
}
