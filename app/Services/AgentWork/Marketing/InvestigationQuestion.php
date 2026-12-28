<?php

namespace App\Services\AgentWork\Marketing;

/** Match the owner's words locally. Only a known goal can select a team. */
final class InvestigationQuestion
{
    public function goal(string $question): ?string
    {
        $text = trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(str_replace(["'", '’'], '', $question))));
        $mentions = static fn (string $pattern): bool => preg_match('/\b(?:'.$pattern.')\b/', $text) === 1;

        // Explicit requests for existing evidence should only use the read tools.
        if ($mentions('read only|(?:only |just )?(?:use|read|show|summarise|summarize) (?:\w+ ){0,3}(?:existing|saved|latest|last) (?:\w+ ){0,2}(?:reports?|results?|data|briefs?)')
            || $mentions('(?:dont|do not|never|without|no) (?:\w+ ){0,3}(?:run|runs|running|start|starting|refresh|refreshing|trigger|triggering|credits?|new work)')
            || $mentions('(?:existing|saved|latest) (?:\w+ ){0,2}(?:reports?|results?|data) only')) {
            return null;
        }

        // Decline operational instructions instead of starting a report as a side effect.
        $edit = $mentions('(?:change|edit|set|update|adjust|double|raise|lower|increase|decrease|cut|reduce) (?:\w+ ){0,4}(?:bids?|budgets?|spend|ads?|campaigns?)');
        if ($mentions('publish|send|email customers|message customers|launch|deploy|pause|unpause|resume|activate|delete|remove|approve|export')
            || $mentions('(?:create|switch on|switch off|start|stop) (?:\w+ ){0,4}(?:campaigns?|ads?(?! copy| creative| headline))|spend [0-9]+')
            || ($edit && ! $mentions('should|would|why|how|recommend'))) {
            return null;
        }

        if ($mentions('across (?:all |the )?(?:seven |7 |ten |10 )?agents|whole marketing team|all (?:seven |7 |ten |10 )?(?:marketing )?agents')) {
            return 'overview';
        }

        if ($mentions('revenue attribution|ad costs?|net (?:revenue|sales)|refunds?|return on ad spend|matched sales|ad (?:spend|revenue)')) {
            return 'acquisition';
        }
        if ($mentions('crm|hubspot|pipeline|follow ups?|overdue deals?|lead age|no shows?')) {
            return 'conversion';
        }
        if ($mentions('editorial|blog posts?|content brief|website content')) {
            return 'visibility';
        }
        if ($mentions('social calendar|social posts?|instagram posts?|facebook posts?|social media|content calendar')) {
            return 'creative';
        }

        // Specific diagnostic and copy questions often mention the desired outcome too.
        if ($mentions('onboarding|invitation accepted|business setup complete|source connected|report viewed|connecting (?:a |their )?(?:data )?sources?')
            || $mentions('funnels?|drop(?:ped|ping)? (?:offs?|out)|dropoffs?|abandon(?:ment|ed|ing)?|checkout|check out (?:page|step)|friction|rage clicks?')
            || $mentions('tracking|gtm|tag manager|tags? (?:firing|missing|loading)|pixels?|clarity|key events?|duplicate events?')) {
            return 'conversion';
        }
        if ($mentions('creatives?|ad copy|copywriting|headlines?|messaging|ctas?|calls? to action|ad variants?')
            || $mentions('(?:which|what|test|compare|ad|our|new) (?:messages?|offers?|copy)|a b test(?:ing)?')) {
            return 'creative';
        }

        $paid = $mentions('ads?|advertising|paid (?:search|social|media|traffic|channels?)|ppc|campaigns?|spend|budgets?|bids?');
        $search = $mentions('seo|search console|organic|search visibility|search results|google search|keywords?|search impressions|indexing|backlinks?|search rankings?|search engine')
            || $mentions('rank(?:s|ing|ings|ed)?|outrank(?:s|ing|ed)?|competitors?|competition|find us|show up on google');

        // Comparing channel yields needs paid and organic data even when the KPI is conversions.
        if (($paid && $search) || $mentions('channels?|traffic sources?|which sources?|acquisition|roas|cpa|cpc|cac|cost per (?:lead|conversion|click)')
            || $mentions('where (?:\w+ ){0,5}(?:leads|sales|conversions|customers) (?:come|coming) from')) {
            return 'acquisition';
        }
        if ($search) {
            return 'visibility';
        }
        if ($mentions('conversions?|converting|cvr|leads?|sales|bookings?|purchases?|sign ?ups?|enquiries|inquiries')
            || $mentions('(?:customers?|visitors?|clicks?|users?|traffic) (?:\w+ ){0,2}convert(?:ed|s)?')
            || $mentions('ga4|google analytics|analytics events?')) {
            return 'conversion';
        }
        if ($paid || $mentions('(?:site|website|web|more|less) traffic|traffic (?:up|down|dropped|fell|increased|growth)|click through rate|ctr')) {
            return 'acquisition';
        }

        // The largest team is reserved for an explicit, general review.
        if ($mentions('marketing (?:priorities|overview|performance|review|strategy|opportunities)|(?:how is|hows) (?:our|my) marketing')
            || $mentions('what should (?:i|we) (?:work on|tackle|do|fix|focus on) (?:first|next)$')
            || $mentions('(?:what should (?:i|we) prioriti[sz]e|what are (?:our|my) (?:top )?priorities)(?: this (?:week|month|quarter))?$')) {
            return 'overview';
        }

        return null;
    }
}
