<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\Pages\MonitorSettings;
use App\Services\AgentWork\Pages\PublicPage;
use App\Services\AgentWork\Pages\TagJourney;
use App\Services\GTM\GTMDetectionService;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\DomCrawler\Crawler;

final class TagManager implements RunnableAgent
{
    public function __construct(private readonly GTMDetectionService $detector) {}

    public function actions(): array
    {
        return ['inspect'];
    }

    public function settings(array $input): array
    {
        if (! empty($input['monitor'])) {
            return MonitorSettings::validate($input, 'tag_manager');
        }

        $settings = Validator::make($input, [
            'url' => PublicPage::rules(),
            'container_id' => ['nullable', 'string', 'max:40', 'regex:/^(GTM|GT)-[A-Z0-9]+$/iD'],
        ])->validate();

        return ['url' => $settings['url'], 'container_id' => strtoupper($settings['container_id'] ?? '')];
    }

    public function target(array $settings): string
    {
        return $settings['url'];
    }

    public function run(AgentHire $hire, AgentWorkItem $item): array
    {
        $source = $this->source($hire, PublicPage::fetch($hire->settings['url']));
        $scripts = $source['scripts'];

        $report = [
            'title' => 'Tag installation check',
            'summary' => 'This inspection checks public HTML only. Events, consent behaviour and container publishing remain unverified.',
            'metrics' => [
                ['label' => 'Tag IDs', 'value' => (string) count($source['all'])],
                ['label' => 'Script IDs', 'value' => $scripts ? implode(', ', array_slice($scripts, 0, 5)) : 'None seen'],
                ['label' => 'Repeated IDs', 'value' => (string) count($source['duplicates'])],
            ],
            'findings' => array_values($source['findings']),
        ];

        return empty($hire->settings['invited']) ? $report
            : app(ReportKnowledge::class)->apply($hire, $report, ['scripts' => $scripts]);
    }

    public function inspectPage(AgentHire $hire, PublicPage $page, ?string $requestedUrl = null): array
    {
        $source = $this->source($hire, $page);
        $issues = [];
        foreach ($source['findings'] as $code => $finding) {
            if ($finding['severity'] !== 'good') {
                $issues[] = ['code' => $code] + $finding;
            }
        }
        $journey = TagJourney::inspect($hire->settings, $page->url, $requestedUrl ?? $page->url);

        return [
            'issues' => [...$issues, ...$journey['issues']],
            'checks' => ['tag_installation', 'tag_duplicates', 'tag_multiple_ids', 'tag_fallback', ...$journey['checks']],
            'scripts' => array_slice($source['scripts'], 0, 8),
            'runtime' => $journey['runtime'],
            'runtime_tested' => $journey['runtime_tested'],
        ];
    }

    private function source(AgentHire $hire, PublicPage $page): array
    {
        $document = new Crawler($page->html);
        $expected = $hire->settings['container_id'] ?? '';
        $scripts = [];
        $fallbacks = [];
        foreach ($document->filter('script, noscript iframe') as $element) {
            if (! $element instanceof \DOMElement) {
                continue;
            }
            $src = $element->getAttribute('src');
            if ($src !== '' && ! preg_match('~^(?:https?:)?//(?:www\.)?googletagmanager\.com/~i', $src)) {
                continue;
            }
            if ($element->tagName === 'iframe') {
                foreach ($this->detector->detectAllContainers($src) as $id) {
                    if (strlen($id) <= 40) {
                        $fallbacks[] = $id;
                    }
                }

                continue;
            }
            // Ignore examples and data blocks such as JSON-LD.
            $type = strtolower(trim(explode(';', $element->getAttribute('type'))[0]));
            if (in_array($type, ['', 'module', 'text/javascript', 'application/javascript'], true)) {
                array_push($scripts, ...$this->scriptIds($src !== '' ? $src : $element->textContent));
            }
        }
        $all = array_values(array_unique(array_merge($scripts, $fallbacks)));
        if (! $all) {
            $page->readableDocument();
        }
        $found = $expected !== '' ? in_array($expected, $scripts, true) : (bool) $scripts;
        $subject = $expected !== '' ? $expected : 'A Google tag script';
        $findings = ['tag_installation' => [
            'title' => $found ? 'Tag script found' : 'Tag script not found',
            'detail' => $found ? "{$subject} appears in the page source." : "{$subject} could not be identified in the page source.",
            'recommendation' => $found
                ? 'Use Tag Assistant to preview consent and confirm a test event arrives once at its destination.'
                : 'Check the published template and any consent loader. Confirm the expected container in Tag Assistant before adding another script.',
            'severity' => $found ? 'good' : 'warning',
        ]];

        $duplicates = array_keys(array_filter(array_count_values($scripts), fn ($count) => $count > 1));
        if ($duplicates) {
            $findings['tag_duplicates'] = [
                'title' => 'Repeated tag scripts', 'severity' => 'warning',
                'detail' => 'Multiple script elements reference '.implode(', ', array_slice($duplicates, 0, 5)).'.',
                'recommendation' => 'Compare the theme, plugins and consent loader for duplicate installs. Confirm duplicate events before removing any script.',
            ];
        }
        if (count($all) > 1) {
            $findings['tag_multiple_ids'] = [
                'title' => 'Several tag IDs', 'severity' => 'info',
                'detail' => 'The source references '.implode(', ', array_slice($all, 0, 8)).'.',
                'recommendation' => 'Map each ID to its intended destination and confirm that one event does not reach the same property twice.',
            ];
        }
        $fallbackOnly = array_diff(array_unique($fallbacks), $scripts);
        if ($fallbackOnly) {
            $findings['tag_fallback'] = [
                'title' => 'Fallback without a matching script', 'severity' => 'warning',
                'detail' => 'Only the noscript fallback was visible for '.implode(', ', array_slice($fallbackOnly, 0, 5)).'.',
                'recommendation' => 'Check that the head script and body fallback belong to the same container.',
            ];
        }

        $scripts = array_values(array_unique($scripts));

        return compact('findings', 'scripts', 'all', 'duplicates');
    }

    /** Each script counts once, including Google's stock loader which appends its ID at runtime. */
    private function scriptIds(string $source): array
    {
        $ids = $this->detector->detectAllContainers($source);
        if (str_contains($source, 'googletagmanager.com/gtm.js?id=')
            && preg_match('/[\'"]script[\'"]\s*,\s*[\'"][^\'"]+[\'"]\s*,\s*[\'"](GTM-[A-Z0-9]+)[\'"]/i', $source, $loader)) {
            $ids[] = strtoupper($loader[1]);
        }
        if (preg_match('~googletagmanager\.com/gtag/js\?id=((?:GT|G|AW)-[A-Z0-9]+)~i', $source, $direct)) {
            $ids[] = strtoupper($direct[1]);
        }

        return array_values(array_unique(array_filter($ids, fn ($id) => strlen($id) <= 40)));
    }
}
