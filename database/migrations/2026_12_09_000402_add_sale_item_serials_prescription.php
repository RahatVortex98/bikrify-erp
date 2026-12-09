<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5 follow-up: per-item serial and prescription records, needed to
 * validate and reverse serial-tracked sales and prescription-restricted
 * medicine sales without touching historical movement rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table): void {
            $table->json('serial_numbers')->nullable()->after('returned_quantity');
            $table->string('prescription_ref')->nullable()->after('serial_numbers');
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table): void {
            $table->dropColumn(['serial_numbers', 'prescription_ref']);
        });
    }
};
