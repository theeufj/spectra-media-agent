<?php

namespace App\Notifications;

use App\Models\Campaign;
use App\Services\Deployment\DeploymentStatusPresenter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DeploymentCompleted extends Notification implements ShouldQueue
{
    use \App\Notifications\Concerns\TenantAware;
    use Queueable;

    public function __construct(
        protected Campaign $campaign,
        protected int $successCount,
        protected int $failureCount,
        protected array $strategies = [],
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /** @return array{string, string} */
    private function describe(): array
    {
        $name = $this->campaign->name;
        if ($this->failureCount > 0) {
            return ["Deployment issue: {$name}", "{$this->successCount} placements created, {$this->failureCount} failed. Check each placement before assuming delivery."];
        }

        $status = app(DeploymentStatusPresenter::class)->campaignStatus($this->campaign);
        if ($this->campaign->customer?->service_type === 'setup_only') {
            return $status === 'paused'
                ? ["Your ads are ready: {$name}", 'Google confirmed the campaign is paused. Check your billing details in Google Ads and switch it on when you are ready.']
                : ["Check your campaign: {$name}", 'We could not confirm that all ads are paused. Check Google Ads now to see whether any placements are spending.'];
        }

        return match ($status) {
            'live' => ["Your campaign is live: {$name}", 'Your ads are running. Check your dashboard for performance data.'],
            'paused' => ["Campaign paused: {$name}", 'Your campaign was created and is paused.'],
            'under_review' => ["Ads under review: {$name}", 'The platform is reviewing your ads. Delivery is pending.'],
            'needs_review' => ["Check your campaign: {$name}", 'Your deployment needs attention. Review the status of each placement.'],
            'awaiting_activation' => ["Awaiting activation: {$name}", 'The ads are staged. Activation checks are pending.'],
            'ended', 'completed' => ["Campaign finished: {$name}", 'This campaign has finished.'],
            'mixed' => ["Campaign update: {$name}", 'Your placements have different delivery statuses. Check each one for details.'],
            default => ["Campaign created: {$name}", 'Your ads have been created. Delivery has not yet been confirmed.'],
        };
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$title, $message] = $this->describe();
        $mail = $this->brandedMail()
            ->subject($title)
            ->greeting('Hi '.$notifiable->name.',')
            ->line($message);

        if ($this->successCount > 0 && $this->strategies !== []) {
            $mail->line('**Planned daily budgets**');

            foreach ($this->strategies as $strategy) {
                $platform = $strategy['platform'] ?? 'Unknown';
                $daily = isset($strategy['daily_budget']) ? '$'.number_format($strategy['daily_budget'], 2).'/day' : null;

                $line = "• {$platform}";
                if ($daily) {
                    $line .= " — {$daily}";
                }

                $mail->line($line);
            }
        }

        return $mail
            ->action('View deployment status', $this->tenantUrl(route('campaigns.deployment-status', $this->campaign, false)))
            ->salutation($this->teamSalutation());
    }

    public function toArray(object $notifiable): array
    {
        [$title, $message] = $this->describe();

        return [
            'title' => $title,
            'message' => $message,
            'action_url' => $this->tenantUrl(route('campaigns.deployment-status', $this->campaign, false)),
            'action_text' => 'View deployment status',
            'campaign_id' => $this->campaign->id,
            'campaign_name' => $this->campaign->name,
            'success_count' => $this->successCount,
            'failure_count' => $this->failureCount,
            'type' => $this->failureCount === 0 ? 'success' : ($this->successCount > 0 ? 'partial_failure' : 'failure'),
        ];
    }
}
