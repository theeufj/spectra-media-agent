<?php

namespace App\Http\Controllers;

use App\Services\Observatory\AgentTrace;
use App\Services\Profitability\IndependentReviewAgent;
use App\Services\Profitability\IndependentReviewEvidence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

final class IndependentReviewController extends Controller
{
    /** Read-only signed action for the public preview. Keep inputs and findings out of persistence and telemetry. */
    public function __invoke(Request $request, IndependentReviewAgent $agent, AgentTrace $trace): JsonResponse
    {
        $origin = $request->getSchemeAndHttpHost();
        abort_unless($request->query('expires') && $origin === 'https://sitetospend.com'
            && $request->query('origin') === $origin && $request->header('Origin') === $origin, 403);

        if (! $request->isJson() || strlen($request->getContent()) > 16384
            || ! ($evidence = IndependentReviewEvidence::from($request->json()->all()))) {
            return $this->reply(['reason' => 'details'], 422);
        }

        $lock = Cache::lock('v2:independent:pending:'.hash('sha256', $request->ip().'|'.$request->getContent()), 65);
        if (! $lock->get()) {
            return $this->reply(['reason' => 'limited'], 429);
        }

        try {
            if (RateLimiter::increment('v2:independent:hour', 3600) > 30) {
                return $this->reply(['reason' => 'limited'], 429);
            }

            $trace->begin(IndependentReviewAgent::class, ['origin' => 'request']);
            try {
                $trace->step('review_'.$evidence->mode, 'started', ['total' => count($evidence->facts)]);
                $review = $agent->review($evidence->mode, $evidence->facts, $evidence->verifyOnly);
                if (! $review) {
                    $trace->step('independent_review', 'unavailable');

                    return $this->reply(['reason' => 'unavailable'], 503);
                }

                // Never render model-authored citations. Resolve each ID against this request's facts.
                foreach ($review['findings'] as $i => $finding) {
                    $review['findings'][$i]['evidence'] = $evidence->facts[$finding['evidence']];
                }
                $trace->step('independent_review', 'completed', ['total' => count($review['findings'])]);

                return $this->reply([...$review, 'reviewedAt' => now()->toISOString()]);
            } catch (\Throwable $e) {
                $trace->step('independent_review', 'failed');
                report(new \RuntimeException('Independent review failed ('.get_class($e).').'));

                return $this->reply(['reason' => 'unavailable'], 503);
            } finally {
                $trace->finish();
            }
        } finally {
            $lock->release();
        }
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
