<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Migrations run while earlier web instances still serve the old formats.
        // An editor publishes each reviewed category after the new release is serving.
        $now = now();
        $rows = [];
        foreach (require resource_path('learn/service-faqs.php') as [$slug, $topic, $title, $summary, $sections]) {
            $rows[] = [
                'section' => 'service-faqs', 'slug' => $slug, 'topic' => $topic,
                'draft' => json_encode(compact('title', 'summary', 'sections'), JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        DB::table('learn_articles')->insertOrIgnore($rows);
    }

    public function down(): void
    {
        // Leave revisions, pending work and additional editor-created pages intact.
        foreach (require resource_path('learn/service-faqs.php') as [$slug, $topic, $title, $summary, $sections]) {
            DB::table('learn_articles')->where('section', 'service-faqs')->where('slug', $slug)
                ->where('topic', $topic)->where('version', 1)->whereNull('published')->whereNull('queued_at')
                ->where('draft', json_encode(compact('title', 'summary', 'sections'), JSON_THROW_ON_ERROR))->delete();
        }
    }
};
