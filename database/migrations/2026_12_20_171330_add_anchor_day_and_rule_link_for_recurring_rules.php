<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_rules', function (Blueprint $table) {
            $table->unsignedTinyInteger('anchor_day')->nullable()->after('interval');
        });

        DB::table('recurring_rules')->update([
            'anchor_day' => DB::raw('EXTRACT(DAY FROM next_run_at)::smallint'),
        ]);

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('recurring_rule_id')
                ->nullable()
                ->after('is_recurring')
                ->constrained('recurring_rules')
                ->nullOnDelete();
        });
    }
};
