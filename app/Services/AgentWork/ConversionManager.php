<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Rules\SafePublicUrl;
use App\Services\AgentWork\Analysis\ExportRows;
use App\Services\AgentWork\Analysis\WebsiteReconciliation;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ConversionManager implements RunnableAgent
{
    public function actions(): array
    {
        return ['reconcile'];
    }

    public function settings(array $input): array
    {
        if (($input['input_mode'] ?? null) === 'connected') {
            return ConnectedInputs::settings($input, 'conversion');
        }

        $settings = Validator::make($input, [
            'url' => ['bail', 'required', 'string', 'max:2048', 'url:http,https', new SafePublicUrl],
            'events_csv' => ['required', 'string', 'max:100000'],
        ])->validate();
        $this->index($settings['events_csv']);

        return $settings;
    }

    public function target(array $settings): string
    {
        return $settings['url'];
    }

    public function run(AgentHire $hire, AgentWorkItem $item): array
    {
        if ($hire->connected()) {
            return WebsiteReconciliation::build(app(ConnectedInputs::class)->read($hire, $item));
        }

        $sources = $this->index($hire->settings['events_csv']);
        $provider = $sources['provider'];
        $website = $sources['website'];
        $missing = array_diff_key($provider, $website);
        $unconfirmed = array_diff_key($website, $provider);
        $clean = 0;
        $duplicates = [];
        foreach ($provider as $id => $lines) {
            if (count($lines) === 1 && count($website[$id] ?? []) === 1) {
                $clean++;
            }
        }
        foreach ($sources as $rows) {
            foreach ($rows as $lines) {
                array_push($duplicates, ...array_slice($lines, 1));
            }
        }

        $findings = [];
        if ($missing) {
            $findings[] = [
                'severity' => 'warning',
                'title' => 'Provider records without a website event',
                'detail' => $this->lines(array_column($missing, 0)),
                'recommendation' => 'Check both export windows, callback delivery and consent before investigating the website trigger. A phone booking may have no website event.',
            ];
        }
        if ($unconfirmed) {
            $findings[] = [
                'severity' => 'warning',
                'title' => 'Website events without provider confirmation',
                'detail' => $this->lines(array_column($unconfirmed, 0)),
                'recommendation' => 'Verify final status with the provider. Exclude referrals, pending bookings and cancellations from confirmed sales.',
            ];
        }
        if ($duplicates) {
            $findings[] = [
                'severity' => 'warning',
                'title' => 'Repeated references within a source',
                'detail' => $this->lines($duplicates),
                'recommendation' => 'Check for retries and repeated confirmation views. Count a verified transaction only once per reference.',
            ];
        }
        if (! $findings) {
            $findings[] = [
                'severity' => 'good',
                'title' => 'Each reference occurs once on both sides',
                'detail' => 'All supplied references matched exactly. Events absent from both exports cannot be detected.',
                'recommendation' => 'Repeat the comparison after late confirmations and refunds settle.',
            ];
        }

        return [
            'title' => 'Conversion reconciliation',
            'summary' => $clean.($clean === 1 ? ' reference matched' : ' references matched').' exactly once in each source. The check uses your export only. Confirm the provider records before counting sales.',
            'metrics' => [
                ['label' => 'Provider references', 'value' => (string) count($provider)],
                ['label' => 'Matched once', 'value' => (string) $clean],
                ['label' => 'Missing website event', 'value' => (string) count($missing)],
                ['label' => 'Website only', 'value' => (string) count($unconfirmed)],
                ['label' => 'Duplicate rows', 'value' => (string) count($duplicates)],
            ],
            'findings' => $findings,
        ];
    }

    private function index(string $csv): array
    {
        $sources = ['provider' => [], 'website' => []];
        foreach (ExportRows::read('events_csv', $csv, ['source', 'reference'], 5000) as $line => [$source, $reference]) {
            $source = strtolower($source);
            if (! isset($sources[$source]) || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/D', $reference)) {
                throw ValidationException::withMessages(['events_csv' => "On line {$line}, use provider or website followed by an anonymous reference code up to 64 characters."]);
            }

            $sources[$source][$reference][] = $line;
        }

        return $sources;
    }

    private function lines(array $lines): string
    {
        sort($lines);

        return 'Check CSV '.(count($lines) === 1 ? 'line ' : 'lines ').implode(', ', array_slice($lines, 0, 10))
            .(count($lines) > 10 ? ' and '.(count($lines) - 10).' more' : '').'. Line 1 is the header.';
    }
}
