<?php

namespace App\Mail;

use App\Mail\Concerns\Branded;
use App\Services\PageUrls;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** To the administrators of a page, once, when its monthly limit of texts left someone out. */
class TextLimitMail extends Mailable
{
    use Branded;

    public function __construct(public int $limit, public int $kept)
    {
        $this->captureBrandContext();
    }

    public function envelope(): Envelope
    {
        return $this->inBrandContext(fn () => new Envelope(
            from: $this->brandedFrom(),
            replyTo: $this->brandedReplyTo(),
            subject: __('The monthly limit of text messages is reached for :brand', ['brand' => $this->branding()->name()]),
        ));
    }

    public function content(): Content
    {
        return $this->inBrandContext(fn () => new Content(
            view: 'mail.account',
            text: 'mail.text.account',
            with: $this->brandVars() + [
                'greeting' => __('The monthly limit of text messages is reached'),
                'introLines' => array_values(array_filter([
                    trans_choice('This page may send :count text per month.|This page may send :count texts per month.', $this->limit),
                    $this->kept > 0
                        ? trans_choice('People who signed up themselves get no more texts until the 1st. The last :count text is kept for the people you added.|People who signed up themselves get no more texts until the 1st. The last :count texts are kept for the people you added.', $this->kept)
                        : __('No more texts go out until the 1st.'),
                    __('Email and webhooks go on as usual.'),
                ])),
                'actionText' => __('Change the limit'),
                'actionUrl' => PageUrls::route('admin.subscribers.texts.settings'),
                'outroLines' => [],
            ],
        ));
    }
}
