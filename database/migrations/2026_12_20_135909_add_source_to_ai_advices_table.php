<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_advices', function (Blueprint $table) {
            $table->string('source', 20)->nullable()->after('basis_data');
            $table->index(['generated_at', 'source']);
        });
    }
};
