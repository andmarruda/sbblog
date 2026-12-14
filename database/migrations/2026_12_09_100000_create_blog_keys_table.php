<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-blog data keys, stored only wrapped by the master key (ADR 0005). Deleting a blog row
 * deletes its keys, which makes its secrets unreadable in any backup (crypto-shredding).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blog_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('blog_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->text('wrapped_key');
            $table->unsignedInteger('kek_version');
            $table->timestamp('created_at');
            $table->timestamp('retired_at')->nullable();

            $table->unique(['blog_id', 'version']);
            $table->index('kek_version');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_keys');
    }
};
