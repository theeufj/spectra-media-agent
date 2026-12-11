<?php

namespace App\Mail;

use App\Models\AdSpendCredit;
use App\Models\Customer;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent when payment continues to fail after grace period.
 * The platform budget reduction may still need verification.
 */
class AdSpendPaymentFailed extends AppMailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Customer $customer,
        public AdSpendCredit $credit,
        public string $error
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Payment required for advertising',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ad-spend-payment-failed',
        );
    }
}
