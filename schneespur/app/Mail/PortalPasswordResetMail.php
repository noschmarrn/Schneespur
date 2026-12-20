<?php

namespace App\Mail;

use App\Models\Customer;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PortalPasswordResetMail extends Mailable
{
    public function __construct(
        public Customer $customer,
        public string $url,
    ) {
        // See JobCompletedMail: locale() has to be set before send() reads it.
        $this->locale($this->customer->locale ?? config('app.locale'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('notification.portal_reset_subject'));
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.portal-password-reset',
            text: 'mail.portal-password-reset-text',
            with: ['minutes' => config('auth.passwords.customers.expire')],
        );
    }

    public function build(): static
    {
        $this->replyTo(config('mail.from.address'));

        return $this;
    }
}
