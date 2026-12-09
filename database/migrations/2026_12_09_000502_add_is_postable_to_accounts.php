<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->boolean('is_postable')->default(true)->after('is_active');
        });

        // Group/header accounts of the default chart are structural and
        // must never accept journal lines. Only system accounts with the
        // five group codes are corrected; tenant custom accounts are
        // never touched by this backfill.
        DB::table('accounts')
            ->where('is_system', true)
            ->whereIn('code', ['1000', '2000', '3000', '4000', '5000'])
            ->update(['is_postable' => false]);
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn('is_postable');
        });
    }
};
