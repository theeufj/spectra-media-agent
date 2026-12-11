<?php

namespace App\Mail;

use App\Models\AdSpendCredit;
use App\Models\Customer;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent on a billing hold, with the actual outcome of the pause attempts.
 */
class AdSpendCampaignsPaused extends AppMailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Customer $customer,
        public AdSpendCredit $credit,
        public array $summary = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: ($this->summary['failed'] ?? 0) > 0
                ? 'Payment required and campaign pauses need review'
                : 'Ad spend billing is on hold',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ad-spend-campaigns-paused',
        );
    }
}
