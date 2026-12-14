<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR 0002: each blog picks Cloudflare, Kafka or pull-only delivery. The Cloudflare or Kafka
     * transport is the blog's primary one (at most one), and its consumer's progress is tracked.
     */
    public function up(): void
    {
        Schema::table('blogs', function (Blueprint $table) {
            // Existing blogs, including the v1 import, keep pulling.
            $table->string('delivery_mode', 16)->default('pull')->after('autoconvert_webp');
        });

        Schema::table('event_transports', function (Blueprint $table) {
            // What the consumer applied (Cloudflare: applied.json; Kafka: committed offsets).
            $table->unsignedBigInteger('consumer_position')->nullable()->after('last_error');
            $table->unsignedBigInteger('consumer_lag')->nullable()->after('consumer_position');
            // Last time the consumer moved forward or had nothing left to apply.
            $table->timestampTz('consumer_progress_at')->nullable()->after('consumer_lag');
            $table->timestampTz('consumer_checked_at')->nullable()->after('consumer_progress_at');
        });

        DB::statement("CREATE UNIQUE INDEX event_transports_one_primary_per_blog ON event_transports (blog_id) WHERE driver IN ('cloudflare', 'kafka')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS event_transports_one_primary_per_blog');

        Schema::table('event_transports', function (Blueprint $table) {
            $table->dropColumn(['consumer_position', 'consumer_lag', 'consumer_progress_at', 'consumer_checked_at']);
        });

        Schema::table('blogs', function (Blueprint $table) {
            $table->dropColumn('delivery_mode');
        });
    }
};
