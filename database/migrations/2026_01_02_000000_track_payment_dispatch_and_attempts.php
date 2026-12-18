<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('attempt_no')->default(0);
            $table->dateTime('dispatch_until')->nullable();
            $table->foreignId('queued_job_id')
                ->nullable()
                ->index()
                ->constrained('jobs')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['queued_job_id']);
            $table->dropIndex(['queued_job_id']);
            $table->dropColumn('queued_job_id');
            $table->dropColumn(['dispatch_until', 'attempt_no']);
        });
    }
};
