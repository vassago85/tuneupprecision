<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paystack_settlements', function (Blueprint $table): void {
            // Stamped once we've emailed Dirk "expect R{x} in the next
            // few days" for this settlement. Idempotency for the daily
            // sync — a re-run finds a non-null value and skips the mail.
            $table->timestamp('pending_notified_at')->nullable()->after('synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('paystack_settlements', function (Blueprint $table): void {
            $table->dropColumn('pending_notified_at');
        });
    }
};
