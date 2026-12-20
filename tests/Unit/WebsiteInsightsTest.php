<?php

namespace Tests\Unit;

use App\Services\Profitability\WebsiteInsights;
use PHPUnit\Framework\TestCase;

class WebsiteInsightsTest extends TestCase
{
    public function test_software_uses_the_product_title_and_capabilities_not_example_customer_work_or_locale(): void
    {
        $result = (new WebsiteInsights)->extract(<<<'HTML'
            <title>Sales agent for Outlook | Quotes and follow-ups | FollowForth</title>
            <meta property="og:locale" content="en_AU">
            <script type="application/ld+json">{"@graph":[
                {"@type":"Organization","name":"FollowForth"},
                {"@type":"WebApplication","name":"FollowForth","description":
                    "Prepare Outlook replies, quotes and proposals using approved business prices and track sales follow-ups without a CRM."}
            ]}</script>
            <h1>Less time quoting.</h1>
            <a href="/demo/quote/cleaning"><span data-product>Office cleaning</span> quote</a>
            <section id="examples"><h2>Our products</h2><h3>Workshops</h3><p>Serving London</p></section>
            HTML);

        $this->assertSame([
            'business' => 'FollowForth',
            'products' => ['Sales agent for Outlook'],
            'services' => ['Prepare Outlook replies, quotes and proposals', 'Track sales follow-ups'],
            'locations' => [],
        ], $result);
    }

    public function test_ai_qualifier_uses_the_main_product_capability_without_replacing_the_agent_or_integration(): void
    {
        $result = (new WebsiteInsights)->extract(<<<'HTML'
            <title>Sales agent for Outlook | Quotes and follow-ups | FollowForth</title>
            <script type="application/ld+json">{"@graph":[
                {"@type":"Organization","name":"FollowForth"},
                {"@type":"WebApplication","name":"FollowForth","description":
                    "Prepare Outlook replies, quotes and proposals using approved prices and track sales follow-ups without a CRM."}
            ]}</script>
            <h1>Less time quoting. More time winning work.</h1>
            <nav><a href="/ai-quoting-software">AI quoting software</a><a href="/skills">Free AI skills</a></nav>
            HTML);

        $this->assertSame(['AI sales agent for Outlook'], $result['products']);
        $this->assertSame(['Prepare Outlook replies, quotes and proposals', 'Track sales follow-ups'], $result['services']);
    }

    public function test_an_ai_link_in_a_different_category_or_example_does_not_relabel_an_application(): void
    {
        $result = (new WebsiteInsights)->extract(<<<'HTML'
            <title>Booking assistant for gyms | Fit</title>
            <meta property="og:site_name" content="Fit">
            <script type="application/ld+json">{"@type":"SoftwareApplication","name":"Fit"}</script>
            <h1>Easy class scheduling</h1>
            <nav>
                <a href="/newsletter">AI newsletter software</a>
                <a href="//other.example/scheduler">AI scheduling app</a>
                <a href="/samples" hidden>AI scheduling assistant</a>
                <a href="/skills">Free AI skills</a>
            </nav>
            HTML);

        $this->assertSame(['Booking assistant for gyms'], $result['products']);
    }

    public function test_explicit_application_description_preserves_acronyms_and_existing_ai_qualifiers(): void
    {
        $insights = new WebsiteInsights;
        $application = <<<'HTML'
            <script type="application/ld+json">{"@type":"SoftwareApplication","description":"An AI-powered CRM assistant for Teams."}</script>
            HTML;

        foreach (['CRM assistant for Teams', 'AI CRM assistant for Teams'] as $headline) {
            $this->assertSame(['AI CRM assistant for Teams'], $insights->extract("<title>$headline</title>".$application)['products']);
        }
    }

