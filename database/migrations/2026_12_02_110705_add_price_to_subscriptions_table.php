<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionPlan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedInteger('price')->nullable()->after('plan');
        });

        DB::table('subscriptions')->orderBy('id')->each(function (object $subscription): void {
            $paidAmount = DB::table('payments')
                ->where('subscription_id', $subscription->id)
                ->whereNull('parent_payment_id')
                ->where('status', PaymentStatus::Completed->value)
                ->orderBy('id')
                ->value('amount');

            DB::table('subscriptions')
                ->where('id', $subscription->id)
                ->update(['price' => $paidAmount ?? SubscriptionPlan::from($subscription->plan)->price()]);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedInteger('price')->nullable(false)->change();
        });
    }
};
