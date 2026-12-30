<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\MarketingExecution;
use App\Services\AgentWork\Execution\Destinations;
use Carbon\CarbonImmutable;

final class SocialMediaManager extends EditorialAgent
{
    public function actions(): array
    {
        return ['plan_social'];
    }

    protected function plan(AgentHire $hire, AgentWorkItem $item, array $topics, bool $hasContact): array
    {
        $today = CarbonImmutable::today($hire->timezone);
        $first = $today->addDay();
        $end = $first->addWeek();

        // Calendar coverage only. Never select owner drafts, captions, destinations or credentials.
        $calendar = MarketingExecution::forCustomer($hire->customer_id)->whereNotNull('content_post_id')
            ->whereNotNull('approved_at')->whereIn('channel', Destinations::SOCIAL);
        $published = (clone $calendar)->where('status', 'succeeded')
            ->where('finished_at', '>=', $today->subWeek()->utc())->where('finished_at', '<', $today->utc())->count();
        $scheduled = $calendar->whereIn('status', ['scheduled', 'queued', 'running'])
            ->where('publish_at', '>=', $first->utc())->where('publish_at', '<', $end->utc())
            ->get(['channel', 'publish_at']);
        $occupied = [];
        foreach ($scheduled as $post) {
            $occupied[$post->channel][$post->publish_at->setTimezone($hire->timezone)->toDateString()] = true;
        }

        $topic = $topics[($today->weekOfYear - 1) % count($topics)];
        $other = $topics[$today->weekOfYear % count($topics)];
        $question = match ($today->weekOfYear % 3) {
            0 => 'What would help you compare your options?',
            1 => 'What do you need to know about timing before you decide?',
            default => 'What would you like to know about what’s included?',
        };
        [$copy, $mode] = $this->copy($hire, $item, array_values(array_unique([$topic, $other])), [
            'facebook' => "Thinking about {$topic}? {$question} Leave a general question below and keep personal details private.",
            'instagram' => "Save this checklist for {$other}. What do you need? What’s included? What will you need to arrange afterwards?",
            'google_business_profile' => "Planning for {$topic}? Ask us about your options and what to prepare before getting started.",
        ]);

        $signals = app(PostPerformance::class)->signals($hire);
        $findings = [];
        $used = [];
        $recommendations = [
            'facebook' => 'Track questions and qualified enquiries. Escalate complaints privately.',
            'instagram' => 'Choose an approved photo that shows the service in use. Compare saves per view with your last photo.',
            'google_business_profile' => 'Use only for an eligible location. Verify local availability and add a relevant Learn more link.',
        ];
        foreach (['facebook', 'instagram', 'google_business_profile'] as $index => $channel) {
            $label = $channel === 'facebook' ? 'Facebook' : Destinations::CHANNELS[$channel]['name'];
            // Spread the proposals through the week. Avoid dates already booked for this channel.
            $signal = $signals[$channel] ?? [];
            if ($signal['test_question'] ?? false) {
                // Build this experiment locally. The writer never sees engagement data.
                $copy[$channel] = $channel === 'facebook'
                    ? "What would you ask us first about {$topic}? Share a general question below and keep personal details private."
                    : "What matters most to you when choosing {$other}? Save this checklist. Check what’s included, who’s involved and what to prepare.";
            }
            $preferred = isset($signal['weekday']) ? ($signal['weekday'] + 7 - $first->dayOfWeek) % 7 : null;
            $suggestion = null;
            for ($offset = 0; $offset < 7; $offset++) {
                $date = $first->addDays((($preferred ?? $index * 2) + $offset) % 7)->toDateString();
                if (! isset($occupied[$channel][$date])) {
                    $suggestion ??= $date;
                    if (($preferred !== null && $offset === 0) || ! isset($used[$date])) {
                        $suggestion = $date;
                        break;
                    }
                }
            }
            if ($suggestion) {
                $used[$suggestion] = true;
            }
            $timing = $suggestion ? "Consider {$suggestion}." : 'All seven days already have an approved post. Hold for a later week.';
            $findings[] = ['title' => $label.' caption', 'severity' => 'info', 'detail' => $copy[$channel],
                'draft_for' => $channel, 'suggested_day' => $suggestion,
                'recommendation' => $timing.' '.$recommendations[$channel].(isset($signal['note']) ? ' '.$signal['note'] : '')];
        }

        return [
            'title' => 'Social calendar and caption drafts',
            'summary' => $mode.' for '.$first->format('j M').' to '.$end->subDay()->format('j M Y').' ('.$hire->timezone.'). '
                .'Counts cover approved Content Studio activity only. Check other calendars and unscheduled drafts before choosing dates. '
                .'Open Content Studio to prepare the week and review each draft. Nothing was saved to the calendar or published.',
            'metrics' => [
                ['label' => 'Published last 7 days', 'value' => (string) $published],
                ['label' => 'Scheduled next 7 days', 'value' => (string) $scheduled->count()],
                ['label' => 'Channels with open days', 'value' => (string) count(array_filter(array_column($findings, 'suggested_day')))],
            ],
            'findings' => $findings,
        ];
    }
}
