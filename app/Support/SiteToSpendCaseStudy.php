<?php

namespace App\Support;

/** Unpublished draft. Keep out of the public guide catalogue and search exports. */
final class SiteToSpendCaseStudy
{
    /** @return array<string, string> */
    public static function article(): array
    {
        return [
            'slug' => 'google-ads-small-budget-test',
            'title' => 'Our A$154 Google Ads test spent A$3.95',
            'description' => 'A seven-day Google Search test earned 16 impressions and one click. See our ad copy, keyword changes and how we checked delivery before judging the offer.',
            'category' => 'Google Ads',
            'read_time' => '3 min read',
            'published' => '2026-12-12',
            'modified' => '2026-12-12',
            'content' => <<<'HTML'
<h2>Did the campaign reach enough people to judge the offer?</h2>
<p>No. We used Site to Spend to advertise our own free Google ad preview for seven days. Google reported 16 impressions, one click at A$3.95 and no conversions. That single click tells us very little about what a small business would pay for ongoing management.</p>
<p>We ran Google Search from 29 November to 5 December 2026, Sydney time. We set a total media budget of A$154, equivalent to A$22 a day over seven days. The subscription in the ad was priced in US dollars. All campaign costs below are in Australian dollars.</p>
<h2>What did we advertise?</h2>
<p>Our website lets a visitor <a href="https://sitetospend.com/#build-my-ads">preview a Search ad from their own website</a> before deciding whether to save it. We used that sequence to write these assets for the responsive search ad that received the click.</p>
<ul>
<li><strong>Headline</strong> “See Your Ad Before You Sign Up”</li>
<li><strong>Description</strong> “See a free Google ad draft written for your website. Sign up to save your ad.”</li>
<li><strong>Alternative description</strong> “Get a preview free. Google Ads management is US$99/month. Advertising spend is separate.”</li>
</ul>
<p>Google combines <a href="/blog/how-responsive-search-ads-work">responsive search ad assets</a>. The asset list alone cannot tell us which combination the visitor saw.</p>
<h2>What changed on 29 November?</h2>
<p>With owner approval, our campaign agent added three phrase-match keywords at an A$4.40 maximum cost per click. We wanted to test whether searches for an ad generator could reach people interested in a free draft. The total budget stayed at A$154.</p>
<table><caption>Google Ads keyword results for the seven days</caption>
<thead><tr><th scope="col">Keyword</th><th scope="col">Impressions</th><th scope="col">Clicks</th></tr></thead>
<tbody>
<tr><th scope="row">ad copy generator</th><td>0</td><td>0</td></tr>
<tr><th scope="row">ai ad generator</th><td>0</td><td>0</td></tr>
<tr><th scope="row">google ads for ecommerce</th><td>0</td><td>0</td></tr>
<tr><th scope="row">google advertising company</th><td>16</td><td>1</td></tr>
</tbody></table>
<p>The existing keyword “google advertising company” accounted for every impression. The only click came on 3 December. A keyword is the targeting rule in our account. It does not tell us exactly what someone typed.</p>
<h2>What would we check before spending more?</h2>
<ol>
<li><strong>Delivery.</strong> We used about 2.6% of the cap. Raising that cap alone would leave the keyword bids and targeting unchanged. Check the <a href="https://support.google.com/google-ads/answer/9208915?hl=en">Google Search delivery diagnostics</a> for eligibility, search volume and auction constraints. These results alone cannot isolate the cause.</li>
<li><strong>Intent.</strong> A person looking for an advertising company might want ongoing management. Someone looking for an ad generator may just want copy. Keep those groups separate and compare the number of actual previews and saved drafts for each.</li>
<li><strong>Measurement.</strong> Our website recorded five visible sessions carrying the campaign tag during those dates. None submitted a website. A tagged link can be opened repeatedly or shared. We cannot turn those five sessions into five paid clicks or identify which visit belonged to the click.</li>
</ol>
<p>For your own test, first <a href="/blog/how-conversion-tracking-works">check the conversion action</a>, then choose a <a href="/blog/google-ads-campaign-structure-mistakes">campaign structure that separates buyer needs</a>. Decide what would justify another test before increasing the budget.</p>
<p><strong>Sources and scope.</strong> Site to Spend’s own Google Ads campaign, keyword and ad reports, our dated change record and first-party session totals, reviewed 12 December 2026. This is one internal experiment. Results include no customer accounts and provide no forecast for another business.</p>
HTML,
        ];
    }
}