    public function test_catalogues_and_named_service_areas_take_priority_over_the_registered_address(): void
    {
        $result = (new WebsiteInsights)->extract(<<<'HTML'
            <script type="application/ld+json">{"@graph":[
                {"@type":"LocalBusiness","name":"Cloud Plumbing",
                 "areaServed":[{"@type":"City","name":"Sydney"},{"@id":"#north"},"SYDNEY"],
                 "address":{"streetAddress":"13 Example Ave","addressLocality":"Adelaide"},
                 "hasOfferCatalog":{"itemListElement":[
                     {"@type":"Offer","itemOffered":{"@type":"Service","name":"Leak repairs"}},
                     {"@type":"Offer","itemOffered":{"@type":"Service","serviceType":["Drain clearing","Leak repairs"]}},
                     {"@type":"Offer","itemOffered":{"@type":["https://schema.org/Product"],"name":"Rainwater tanks"}}
                 ]}},
                {"@id":"#north","@type":"City","name":"Newcastle"},
                {"@type":"Person","name":"Reviewer","address":{"addressLocality":"London"}}
            ]}</script>
            <span itemprop="addressLocality">Adelaide</span>
            HTML);

        $this->assertSame('Cloud Plumbing', $result['business']);
        $this->assertSame(['Rainwater tanks'], $result['products']);
        $this->assertSame(['Leak repairs', 'Drain clearing'], $result['services']);
        $this->assertSame(['Sydney', 'Newcastle'], $result['locations']);
    }

    public function test_plain_html_links_headings_and_explicit_coverage_are_supported(): void
    {
        $result = (new WebsiteInsights)->extract(<<<'HTML'
            <meta property="og:site_name" content="Violet &amp; Co">
            <nav><a href="/collections/garden">Garden tools</a><a href="/services/safety">Safety checks</a></nav>
            <section><h2>Our services</h2><h3>Blade sharpening</h3>
            <a href="/services/sharpen">Learn more</a><h3>Tool hire</h3></section>
            <section><h2>Products</h2><ul><li>Pruning shears</li><li>Garden tools</li></ul></section>
            <section><p>Proudly serving Perth, Fremantle and North Beach.</p></section>
            <footer><a href="/privacy">Privacy</a></footer>
            HTML);

        $this->assertSame('Violet & Co', $result['business']);
        $this->assertSame(['Garden tools', 'Pruning shears'], $result['products']);
        $this->assertSame(['Safety checks', 'Blade sharpening', 'Tool hire'], $result['services']);
        $this->assertSame(['Perth', 'Fremantle', 'North Beach'], $result['locations']);
    }

    public function test_addresses_only_suggest_a_locality_and_microdata_can_name_an_offer(): void
    {
        $result = (new WebsiteInsights)->extract(<<<'HTML'
            <script type="application/ld+json">{"@type":"Dentist","name":"So bright",
                "address":{"streetAddress":"2 Market Lane","postalCode":"1234","addressLocality":"Montréal"}}</script>
            <section itemscope itemtype="https://schema.org/Service"><h1 itemprop="name">Teeth whitening</h1></section>
            HTML);

        $this->assertSame(['Teeth whitening'], $result['services']);
        $this->assertSame(['Montréal'], $result['locations']);
    }

    public function test_malformed_or_ambiguous_pages_never_supply_guesses_or_untrusted_markup(): void
    {
        $insights = new WebsiteInsights;
        $empty = ['business' => null, 'products' => [], 'services' => [], 'locations' => []];
        $this->assertSame($empty, $insights->extract(''));
        $this->assertSame($empty, $insights->extract(<<<'HTML'
            <title>Welcome</title><meta property="og:locale" content="fr_FR">
            <script type="application/ld+json">invalid_json</script>
            <script type="application/ld+json">[
                {"@type":"Service","name":"<img src=x onerror=alert()>","areaServed":[{"name":[]},false]},
                {"@type":"Product","name":["Unexpected array"]},
                {"@type":"BlogPosting","author":{"@type":"Person","address":{"addressLocality":"Belfast"}}}
            ]</script>
            <script>document.write("<a href='/services/dentist'>Dental care</a>");</script>
            <h1>We help brilliant people succeed</h1>
            <blockquote><a href="/locations/tokyo">Tokyo</a></blockquote>
            <li hidden><a href="/services/obsolete">Out of date product</a></li>
            HTML));
    }

    public function test_no_more_than_eight_distinct_short_labels_are_returned_per_group(): void
    {
        $html = '<h2>Products</h2><h3>'.str_repeat('a', 120).'</h3>';
        foreach (range(1, 20) as $item) {
            $html .= "<h3>Item $item</h3>";
        }
        $result = (new WebsiteInsights)->extract($html);
        $this->assertCount(8, $result['products']);
        $this->assertSame('Item 1', $result['products'][0]);
        $this->assertSame('Item 8', $result['products'][7]);
    }
}
