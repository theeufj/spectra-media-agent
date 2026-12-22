<?php

namespace App\Console\Commands;

use App\Models\AgentSource;
use App\Services\AgentWork\HubSpotImport;
use App\Services\AgentWork\NativeImports;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SyncAgentHubSpot extends Command
{
    protected $signature = 'agents:sync-hubspot
        {business : Business UUID}
        {source : Active provider source UUID}
        {from : First closed business day (YYYY-MM-DD)}
        {to : Last closed business day (YYYY-MM-DD)}
        {--confirm-removals : Allow previously imported deals to disappear after verifying the change and CRM access}
        {--schedule : Enable recurring reads for this source after a successful import}';

    protected $description = 'Import HubSpot closedwon deals into the agent workspace without uploading conversions';

    public function handle(HubSpotImport $import): int
    {
        try {
            $input = Validator::make($this->arguments(), [
                'business' => ['required', 'uuid'], 'source' => ['required', 'uuid'],
                'from' => ['required', 'string'], 'to' => ['required', 'string'],
            ])->validate();
            $source = AgentSource::where('uuid', $input['source'])
                ->whereHas('customer', fn ($query) => $query->where('uuid', $input['business']))->first();
            if (! $source) {
                $this->error('Choose a provider for this business.');

                return self::FAILURE;
            }
            $result = $import->sync($source, $input['from'], $input['to'], $this->option('confirm-removals'));
            if ($this->option('schedule')) {
                app(NativeImports::class)->enable($source->refresh(), []);
            }
        } catch (ValidationException $error) {
            $this->error($error->validator->errors()->first());

            return self::FAILURE;
        }

        $this->info("Saved {$result['changed']} daily revisions. {$result['unchanged']} unchanged.");

        return self::SUCCESS;
    }
}
