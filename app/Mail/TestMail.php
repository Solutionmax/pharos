<?php

namespace App\Mail;

use App\Mail\Concerns\Branded;
use App\Models\User;
use App\Services\MailConfig;
use App\Services\PageContext;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Sent to the signed-in admin to prove delivery works, from Settings, Central
 * mail or from a page's Email, Delivery screen. It says which of the two sent
 * it and how it left, in words: an internal mailer key means nothing to a reader.
 */
class TestMail extends Mailable
{
    use Branded;

    public const FROM_CENTRAL = 'central';

    public const FROM_PAGE = 'page';

    public function __construct(public User $user, public string $origin = self::FROM_PAGE)
    {
        $this->captureBrandContext();
    }

    public static function central(User $user): self
    {
        return new self($user, self::FROM_CENTRAL);
    }

    public function envelope(): Envelope
    {
        return $this->inBrandContext(fn () => new Envelope(
            from: $this->brandedFrom(),
            replyTo: $this->brandedReplyTo(),
            subject: __('Test email from :brand', ['brand' => $this->branding()->name()]),
        ));
    }

    public function content(): Content
    {
        return $this->inBrandContext(fn () => new Content(
            view: 'mail.test',
            text: 'mail.text.test',
            with: $this->brandVars() + $this->describeOrigin() + [
                'user' => $this->user,
            ],
        ));
    }

    /**
     * Where the test was sent from, as the name of a screen, and how it left, as a whole sentence.
     *
     * @return array{source: string, sent: string}
     */
    protected function describeOrigin(): array
    {
        $central = __('It went out through the central mail transport, so subscriber notifications sent the same way will arrive too.');
        if ($this->origin === self::FROM_CENTRAL) {
            return ['source' => __('Settings, Central mail'), 'sent' => $central];
        }

        $effective = app(MailConfig::class)->effectivePage();

        return [
            'source' => __('Email, Delivery for :page', ['page' => app(PageContext::class)->page()->name]),
            'sent' => $effective['mode'] === 'custom'
                ? __('It went out through this page’s own SMTP server (:host), so subscriber notifications sent the same way will arrive too.', ['host' => $effective['host']])
                : $central,
        ];
    }
}
