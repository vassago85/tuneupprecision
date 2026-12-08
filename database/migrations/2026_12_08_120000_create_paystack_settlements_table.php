<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paystack_settlements', function (Blueprint $table): void {
            $table->id();
            // Paystack's own numeric settlement id. Unique per environment.
            $table->unsignedBigInteger('paystack_id')->unique();
            $table->string('domain', 10)->nullable();            // test | live
            $table->string('status', 30)->index();               // success | pending | processing | failed | reversed
            $table->string('subaccount_code', 64)->nullable()->index();
            $table->string('currency', 10)->default('ZAR');
            // All three in cents (kobo-style minor units to match the rest of the codebase).
            $table->bigInteger('total_amount_cents')->default(0);     // gross settled
            $table->bigInteger('total_fees_cents')->default(0);       // Paystack fees inside the batch
            $table->bigInteger('effective_amount_cents')->default(0); // what actually hits the bank
            $table->unsignedInteger('transactions_count')->default(0);
            $table->date('settlement_date')->index();            // day Paystack ran the payout
            $table->timestamp('settled_at')->nullable();
            // Raw API payload — useful when Paystack tweaks fee breakdowns.
            $table->json('raw_payload')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('paystack_settlement_id')
                ->nullable()
                ->after('gateway_payload')
                ->constrained('paystack_settlements')
                ->nullOnDelete();
            $table->index(['paystack_settlement_id', 'status'], 'payments_settlement_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_settlement_status_idx');
            $table->dropConstrainedForeignId('paystack_settlement_id');
        });

        Schema::dropIfExists('paystack_settlements');
    }
};
