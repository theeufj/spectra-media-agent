<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\Creative\GoogleDisplayBannerRenderer;
use App\Services\Creative\StudioImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Intervention\Image\ImageManager;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class StudioImagesTest extends TestCase
{
    use DatabaseTransactions;

    private StudioImages $studio;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.google.project_id' => 'test-studio',
            'services.google.credentials_path' => null,
            'ai.gemini_images.interval_seconds' => 0,
        ]);
        Cache::put('gcp_vertex_access_token', 'test-token', 3000);
        $this->studio = app(StudioImages::class);
    }

    public function test_create_and_edit_use_only_the_studio_model_with_bounded_requests_and_per_business_costs(): void
    {
        $customer = Customer::factory()->create(['advertising_enabled' => false, 'website' => null]);
        $model = config('ai.models.studio_image');
        config(['ai.models.image' => 'other-model']);
        $png = (string) ImageManager::gd()->create(640, 800)->toPng();
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use ($png, &$timeouts) {
            $timeouts[] = $options['timeout'];

            return Http::response([
                ['candidates' => [['content' => ['parts' => [
                    ['inlineData' => ['data' => base64_encode($png), 'mimeType' => 'image/png']],
                ]]]]],
                ['usageMetadata' => [
                    'promptTokenCount' => 100,
                    'candidatesTokenCount' => 1120,
                    'candidatesTokensDetails' => [['modality' => 'IMAGE', 'tokenCount' => 1120]],
                ]],
            ]);
        });

        $first = $this->studio->generate($customer->id, 'Show a bicycle', '4:5');
        $edited = $this->studio->generate($customer->id, 'Use the blue logo', '1:1', [$first, $png]);
        foreach ([$first, $edited] as $image) {
            $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($image)[2]);
        }
        $this->assertEquals([85, 85], $timeouts);
        Http::assertSentCount(2);
        foreach (Http::recorded() as $index => [$request]) {
            $this->assertSame("https://aiplatform.googleapis.com/v1/projects/test-studio/locations/global/publishers/google/models/{$model}:streamGenerateContent", $request->url());
            $this->assertSame(['image_size' => '1K', 'aspect_ratio' => $index === 0 ? '4:5' : '1:1'], $request['generationConfig']['imageConfig']);
            $parts = $request['contents'][0]['parts'];
            $this->assertCount($index === 0 ? 1 : 3, $parts);
            if ($index === 1) {
                $this->assertSame('image/jpeg', $parts[1]['inline_data']['mime_type']);
                $this->assertSame('image/png', $parts[2]['inline_data']['mime_type']);
            }
            $this->assertDatabaseHas('ai_costs', [
                'customer_id' => $customer->id, 'campaign_id' => null, 'model' => $model,
                'operation' => $index === 0 ? 'studio_generate' : 'studio_refine', 'cost' => '0.033750',
            ]);
        }
    }

    public function test_provider_errors_are_private_and_a_long_cooldown_cannot_consume_the_job(): void
    {
        config(['ai.gemini_images.max_wait_seconds' => 120]);
        Http::fakeSequence()->push([['error' => ['message' => 'private product name']]], 429, ['Retry-After' => '75']);
        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            $logs[$event->level][] = $event->context;
        });
        Sleep::fake(syncWithCarbon: true);
        try {
            for ($i = 0; $i < 2; $i++) {
                try {
                    $this->studio->generate(1, 'private product name', '1:1');
                    $this->fail('Expected a generation failure.');
                } catch (RuntimeException $e) {
                    $this->assertStringNotContainsString('private product name', $e->getMessage());
                }
            }
            Http::assertSentCount(1);
            Sleep::assertNeverSlept();
            $this->assertSame([[
                'model' => config('ai.models.studio_image'), 'status_code' => 429,
            ]], $logs['error']);
            $this->assertStringNotContainsString('private product name', json_encode($logs, JSON_THROW_ON_ERROR));
        } finally {
            Sleep::fake(false);
        }
    }

    public function test_sources_are_reencoded_thumbnails_are_small_and_logos_retain_transparency(): void
    {
        $png = (string) ImageManager::gd()->create(2400, 1200)->toPng().'untrusted-trailing-data';
        $original = $this->studio->normalise($png);
        $thumbnail = $this->studio->thumbnail($original);
        $logo = $this->studio->normaliseLogo($png);
        $this->assertStringNotContainsString('untrusted-trailing-data', $original);
        $this->assertStringNotContainsString('untrusted-trailing-data', $logo);
        $this->assertSame([2048, 1024, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($original), 0, 3));
        $this->assertSame([440, 220, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($thumbnail), 0, 3));
        $this->assertSame([1024, 512, IMAGETYPE_PNG], array_slice(getimagesizefromstring($logo), 0, 3));
        $this->assertSame(127, imagecolorat(imagecreatefromstring($logo), 0, 0) >> 24);
    }

    public function test_text_only_provider_results_do_not_log_the_brief_or_trigger_a_fallback(): void
    {
        Http::fakeSequence()->push([['candidates' => [['content' => ['parts' => [['text' => 'private product name']]]]]]]);
        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            $logs[$event->level][] = $event->context;
        });
        try {
            $this->studio->generate(1, 'private product name', '5:4');
            $this->fail('Expected the text-only response to be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('private product name', $e->getMessage());
        }
        Http::assertSentCount(1);
        $this->assertSame([[
            'model' => config('ai.models.studio_image'),
        ]], $logs['warning']);
    }

    public function test_invalid_image_bytes_are_rejected_even_if_the_provider_labels_them_as_an_image(): void
    {
        $customer = Customer::factory()->create(['advertising_enabled' => false, 'website' => null]);
        Http::fakeSequence()->push([['candidates' => [['content' => ['parts' => [
            ['inlineData' => ['mimeType' => 'image/jpeg', 'data' => base64_encode('not an image')]],
        ]]]]]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The generated image could not be decoded.');
        $this->studio->generate($customer->id, 'Show a bicycle', '16:9');
    }

    public function test_invalid_oversized_and_truncated_references_never_reach_the_provider(): void
    {
        Http::fake();
        $png = (string) ImageManager::gd()->create(20, 20)->toPng();
        foreach ([
            '/etc/passwd', '<svg></svg>', substr($png, 0, 25),
            substr_replace($png, pack('NN', 5000, 5000), 16, 8),
            $png.str_repeat('a', 10 * 1024 * 1024),
        ] as $invalid) {
            try {
                $this->studio->generate(1, 'Use this reference', '1:1', [$invalid]);
                $this->fail('Expected a validation failure.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_each_preset_exports_exact_dimension_jpegs_with_or_without_approved_copy(): void
    {
        Http::fake();
        $source = (string) ImageManager::gd()->create(640, 512)->fill('#cdedeb')->toJpeg();
        $copy = ['headline' => 'Ride today', 'brand' => 'Bike Co', 'cta' => 'Shop now', 'colour' => '#102030'];
        $sizes = [
            'square' => [1080, 1080], 'portrait' => [1080, 1350], 'story' => [1080, 1920],
            'landscape' => [1200, 628], 'display' => [300, 250], 'linkedin' => [1200, 627],
        ];
        $this->assertSame(array_keys($sizes), array_keys(StudioImages::formats()));
        foreach ($sizes as $format => [$width, $height]) {
            $plain = $this->studio->export($source, $format, ['overlay' => false] + $copy);
            $ad = $this->studio->export($source, $format, ['overlay' => true] + $copy);
            $this->assertNotSame($plain, $ad);
            foreach ([$plain, $ad] as $image) {
                $this->assertSame([$width, $height, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($image), 0, 3));
                if ($format === 'display') {
                    $this->assertLessThanOrEqual(GoogleDisplayBannerRenderer::MAX_BYTES, strlen($image));
                }
            }
        }
        Http::assertNothingSent();
    }

    public function test_export_does_not_silently_drop_copy_that_cannot_fit(): void
    {
        $source = (string) ImageManager::gd()->create(320, 320)->toJpeg();
        $this->expectException(InvalidArgumentException::class);
        $this->studio->export($source, 'landscape', [
            'overlay' => true, 'headline' => str_repeat('W', 100), 'brand' => 'Bike Co', 'cta' => 'Shop now',
        ]);
    }
}
