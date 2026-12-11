<?php

namespace App\Mail;

use App\Models\AdSpendCredit;
use App\Models\Customer;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent when payment is recovered and campaigns are resumed.
 */
class AdSpendCampaignsResumed extends AppMailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Customer $customer,
        public AdSpendCredit $credit
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Payment received and campaign restarts confirmed',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ad-spend-campaigns-resumed',
        );
    }
}
