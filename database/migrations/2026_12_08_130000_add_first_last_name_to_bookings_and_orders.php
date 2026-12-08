<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->string('first_name', 80)->nullable()->after('training_event_id');
            $table->string('last_name', 80)->nullable()->after('first_name');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('first_name', 80)->nullable()->after('reference');
            $table->string('last_name', 80)->nullable()->after('first_name');
        });

        // Backfill from the existing single `customer_name` column so historic
        // rows have sensible first/last values. Anything with no space becomes
        // first_name only, and last_name stays null (still safer than guessing).
        $this->backfill('bookings');
        $this->backfill('orders');
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropColumn(['first_name', 'last_name']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['first_name', 'last_name']);
        });
    }

    private function backfill(string $table): void
    {
        $rows = DB::table($table)
            ->select('id', 'customer_name')
            ->whereNotNull('customer_name')
            ->get();

        foreach ($rows as $row) {
            $parts = preg_split('/\s+/', trim((string) $row->customer_name), 2) ?: [];
            $first = $parts[0] ?? null;
            $last = $parts[1] ?? null;

            DB::table($table)->where('id', $row->id)->update([
                'first_name' => $first,
                'last_name' => $last,
            ]);
        }
    }
};
