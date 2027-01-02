<?php

namespace App\Actions;

use App\Contracts\SubscriptionServiceInterface;
use App\Models\User;
use App\Models\VerificationCode;
use Illuminate\Support\Facades\DB;

class DeleteAccount
{
    public function __construct(
        private readonly SubscriptionServiceInterface $subscriptions,
    ) {}

    /**
     * Stops future charges and recurring transactions, erases sign in codes, then anonymises and soft deletes the user.
     * The paid period is not refunded.
     */
    public function execute(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();

            $this->subscriptions->disableAutoRenew($user);

            $user->recurringRules()->update(['is_active' => false]);

            // Codes are linked to the user only by phone, so they go before the phone is replaced.
            VerificationCode::forPhone($user->phone)->delete();

            $user->update([
                'phone' => "deleted_{$user->id}",
                'name' => null,
                'email' => null,
                'email_verified_at' => null,
            ]);

            $user->delete();
        });
    }
}
