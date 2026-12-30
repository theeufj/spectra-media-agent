<?php

namespace App\Http\Controllers;

use App\Services\Commercial\Website;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class CommercialController extends Controller
{
    public function services(Request $request): Response
    {
        abort_unless(Website::available($request), 404);

        return Inertia::render('Commercial/Services', Website::page(
            'Marketing services', 'What do you want to improve?',
            'Start with a tracking audit, connect your AI assistant or bring a marketing workflow in-house. Explore what each project involves and what you’ll receive.',
            $request->getPathInfo(), 'CollectionPage'
        ));
    }

    public function service(Request $request, Website $website, string $slug): Response
    {
        abort_unless(Website::available($request), 404);
        $service = $website->service($slug);

        return Inertia::render('Commercial/Service', Website::page(
            $service['name'], $service['heading'], $service['summary'], $service['url'], 'Service'
        ) + ['service' => $service]);
    }

    public function agents(Request $request, Website $website): Response
    {
        abort_unless(Website::available($request), 404);

        return Inertia::render('Commercial/Agents', Website::page(
            'Meet our agents', 'Meet your marketing agents',
            'See how the Marketing Manager and ten specialists work together. Start with one agent or combine several to investigate a question across your tools.',
            $request->getPathInfo(), 'CollectionPage'
        ) + ['agents' => $website->agents()]);
    }

    public function consultation(Request $request): Response
    {
        abort_unless(Website::available($request), 404);
        $service = $request->query('service');

        return Inertia::render('Commercial/Consultation', Website::page(
            'Book a consultation', 'Book a consultation',
            'Tell us what you want to improve and when you’re available. We’ll email you to agree on a time and what to cover in the conversation.',
            $request->getPathInfo(), 'ContactPage'
        ) + ['interest' => is_string($service) && isset(Website::SERVICES[$service]) ? $service : '']);
    }
}
