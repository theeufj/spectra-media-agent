<?php

namespace App\Http\Controllers;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\StudioAsset;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\EditorialDrafts;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Creative\StudioContext;
use App\Services\Creative\StudioExports;
use App\Services\Creative\StudioFiles;
use App\Services\Creative\StudioImages;
use App\Services\Creative\StudioWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

final class CreativeStudioController extends Controller
{
    private const FILE = 'file|mimes:jpg,jpeg,png,webp|max:10240';

    public function __construct(
        private readonly StudioWorkspace $studio,
        private readonly StudioContext $context,
        private readonly StudioFiles $files,
    ) {}

    public function index(Request $request, Customer $customer, BusinessKnowledge $knowledge, EditorialDrafts $drafts): \Inertia\Response
    {
        $hire = $this->studio->access($request->user(), $customer);
        $data = $request->validate(['draft' => 'nullable|uuid']);
        $titles = $knowledge->titles($hire);
        $brand = $this->studio->brand($customer);
        $brand['logoUrl'] = $brand['logo_ref'] ? route('agents.studio.logo', [$customer, 'v' => substr(hash('sha256', $brand['logo_ref']), 0, 12)]) : null;
        unset($brand['logo_ref']);
        $assets = StudioAsset::forCustomer($customer)->where('agent_hire_id', $hire->id);
        $this->studio->expireStalled($hire);

        Inertia::encryptHistory();

        return Inertia::render('Agents/CreativeStudio', [
            'business' => $customer->only('name', 'uuid', 'website'),
            'contentUrl' => route('agents.content.index', $customer),
            'article' => fn () => isset($data['draft']) ? ['prompt' => $drafts->image($customer, $data['draft'])] : null,
            'workspaceUrl' => route('agents.workspace', $customer),
            'knowledgeUrl' => route('agents.knowledge.index', $customer),
            'modelLabel' => Str::headline(Str::after((string) config('ai.models.studio_image'), 'gemini-')),
            'brand' => $brand,
            'suggestions' => $request->session()->get('studio_suggestions.'.$customer->id),
            'formats' => StudioImages::formats(),
            'assets' => fn () => $assets->latest('id')->get()->map(fn (StudioAsset $asset) => $this->present($customer, $asset, $titles)),
            'quota' => fn () => $this->studio->quota($customer),
            'copy' => fn () => $this->context->copy($customer, $hire, $titles),
            'urls' => [
                'reviews' => route('agents.creative-reviews.index', $customer),
                'generate' => route('agents.studio.generate', $customer),
                'upload' => route('agents.studio.upload', $customer),
                'brand' => route('agents.studio.brand', $customer),
                'importBrand' => route('agents.studio.import', $customer),
                'brief' => route('agents.studio.brief', $customer),
            ],
        ]);
    }

    private function present(Customer $customer, StudioAsset $asset, Collection $titles): array
    {
        $ready = $asset->status === 'ready';
        $settings = $asset->settings;
        $args = [$customer, $asset];

        return [
            ...$asset->only(['uuid', 'format', 'status', 'kind', 'favourite', 'error']),
            'title' => $settings['title'], 'caption' => $settings['caption'] ?? '', 'prompt' => $settings['prompt'], 'parentUuid' => $asset->parent_uuid,
            'sources' => BusinessKnowledge::present($settings['knowledge_sources'] ?? [], $titles),
            'warning' => $settings['knowledge_warning'] ?? null,
            'approved' => $asset->approved_at !== null, 'createdAt' => $asset->created_at->toISOString(),
            'imageUrl' => $ready ? route('agents.studio.image', $args) : null,
            'thumbnailUrl' => $ready ? route('agents.studio.image', [...$args, 'thumbnail' => 1]) : null,
            'reviewUrl' => route('agents.studio.review', $args),
            'downloadUrl' => route('agents.studio.download', $args),
        ];
    }

    public function import(Request $request, Customer $customer): RedirectResponse
    {
        $this->studio->access($request->user(), $customer);
        try {
            $suggestions = $this->context->suggest($customer);
        } catch (WorkUnavailable $e) {
            throw ValidationException::withMessages(['studio' => $e->getMessage()]);
        }

        return $this->backToStudio($customer)->with('studio_suggestions', [$customer->id => $suggestions]);
    }

    public function brand(Request $request, Customer $customer): RedirectResponse
    {
        $this->studio->access($request->user(), $customer);
        $data = $request->validate([
            'name' => 'required|string|max:80', 'colour' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'voice' => 'nullable|string|max:1500', 'logo' => 'nullable|'.self::FILE, 'remove_logo' => 'sometimes|boolean',
        ]);
        try {
            $this->files->saveBrand($customer, $data, $request->file('logo')?->get());
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['logo' => $e->getMessage()]);
        }

