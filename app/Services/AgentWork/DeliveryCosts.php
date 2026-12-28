<?php

namespace App\Services\AgentWork;

use App\Models\AgentDeliveryCost;
use App\Models\AgentWeeklyReview;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Private weekly ledger. Only the existing work log and owner review supply labour evidence. */
final class DeliveryCosts
{
    public static function rules(): array
    {
        $amount = ['present', 'nullable', 'string', 'regex:/^\d{1,7}(?:\.\d{1,2})?$/D'];
        $minutes = ['required', 'integer', 'between:0,500000'];

        return [
            'week' => 'required|date_format:Y-m-d',
            'version' => 'required|string|size:64',
            'delivery_costs' => 'required|array:client_review,client_other,client_setup,roles,recurring,setup',
            'delivery_costs.client_review' => $minutes,
            'delivery_costs.client_other' => $minutes,
            'delivery_costs.client_setup' => $minutes,
            'delivery_costs.roles' => 'required|array|list|min:1|max:20',
            'delivery_costs.roles.*' => 'required|array:name,rate,logged,extra,setup,development',
            'delivery_costs.roles.*.name' => 'required|string|max:60|distinct:ignore_case',
            'delivery_costs.roles.*.rate' => $amount,
            'delivery_costs.roles.*.logged' => $minutes,
            'delivery_costs.roles.*.extra' => $minutes,
            'delivery_costs.roles.*.setup' => $minutes,
            'delivery_costs.roles.*.development' => $minutes,
            'delivery_costs.recurring' => 'required|array:fee,tools,overhead',
            'delivery_costs.setup' => 'required|array:fee,tools,overhead',
            'delivery_costs.recurring.fee' => $amount,
            'delivery_costs.recurring.tools' => $amount,
            'delivery_costs.recurring.overhead' => $amount,
            'delivery_costs.setup.fee' => $amount,
            'delivery_costs.setup.tools' => $amount,
            'delivery_costs.setup.overhead' => $amount,
        ];
    }

    private function context(Customer $business, CarbonImmutable $week, ?AgentWeeklyReview $review, int $staff): array
    {
        $saved = AgentDeliveryCost::forCustomer($business)->where('week_start', $week->toDateString())->latest('revision')->first();
        $basis = [
            'customer' => $business->uuid, 'week' => $week->toDateString(), 'timezone' => $week->timezoneName,
            'currency' => $business->billingCurrency(), 'review' => $review?->revision, 'logged' => $staff,
        ];
        $revision = $saved->revision ?? 0;
        $version = hash('sha256', json_encode([$basis, $revision], JSON_THROW_ON_ERROR));

        return [$basis, $version, $saved];
    }

    public function page(Customer $business, CarbonImmutable $week, ?AgentWeeklyReview $review, int $staff): array
    {
        Gate::authorize('viewAny', AgentDeliveryCost::class);
        [$basis, $version, $saved] = $this->context($business, $week, $review, $staff);
        $sheet = $saved?->sheet;
        $stale = $sheet && $sheet['basis'] !== $basis;
        $currencyChanged = $sheet && $sheet['basis']['currency'] !== $basis['currency'];

        return [
            'url' => route('admin.agents.weekly-review.costs', $business),
            'currency' => $basis['currency'],
            'version' => $version,
            'values' => $sheet && ! $currencyChanged ? self::amounts($sheet['values'], false) : null,
            'summary' => $sheet && ! $stale ? self::summary($sheet['values'], $review !== null) : null,
            'warning' => match (true) {
                $currencyChanged => 'The business currency changed. Enter new amounts in '.$basis['currency'].'.',
                $stale => 'The review, time zone or work log changed. Reconcile the minutes and save again.',
                default => null,
            },
        ];
    }

