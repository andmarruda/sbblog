<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR 0001: bounded retries, suspension while the destination is unreachable, and a log of
     * every delivery attempt.
     */
    public function up(): void
    {
        Schema::table('event_transports', function (Blueprint $table) {
            $table->string('status', 16)->default('active')->after('enabled');
            // Null means the instance default (sbblog.publishing.transport_max_attempts).
            $table->unsignedSmallInteger('max_attempts')->nullable()->after('status');
            $table->unsignedSmallInteger('failed_attempts')->default(0)->after('max_attempts');
            $table->timestampTz('next_attempt_at')->nullable()->after('failed_attempts');
            $table->timestampTz('suspended_at')->nullable()->after('next_attempt_at');
        });

        Schema::create('transport_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('event_transport_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('from_sequence');
            $table->unsignedBigInteger('to_sequence');
            $table->unsignedSmallInteger('attempt');
            $table->boolean('succeeded');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestampTz('created_at');

            $table->index(['event_transport_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transport_deliveries');

        Schema::table('event_transports', function (Blueprint $table) {
            $table->dropColumn(['status', 'max_attempts', 'failed_attempts', 'next_attempt_at', 'suspended_at']);
        });
    }
};