        return $this->backToStudio($customer)->with('success', 'Brand kit saved.');
    }

    public function logo(Request $request, Customer $customer): Response
    {
        $this->studio->access($request->user(), $customer);
        $ref = $this->studio->brand($customer)['logo_ref'];
        abort_unless($ref, 404);

        return response($this->files->read($this->files->logo($customer->id, $ref)), 200, ['Content-Type' => 'image/png']);
    }

    public function brief(Request $request, Customer $customer, AgentTools $tools): RedirectResponse
    {
        $this->studio->access($request->user(), $customer);
        $data = $request->validate(['brief' => 'required|string|min:5|max:3000']);
        $tools->grant($request->user(), $customer, 'brief', 'brief', 'Approved copy brief', $data);

        return $this->backToStudio($customer);
    }

    public function generate(Request $request, Customer $customer): RedirectResponse
    {
        $this->studio->access($request->user(), $customer);
        $data = $request->validate([
            'prompt' => 'required|string|min:5|max:2500', 'title' => 'nullable|string|max:100',
            'count' => 'required|integer|min:1|max:3', 'parent_uuid' => 'nullable|uuid',
            'use_logo' => 'sometimes|boolean', 'format' => ['required', 'string', Rule::in(array_keys(StudioImages::formats()))],
        ]);
        $this->studio->queue($request->user(), $customer, $data);

        return $this->backToStudio($customer);
    }

    public function upload(Request $request, Customer $customer, StudioImages $images): RedirectResponse
    {
        $hire = $this->studio->access($request->user(), $customer);
        $data = $request->validate(['image' => 'required|'.self::FILE, 'title' => 'nullable|string|max:100']);
        $asset = new StudioAsset;
        $asset->customer_id = $customer->id;
        $asset->agent_hire_id = $hire->id;
        $asset->user_id = $request->user()->id;
        $asset->kind = 'upload';
        $asset->format = 'original';
        $asset->settings = ['title' => $data['title'] ?? 'Uploaded reference', 'prompt' => ''];
        try {
            $this->files->finish($asset, $images->normalise($request->file('image')->get()));
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['image' => $e->getMessage()]);
        }

        return $this->backToStudio($customer)->with('success', 'Reference saved.');
    }

    private function ready(Request $request, Customer $customer, StudioAsset $asset, string $ability = 'view'): AgentHire
    {
        $hire = $this->studio->access($request->user(), $customer);
        abort_unless($asset->customer_id === $customer->id && $asset->agent_hire_id === $hire->id && $asset->status === 'ready', 404);
        $this->authorize($ability, $asset);

        return $hire;
    }

    public function image(Request $request, Customer $customer, StudioAsset $asset): Response
    {
        $this->ready($request, $customer, $asset);

        return response($this->files->read($asset->path($request->boolean('thumbnail'))), 200, ['Content-Type' => 'image/jpeg']);
    }

    public function review(Request $request, Customer $customer, StudioAsset $asset): RedirectResponse
    {
        $this->ready($request, $customer, $asset, 'update');
        $data = $request->validate(['approved' => 'required_without:favourite|boolean', 'favourite' => 'required_without:approved|boolean']);
        $review = StudioAsset::forCustomer($customer)->whereKey($asset->id);
        $updates = isset($data['favourite']) ? ['favourite' => $request->boolean('favourite')] : [];
        if (isset($data['approved'])) {
            $approved = $request->boolean('approved');
            $updates['approved_at'] = $approved ? now() : null;
            $updates['approved_by'] = $approved ? $request->user()->id : null;
            // A withdrawal and reapproval in one second must invalidate the old preview.
            $review->increment('approval_version', 1, $updates);
        } else {
            $review->update($updates);
        }

        return $this->backToStudio($customer);
    }

    public function download(Request $request, Customer $customer, StudioAsset $asset, StudioImages $images, StudioExports $exports): Response
    {
        $hire = $this->ready($request, $customer, $asset);
        $data = $request->validate([
            'format' => ['sometimes', 'string', Rule::in(['original', 'pack', ...array_keys(StudioImages::formats())])],
            'overlay' => 'sometimes|boolean', 'headline' => 'nullable|string|max:30', 'cta' => 'nullable|string|max:18',
        ]);
        $format = $data['format'] ?? 'original';
        $pack = $format === 'pack';
        $brand = $this->studio->brand($customer);
        $overlay = ['overlay' => $request->boolean('overlay'), 'brand' => $brand['name'], 'colour' => $brand['colour'],
            'headline' => $data['headline'] ?? '', 'cta' => $data['cta'] ?? ''];
        abort_if($overlay['overlay'] && ! $request->isMethod('POST'), 405);
        $source = $this->files->read($asset->path());
        try {
            $bytes = match ($format) {
                'original' => $source,
                'pack' => $exports->pack($source, $overlay, $this->context->copy($customer, $hire)),
                default => $images->export($source, $format, $overlay),
            };
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['studio' => $e->getMessage()]);
        }
        $file = "studio-{$asset->uuid}-{$format}.".($pack ? 'zip' : 'jpg');

        return response($bytes, 200, [
            'Content-Type' => $pack ? 'application/zip' : 'image/jpeg',
            'Content-Disposition' => 'attachment; filename="'.$file.'"',
        ]);
    }

    private function backToStudio(Customer $customer): RedirectResponse
    {
        return redirect()->route('agents.studio.index', $customer);
    }
}
