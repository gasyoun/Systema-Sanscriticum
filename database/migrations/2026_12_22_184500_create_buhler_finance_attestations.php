<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Evidence only: no grants, writes to money tables, external FKs or seeding.
        Schema::create('buhler_full_settlements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('group_id');
            $table->string('edition_key', 40);
            $table->string('package_version', 48);
            $table->unsignedBigInteger('due_kopecks');
            $table->char('currency', 3);
            $table->char('agreement_sha256', 64); // immutable agreed full-package obligation, not list price
            $table->char('reconciliation_sha256', 64); // finance verified incoming cash + all refunds and allocations
            $table->unsignedSmallInteger('expected_payments');
            $table->unsignedBigInteger('verified_by');
            $table->timestamp('verified_at');
            $table->timestamp('valid_until'); // must be reconfirmed; no timeless positive cache
            $table->timestamp('revoked_at')->nullable();
            $table->unique(['user_id', 'course_id', 'group_id', 'edition_key', 'package_version'], 'bfs_scope');
        });
        Schema::create('buhler_full_settlement_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('settlement_id');
            $table->unsignedBigInteger('payment_id')->primary(); // an incoming payment cannot satisfy two packages
            $table->unsignedBigInteger('amount_kopecks');
            $table->char('transaction_sha256', 64)->unique();
            $table->char('cash_evidence_sha256', 64); // independently checked bank receipt; never store receipt contents
            $table->foreign('settlement_id', 'bfs_row')->references('id')->on('buhler_full_settlements')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('buhler_full_settlement_payments');
        Schema::dropIfExists('buhler_full_settlements');
    }
};
