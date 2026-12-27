<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class AgentWorkspaceInvitation extends AppMailable
{
    public function __construct(
        public string $businessName,
        public string $acceptUrl,
        public ?array $agents = null,
        public bool $member = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->agents === null
            ? 'Your invitation to '.$this->businessName.' on Site to Spend'
            : 'Meet your agents on Site to Spend');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.agent-invitation');
    }
}
