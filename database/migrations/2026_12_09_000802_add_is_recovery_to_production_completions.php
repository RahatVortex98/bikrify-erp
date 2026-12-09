<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_completions', function (Blueprint $table): void {
            // Recovery completions credit the scrap account, not WIP, so
            // they must be distinguishable from ordinary completions in
            // WIP allocation. Corrected completions are already flagged.
            $table->boolean('is_recovery')->default(false)->after('is_corrected');
        });
    }

    public function down(): void
    {
        Schema::table('production_completions', function (Blueprint $table): void {
            $table->dropColumn('is_recovery');
        });
    }
};
