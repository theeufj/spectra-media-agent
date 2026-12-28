<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use App\Services\AgentWork\Connectors\BusinessFeeds;
use App\Services\AgentWork\RevenueAttribution;
use App\Services\AgentWork\SourceLedger;
use App\Services\AgentWork\SourceRows;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Private checks only. No snapshots, work items, sharing decisions or control totals are saved. */
final class AgentFeedCheckController extends Controller
{
    private const MEASURES = [
        'website' => ['enquiries', 'bookings'],
        'provider' => ['pending', 'cancelled', 'orders', 'gross_cents', 'refunded_cents', 'net_cents'],
        'performance' => ['spend_cents'],
    ];

    public function __construct(private readonly AgentTools $tools) {}

    public function sample(Request $request, Customer $customer): JsonResponse
    {
        $this->requireOwner($request, $customer);
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in([...array_keys(self::MEASURES), 'booking_day'])],
            'sample' => 'required|string',
        ]);
        abort_if(strlen($data['sample']) > SourceRows::MAX_BYTES, 413);
        if ($data['kind'] === 'booking_day') {
            [$day, $revision, $currency, $sales, $events] = SourceRows::decodeBookingDay($data['sample']);
            SourceLedger::validateDay($customer, $day, $revision);
            $provider = count(SourceRows::validate('provider', $sales));
            $website = count(SourceRows::validate('website', $events));

            return response()->json(compact('day', 'revision', 'currency', 'provider', 'website'))->header('Cache-Control', 'private, no-store');
        }

        [$day, $revision, $rows] = SourceRows::decodeDay($data['sample']);
        SourceLedger::validateDay($customer, $day, $revision);
        $count = count(SourceRows::validate($data['kind'], $rows));

        return response()->json(compact('day', 'revision', 'count'))->header('Cache-Control', 'private, no-store');
    }

    public function compare(Request $request, Customer $customer, BusinessFeeds $feeds, RevenueAttribution $attribution): JsonResponse
    {
        $this->requireOwner($request, $customer);
        $zone = $customer->timezone ?: 'UTC';
        $data = $request->validate([
            'version' => 'required|string|max:64',
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:1970-01-07', 'before:'.now($zone)->toDateString()],
            'currency' => ['required', 'string', 'size:3'],
            'measure' => ['required', 'string', Rule::in(array_merge(...array_values(self::MEASURES)))],
            'control' => 'nullable|string|max:18',
            'feeds' => 'prohibited',
        ]);

        $end = $data['end'];
        $start = CarbonImmutable::parse($end, $zone)->subDays(6)->toDateString();
        try {
            // A concurrent replacement of the grant or correction of a source day waits for this snapshot.
            $report = DB::transaction(fn () => $attribution->report(
                $customer, $feeds->selectedForReview($customer, $data['version']), $start, $end
            ));
        } catch (WorkUnavailable $e) {
            throw ValidationException::withMessages(['feeds' => $e->getMessage()]);
        }
        if ($report['currency'] !== $data['currency']) {
            throw ValidationException::withMessages(['currency' => 'Use the same currency as the saved feeds.']);
        }
        $measure = $data['measure'];
        $available = array_intersect_key(self::MEASURES, $report['selected']);
        if (! in_array($measure, array_merge(...array_values($available)), true)) {
            throw ValidationException::withMessages(['measure' => 'Choose a measure from a saved feed.']);
        }
        $totals = $report['totals'];
        $metrics = $report['metrics'];
        if (isset($report['selected']['provider'])) {
            foreach (['pending' => 'Pending records', 'cancelled' => 'Cancelled records'] as $key => $label) {
                $metrics[] = ['label' => $label, 'value' => isset($totals[$key]) ? number_format($totals[$key]) : 'Unknown'];
            }
        }
        if (isset($report['selected']['website'], $report['selected']['provider'])) {
            foreach (['enquiries' => 'Enquiries', 'bookings' => 'Bookings'] as $key => $name) {
                $linked = $totals['linked_'.$key];
                $metrics[] = ['label' => $name.' without an order', 'value' => $linked === null ? 'Unknown' : number_format($totals[$key] - $linked)];
                $metrics[] = ['label' => 'Orders without linked '.$key, 'value' => $linked === null ? 'Unknown' : number_format($totals['orders'] - $linked)];
            }
        }

        return response()->json(compact('start', 'end', 'metrics') + [
            'summary' => $report['summary'],
            'missing' => $report['missing'],
            'checked' => now()->toIso8601String(),
            'comparison' => isset($data['control'])
                ? $this->comparison($totals[$measure], $data['control'], $measure, $report['currency'])
                : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function requireOwner(Request $request, Customer $customer): void
    {
        $this->tools->requireOwner($request->user(), $customer);
        abort_unless(filled($customer->website), 404);
        // Avoid validation redirects that flash private inputs to the next page.
        abort_unless($request->expectsJson() && $request->isJson(), 415);
    }

    private function comparison(?int $actual, string $input, string $measure, string $currency): array
    {
        $money = str_ends_with($measure, '_cents');
        if (! preg_match($money ? '/^[0-9]{1,15}(?:\.[0-9]{1,2})?$/D' : '/^[0-9]{1,15}$/D', $input)) {
            throw ValidationException::withMessages(['control' => $money
                ? 'Enter a nonnegative total with up to two decimal places.'
                : 'Enter the number of records as a whole number.']);
        }
        $parts = explode('.', $input);
        $expected = $money ? 100 * (int) $parts[0] + (int) str_pad($parts[1] ?? '', 2, '0') : (int) $input;
        $format = static fn (int $value) => $money ? $currency.' '.PerformanceWindow::money($value) : number_format($value);

        return [
            'status' => $actual === null ? 'unknown' : ($actual === $expected ? 'match' : 'difference'),
            'control' => $format($expected),
            'observed' => $actual === null ? null : $format($actual),
            'difference' => $actual === null ? null : $format($actual - $expected),
        ];
    }
}
