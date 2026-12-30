<?php

namespace App\Mail;

use App\Models\ConsultationRequest;
use App\Services\Commercial\ServiceCatalogue;
use App\Support\PublicSeo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;

final class ConsultationReceived extends AppMailable implements ShouldBeEncrypted
{
    use Queueable, SerializesModels;

    public array $backoff = [15, 60, 180, 300];

    public function __construct(private ConsultationRequest $entry, string $recipient)
    {
        $this->to($recipient);
        $this->onQueue('agents')->afterCommit();
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function middleware(): array
    {
        return [new RateLimited('resend')];
    }

    public function headers(): Headers
    {
        $headers = parent::headers();
        $headers->text['Resend-Idempotency-Key'] = 'consultation-'.$this->entry->id.'-'.hash('sha256', $this->to[0]['address']);

        return $headers;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address($this->entry->details['email'])],
            subject: 'SiteToSpend consultation request #'.$this->entry->id,
        );
    }

    public function content(): Content
    {
        $details = $this->entry->details;

        return new Content(view: 'emails.consultation-received', with: [
            // Mail workers have no request host. Always use the SiteToSpend admin portal.
            'inboxUrl' => PublicSeo::sharedUrl(route('admin.agents.consultations.index', [], false)),
            'reference' => $this->entry->id,
            'details' => $details,
            'service' => ServiceCatalogue::SERVICES[$details['service'] ?? '']['name'] ?? 'Help me choose',
        ]);
    }
}
