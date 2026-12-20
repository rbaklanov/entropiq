<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->bigInteger('refund_requested_amount')->nullable()->after('refunded_amount');
            $table->timestamp('refund_requested_at')->nullable()->after('refunded_at');
        });
    }
};
