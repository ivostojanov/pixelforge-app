<?php

namespace App\Http\Controllers;

use App\Enums\GenerationStatus;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Models\Generation;
use App\Pixelforge\ErrorMessages;
use App\Pixelforge\PricingCatalog;
use App\Pricing\CostCalculator;
use App\Pricing\PriceEstimator;
use App\Services\CreditLedger;
use App\Services\GenerationSubmitter;
use App\Services\SubmissionOutcome;
use App\Support\Nanodollars;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    public function __construct(
        private readonly PricingCatalog $pricing,
        private readonly PriceEstimator $estimator,
    ) {
    }

    public function create(Request $request): Response
    {
        $pricing = $this->pricing->current();

        return Inertia::render('generations/Create', [
            'sizes' => $pricing->sizes(),
            'qualities' => $pricing->qualities(),
            'defaults' => ['size' => '1024x1024', 'quality' => 'medium'],
            'maxPromptLength' => StoreGenerationRequest::MAX_PROMPT_LENGTH,
            'maxReferenceImages' => StoreGenerationRequest::MAX_REFERENCE_IMAGES,
            'markupPercent' => app(CostCalculator::class)->markupBps() / 100,
        ]);
    }

    /**
     * Live price estimate for the form. Only the prompt's length matters, so
     * the browser sends that instead of the prompt itself.
     */
    public function estimate(Request $request): JsonResponse
    {
        $pricing = $this->pricing->current();

        $input = $request->validate([
            'prompt_length' => ['required', 'integer', 'min:0', 'max:' . StoreGenerationRequest::MAX_PROMPT_LENGTH],
            'size' => ['required', Rule::in($pricing->sizes())],
            'quality' => ['required', Rule::in($pricing->qualities())],
            'reference_images' => ['required', 'integer', 'min:0', 'max:' . StoreGenerationRequest::MAX_REFERENCE_IMAGES],
        ]);

        $estimate = $this->estimator->estimate(
            $pricing,
            (int) $input['prompt_length'],
            $input['size'],
            $input['quality'],
            (int) $input['reference_images'],
        );

        return response()->json([
            ...$estimate->toArray(),
            'balance' => Nanodollars::format($request->user()->credit_balance_nano),
            'can_afford' => $request->user()->credit_balance_nano >= $estimate->maxPrice,
        ]);
    }

    public function store(StoreGenerationRequest $request, CreditLedger $ledger, CostCalculator $calculator, GenerationSubmitter $submitter): RedirectResponse
    {
        $input = $request->validated();
        $estimate = $this->estimator->estimate(
            $this->pricing->current(),
            mb_strlen($input['prompt']),
            $input['size'],
            $input['quality'],
            count($input['reference_images'] ?? []),
        );

        // Create the generation and reserve its maximum price together, and
        // commit before calling Pixelforge so a fast webhook can find it.
        $generation = DB::transaction(function () use ($request, $input, $estimate, $calculator, $ledger) {
            $generation = $request->user()->generations()->create([
                'uuid' => (string) Str::uuid(),
                'status' => GenerationStatus::Pending,
                'prompt' => $input['prompt'],
                'size' => $input['size'],
                'quality' => $input['quality'],
                'reference_images' => $input['reference_images'] ?? [],
                'estimated_price_nano' => $estimate->expectedPrice,
                'max_price_nano' => $estimate->maxPrice,
                'markup_bps' => $calculator->markupBps(),
            ]);

            $ledger->hold($generation);

            return $generation;
        });

        $outcome = $submitter->attempt($generation);

        if ($outcome === SubmissionOutcome::Rejected) {
            $generation->refresh();

            return back()
                ->withInput()
                ->withErrors(['submission' => ErrorMessages::forUser($generation->error_code, $generation->error_message)]);
        }

        return to_route('generations.index')->with('status', $outcome === SubmissionOutcome::WillRetry
            ? 'Pixelforge is busy, so your generation is waiting in line. We will keep retrying automatically.'
            : 'Generation submitted.');
    }

    public function index(Request $request): Response
    {
        $generations = $request->user()->generations()->latest('id')->paginate(12);

        return Inertia::render('generations/Index', [
            'generations' => GenerationResource::collection($generations),
        ]);
    }
}
