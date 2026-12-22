<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\SubscriptionServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Resources\AiAdviceCollection;
use App\Http\Resources\AiAdviceResource;
use App\Models\AiAdvice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiAdviceController extends Controller
{
    public function __construct(
        private readonly SubscriptionServiceInterface $subscriptionService,
    ) {}

    public function index(Request $request): AiAdviceCollection
    {
        $advices = AiAdvice::where('user_id', $this->currentUser($request)->id)
            ->orderByDesc('generated_at')
            ->paginate(20);

        return new AiAdviceCollection($advices);
    }

    public function show(Request $request, AiAdvice $advice): AiAdviceResource|JsonResponse
    {
        abort_unless($advice->user_id === $this->currentUser($request)->id, 403);

        if (! $this->subscriptionService->canViewAdvice($this->currentUser($request), $advice)) {
            return $this->lockedResponse();
        }

        $advice->markAsRead();

        return new AiAdviceResource($advice);
    }

    /**
     * Two unhelpful ratings mute a rule, so a Free user must not rate advice whose text is hidden from them.
     */
    public function rate(Request $request, AiAdvice $advice): JsonResponse
    {
        abort_unless($advice->user_id === $this->currentUser($request)->id, 403);

        if (! $this->subscriptionService->canViewAdvice($this->currentUser($request), $advice)) {
            return $this->lockedResponse();
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'in:1,-1'],
        ]);

        $advice->update(['rating' => $validated['rating']]);

        return response()->json(['rating' => $advice->rating]);
    }

    private function lockedResponse(): JsonResponse
    {
        return response()->json([
            'message' => __('subscription.advice_limit'),
            'upgrade_url' => route('settings.subscription'),
        ], 403);
    }
}
