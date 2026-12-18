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
        Schema::create('importer_accounts', function (Blueprint $table) {
            $table->foreignId('user_id')
                ->primary()
                ->constrained('users');
            $table->bigInteger('available_kopecks')->default(0);
            $table->bigInteger('reserved_kopecks')->default(0);
        });

        Schema::create('deals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('importer_id')->constrained('importer_accounts', 'user_id');
            // The service gets these terms from the bank before the importer confirms payment.
            $table->uuid('quote_id')->unique();
            $table->bigInteger('total_kopecks'); // Includes the fee
            $table->bigInteger('amount_fen');     // 100 fen = 1 CNY
            $table->string('beneficiary_ref');   // Beneficiary ID at the bank
            $table->dateTime('quote_expires_at');
            $table->string('status', 20)->default('unpaid');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary(); // Also serves as the bank's idempotency key
            $table->foreignId('deal_id')
                ->unique()
                ->constrained('deals');
            $table->foreignId('importer_id')->constrained('importer_accounts', 'user_id');
            // Immutable snapshot of the terms the importer confirmed.
            $table->uuid('quote_id')->unique();
            $table->bigInteger('total_kopecks');
            $table->bigInteger('amount_fen');
            $table->string('beneficiary_ref');
            $table->dateTime('quote_expires_at');
            $table->string('status', 20);
            $table->dateTime('first_attempt_at')->nullable();
            $table->dateTime('next_attempt_at')
                ->nullable()
                ->index();
            $table->dateTime('created_at');
            $table->dateTime('finished_at')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE importer_accounts ADD CHECK (available_kopecks >= 0 AND reserved_kopecks >= 0)');
            foreach (['deals', 'payments'] as $table) {
                DB::statement("ALTER TABLE {$table} ADD CHECK (total_kopecks > 0 AND amount_fen > 0)");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::dropIfExists('deals');
        Schema::dropIfExists('importer_accounts');
    }
};