    /** Called under the customer lock, shared with owner revisions. */
    public function save(User $admin, Customer $business, CarbonImmutable $week, ?AgentWeeklyReview $review, int $staff, array $data): void
    {
        Gate::forUser($admin)->authorize('create', AgentDeliveryCost::class);
        [$basis, $version, $saved] = $this->context($business, $week, $review, $staff);
        if ($data['version'] !== $version) {
            throw ValidationException::withMessages(['version' => 'This week changed. Reload it and check the minutes before saving.']);
        }

        $values = self::amounts($data['delivery_costs'], true);
        $roles = $values['roles'];
        if (array_sum(array_column($roles, 'logged')) !== $staff) {
            throw ValidationException::withMessages(['logged' => "Allocate exactly $staff logged minutes across the roles."]);
        }

        $reviewed = $review?->assessment;
        $other = $reviewed ? $reviewed['delivery'] + $reviewed['rework'] + $reviewed['upkeep'] : 0;
        if ($reviewed && ($values['client_review'] > $reviewed['review'] || $values['client_other'] > $other
            || array_sum(array_column($roles, 'extra')) + $values['client_other'] + $values['client_review'] !== $other + $reviewed['review']
            || array_sum(array_column($roles, 'setup')) + $values['client_setup'] !== $reviewed['setup'])) {
            throw ValidationException::withMessages(['roles' => 'Split the owner review between client and staff. Match recurring and setup minutes separately.']);
        }

        AgentDeliveryCost::create([
            'customer_id' => $business->id, 'user_id' => $admin->id, 'week_start' => $week->toDateString(),
            'revision' => ($saved->revision ?? 0) + 1,
            'sheet' => ['basis' => $basis, 'values' => $values],
        ]);
    }

    /** Store integer cents. Only the editor receives decimal strings. */
    private static function amounts(array $values, bool $toCents): array
    {
        $convert = fn ($value) => $value === null ? null : ($toCents
            ? PerformanceWindow::cents($value) : str_replace(',', '', PerformanceWindow::money($value)));
        foreach (['setup', 'recurring'] as $bucket) {
            foreach (['fee', 'tools', 'overhead'] as $key) {
                $values[$bucket][$key] = $convert($values[$bucket][$key] ?? null);
            }
        }
        foreach ($values['roles'] as $i => $row) {
            $values['roles'][$i]['rate'] = $convert($row['rate']);
            foreach (['logged', 'extra', 'setup', 'development'] as $key) {
                $values['roles'][$i][$key] = (int) $row[$key];
            }
        }
        foreach (['client_review', 'client_other', 'client_setup'] as $key) {
            $values[$key] = (int) $values[$key];
        }

        return $values;
    }

    private static function summary(array $values, bool $reviewed): array
    {
        $summary = ['roles' => []];
        foreach (['recurring', 'setup', 'development'] as $bucket) {
            $labour = 0;
            $minutes = 0;
            foreach ($values['roles'] as $i => $row) {
                $time = $bucket === 'recurring' ? $row['logged'] + $row['extra'] : $row[$bucket];
                $minutes += $time;
                $roleCost = $time && ! $row['rate'] ? null : intdiv($time * $row['rate'] + 30, 60);
                $summary['roles'][$i][$bucket] = $roleCost;
                $labour = $labour === null || $roleCost === null ? null : $labour + $roleCost;
            }
            $summary[$bucket] = ['minutes' => $minutes, 'labour' => $labour];
            if ($bucket === 'development') {
                continue;
            }
            ['fee' => $fee, 'tools' => $tools, 'overhead' => $overhead] = $values[$bucket];
            $cost = $labour !== null && $tools !== null && $overhead !== null ? $labour + $tools + $overhead : null;
            $profit = $cost !== null && $fee > 0 && ($bucket === 'setup' || $reviewed) ? $fee - $cost : null;
            $summary[$bucket] += [
                'cost' => $cost, 'profit' => $profit,
                'marginBps' => $profit === null ? null : intdiv($profit * 10000, $fee),
                'belowFloor' => $profit === null ? null : $profit * 100 < $fee * 60,
            ];
        }

        return $summary;
    }
}
