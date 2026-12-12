<?php

namespace App\Console\Commands;

use App\Support\HelpArticles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class GenerateLlmsFull extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:generate-llms-full';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generates public/llms-full.txt containing the full context of marketing pages and blog articles for AI crawlers.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Generating llms-full.txt...');

        // The short index is the public offer. Use the same description in
        // the expanded copy so crawler documents agree on scope and billing.
        $content = File::get(public_path('llms.txt'))."\n\n";

        // Section: Blog Articles
        $content .= "## 2. Expert Guides & Blog Articles\n\n";

        foreach (HelpArticles::all() as $article) {
            $url = 'https://sitetospend.com/blog/'.$article['slug'];
            $date = $article['modified'] ?? $article['published'];
            $content .= "### [{$article['title']}]({$url})\n";
            $content .= "**Category:** {$article['category']} | **Updated:** {$date}\n";
            $content .= "**Description:** {$article['description']}\n\n";

            // Preserve citations and separate cells in the worked examples.
            $body = preg_replace_callback('~<a [^>]*href="([^"]+)"[^>]*>(.*?)</a>~is', static function (array $match): string {
                $href = str_starts_with($match[1], '/') ? 'https://sitetospend.com'.$match[1] : $match[1];

                return '['.strip_tags($match[2]).']('.$href.')';
            }, $article['content']) ?? $article['content'];
            $body = preg_replace('~<h[1-6][^>]*>(.*?)</h[1-6]>~is', "\n#### $1\n", $body) ?? $body;
            $body = str_replace(['</p>', '<li>', '</li>', '</th>', '</td>', '</tr>', '</caption>'], ["\n", '- ', "\n", ' | ', ' | ', "\n", "\n"], $body);
            $text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $content .= trim(preg_replace('/[ \t]+$/m', '', $text) ?? $text)."\n\n---\n\n";
        }

        File::put(public_path('llms-full.txt'), $content);

        $this->info('Successfully generated llms-full.txt!');
    }
}
