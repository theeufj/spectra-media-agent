<?php

namespace App\Console\Commands;

use App\Models\AgentSource;
use App\Models\Customer;
use App\Services\AgentWork\NativeImports;
use App\Services\AgentWork\PerformanceImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SyncAgentPerformance extends Command
{
    protected $signature = 'agents:sync-performance
        {business : Business UUID}
        {source : Active performance source UUID}
        {platform : google, facebook, microsoft or linkedin}
        {from : First closed business day (YYYY-MM-DD)}
        {to : Last closed business day (YYYY-MM-DD)}
        {--campaign=* : SiteToSpend campaign UUID, repeated for each expected campaign}
        {--schedule : Keep importing these campaigns on the agent schedule}';

    protected $description = 'Import complete daily totals from stored ad performance without contacting ad platforms';

    public function handle(PerformanceImport $import): int
    {
        try {
            $input = Validator::make($this->arguments(), [
                'business' => ['required', 'uuid'],
                'source' => ['required', 'uuid'],
                'platform' => ['required', 'string'],
                'from' => ['required', 'string'],
                'to' => ['required', 'string'],
            ])->validate();
            $source = AgentSource::where('uuid', $input['source'])
                ->whereHas('customer', fn ($query) => $query->where('uuid', $input['business']))->first();
            if (! $source) {
                $this->error('Choose a performance source for this business.');

                return self::FAILURE;
            }
            $result = DB::transaction(function () use ($source, $input, $import) {
                // Match the lock order of NativeImports when checking for overlapping campaigns.
                if ($this->option('schedule')) {
                    Customer::lockForUpdate()->findOrFail($source->customer_id);
                }
                $campaigns = $this->option('campaign');
                $result = $import->sync($source, $input['platform'], $campaigns, $input['from'], $input['to']);
                $result['scheduled'] = $this->option('schedule') && $result['changed'] + $result['unchanged'] > 0;
                if ($result['scheduled']) {
                    $campaigns = array_map('strtolower', $campaigns);
                    sort($campaigns);
                    app(NativeImports::class)->enable($source->refresh(), ['platform' => $input['platform'], 'campaigns' => $campaigns]);
                }

                return $result;
            });
        } catch (ValidationException $e) {
            $this->error($e->validator->errors()->first());

            return self::FAILURE;
        }

        $this->info("Saved {$result['changed']} daily revisions. {$result['unchanged']} unchanged.");
        if ($result['scheduled']) {
            $this->info('Scheduled future imports.');
        }
        if ($result['missing']) {
            $this->warn('Missing campaign data. Skipped '.implode(', ', $result['missing']).'.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
