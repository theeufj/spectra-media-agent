<?php

namespace App\Http\Controllers;

use App\Mail\ConsultationReceived;
use App\Models\ConsultationRequest;
use App\Rules\CloudflareTurnstile;
use App\Services\Commercial\ServiceCatalogue;
use App\Services\Commercial\Website;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ConsultationController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        abort_unless(Website::available($request), 404);
        $rules = [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['bail', 'required', 'string', 'max:254', 'email'],
            'business' => ['required', 'string', 'max:160'],
            'service' => ['nullable', 'string', Rule::in(array_keys(ServiceCatalogue::SERVICES))],
            'preferred_time' => ['nullable', 'string', 'max:160'],
            'message' => ['required', 'string', 'max:2000'],
        ];
        if (CloudflareTurnstile::enabled()) {
            $rules['cf_turnstile_response'] = ['bail', 'required', 'string', 'max:2048', new CloudflareTurnstile('consultation')];
        }
        $validator = Validator::make($request->all(), $rules, [
            'cf_turnstile_response.required' => 'Please complete the security check.',
        ]);
        // Inertia retains the form in the browser. Only flash errors, never the enquiry or verification token.
        if (! $request->expectsJson() && $validator->fails()) {
            return to_route('commercial.consultation')->withErrors($validator);
        }

        $entry = ConsultationRequest::create(['details' => Arr::except($validator->validated(), ['cf_turnstile_response'])]);
        $this->notifyTeam($entry);

        return to_route('commercial.consultation')
            ->with('success', 'Your consultation request is in. We’ll email you to arrange a time.');
    }

    private function notifyTeam(ConsultationRequest $entry): void
    {
        $recipients = explode(',', strtolower((string) config('mail.consultation_recipients')));
        foreach (array_unique(array_map('trim', $recipients)) as $address) {
            if ($address === '') {
                continue;
            }
            if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                report(new \InvalidArgumentException('Invalid consultation notification address in mail configuration.'));

                continue;
            }

            // The inbox is authoritative. A queue outage must not lose the enquiry,
            // invite a duplicate submission, or stop delivery to the next recipient.
            try {
                Mail::queue(new ConsultationReceived($entry, $address));
            } catch (\Throwable $queueFailure) {
                report($queueFailure);
                try {
                    Mail::send(new ConsultationReceived($entry, $address));
                } catch (\Throwable $sendFailure) {
                    report($sendFailure);
                }
            }
        }
    }

    public function index(Request $request): Response
    {
        $this->verifyOperator($request);
        $status = $request->query('status', 'pending');
        abort_unless(in_array($status, ['pending', 'contacted'], true), 404);
        $query = ConsultationRequest::query();
        if ($status === 'contacted') {
            $query->whereNotNull('contacted_at')->latest('contacted_at');
        } else {
            $query->whereNull('contacted_at');
        }
        $page = $query->latest('id')->simplePaginate(20)->appends(['status' => $status]);

        return Inertia::render('Agents/Consultations', [
            'status' => $status,
            'requests' => $page->getCollection()->map(function (ConsultationRequest $entry) {
                $data = $entry->details;

                return [
                    'id' => $entry->id, 'created_at' => $entry->created_at, 'contacted_at' => $entry->contacted_at,
                    'name' => $data['name'], 'email' => $data['email'], 'business' => $data['business'],
                    'service' => ServiceCatalogue::SERVICES[$data['service'] ?? '']['name'] ?? null,
                    'preferred_time' => $data['preferred_time'] ?? null, 'message' => $data['message'],
                ];
            }),
            'previous' => $page->previousPageUrl(),
            'next' => $page->nextPageUrl(),
        ]);
    }

    public function contacted(Request $request, int $id): RedirectResponse
    {
        $this->verifyOperator($request);
        // The first response stays on record if two admins have the same request open.
        $changed = ConsultationRequest::whereKey($id)->whereNull('contacted_at')
            ->update(['contacted_at' => now(), 'contacted_by' => $request->user()->id]);
        abort_unless($changed || ConsultationRequest::whereKey($id)->exists(), 404);

        return to_route('admin.agents.consultations.index')
            ->with('success', $changed ? 'Marked as contacted.' : 'Already marked as contacted.');
    }

    private function verifyOperator(Request $request): void
    {
        abort_if($request->user()->banned_at || $request->session()->has('impersonate_user_id'), 403);
    }
}
