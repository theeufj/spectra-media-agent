<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learn_articles', function (Blueprint $table) {
            $table->id();
            $table->string('section', 24);
            $table->string('slug', 110);
            $table->unique(['section', 'slug']);
            $table->string('topic', 32);
            $table->text('brief')->nullable();
            $table->jsonb('published')->nullable();
            $table->jsonb('reviewed_roles')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->jsonb('draft')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampTz('queued_at')->nullable();
            $table->timestampTz('generated_at')->nullable();
            $table->boolean('generation_failed')->default(false);
            $table->boolean('auto_refresh')->default(false);
            $table->timestampTz('review_due_at')->nullable()->index();
            $table->timestampsTz();
        });

        // The release catalogue is reviewed with the code. Never reseed over editorial changes.
        $now = now();
        foreach (['faqs', 'how-to', 'glossary', 'use-cases'] as $section) {
            $rows = [];
            foreach (require resource_path("learn/{$section}.php") as [$slug, $topic, $title, $summary, $sections]) {
                $rows[] = [
                    'section' => $section, 'slug' => $slug, 'topic' => $topic,
                    'published' => json_encode(compact('title', 'summary', 'sections'), JSON_THROW_ON_ERROR),
                    'published_at' => $now, 'review_due_at' => $now->copy()->addDays(90),
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
            DB::table('learn_articles')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('learn_articles');
    }
};
