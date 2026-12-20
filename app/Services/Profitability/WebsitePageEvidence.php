<?php

namespace App\Services\Profitability;

use Dom\HTMLDocument;

/** The inspected page's own text. Never copy markup, form values or link targets into the report. */
final class WebsitePageEvidence
{
    private const SKIP = 'script,style,noscript,template,iframe,svg,form,dialog,blockquote,nav,aside,footer,'
        .'[hidden],[aria-hidden="true" i],[role="navigation"],[inert],.hidden,.sr-only,.visually-hidden,'
        .'[style*="display:none" i],[style*="display: none" i],[style*="visibility:hidden" i],[style*="visibility: hidden" i],'
        .'[id*="example" i],[class*="example" i],[id*="sample" i],[class*="sample" i],[class*="testimonial" i]';

    /**
     * Consumes the primary document after link discovery. Do not mix in content from other pages.
     *
     * @return array{headline:?string,description:?string,cta:?string,tasks:list<string>,business:?string}
     */
    public function extract(?HTMLDocument $page, array $suggestions): array
    {
        $result = [
            'headline' => null,
            'description' => null,
            'cta' => null,
            'tasks' => count($suggestions['products']) === 1 ? $suggestions['services'] : [],
            'business' => $suggestions['business'],
        ];
        if (! $page) {
            return $result;
        }

        foreach ($page->querySelectorAll(self::SKIP) as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach ($page->querySelectorAll('br') as $break) {
            $break->replaceWith(' ');
        }

        $heading = $page->querySelector('main h1') ?? $page->querySelector('h1');
        if ($heading) {
            $result['headline'] = $this->text($heading->textContent, 140);
            $hero = $heading->closest('section,article,main,body');
            $afterHeading = false;
            foreach ($hero?->querySelectorAll('h1,h2,h3,p,a[href],button') ?? [] as $node) {
                if (! $afterHeading) {
                    $afterHeading = $node === $heading;

                    continue;
                }
                if (in_array($node->localName, ['h1', 'h2', 'h3'], true)) {
                    break;
                }
                if ($node->localName === 'p') {
                    $result['description'] ??= $this->text($node->textContent, 280);
                } elseif (! $result['cta']) {
                    $label = $this->text($node->textContent, 60);
                    if ($label && preg_match('/^(?:try|start|get|shop|buy|book|request|schedule|call|contact|ask|speak|talk|see|watch|view|show|learn|read|explore|download|join|sign up|register|order|find|check|compare|add)\b/iu', $label)) {
                        $result['cta'] = $label;
                    }
                }
                if ($result['description'] && $result['cta']) {
                    break;
                }
            }
        }
        $result['description'] ??= $this->text($page->querySelector('head meta[name="description" i]')?->getAttribute('content'), 280);

        return $result;
    }

    private function text(?string $value, int $limit): ?string
    {
        $text = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', (string) $value));
        if (mb_strlen($text) > $limit || ! preg_match('/\p{L}/u', $text)
            || preg_match('~[<>@]|://|[\w.-]+=\S+|[\w-]{40,}~u', $text)) {
            return null;
        }

        return $text;
    }
}
