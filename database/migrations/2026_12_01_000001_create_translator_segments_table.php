<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('translator.table_prefix', 'translator_');

        // Canonical identity of a source string.
        Schema::create($prefix . 'segments', function (Blueprint $table) {
            $table->id();
            $table->string('source_locale', 20);
            $table->longText('source_text');
            $table->longText('normalized_text');
            $table->char('source_hash', 64);
            $table->string('context', 191)->default('');
            $table->timestamps();

            $table->unique(['source_locale', 'source_hash', 'context'], 'translator_segments_identity');
            $table->index('source_hash');
        });

        // Per-locale automatic and manual translations.
        Schema::create($prefix . 'translations', function (Blueprint $table) use ($prefix) {
            $table->id();
            $table->unsignedBigInteger('segment_id');
            $table->string('locale', 20);
            $table->longText('automatic_translation')->nullable();
            $table->longText('manual_translation')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('provider', 60)->default('');
            $table->string('model', 120)->default('');
            $table->char('source_hash_at_translation', 64)->default('');
            $table->boolean('is_locked')->default(false);
            $table->timestamps();

            $table->unique(['segment_id', 'locale'], 'translator_translations_segment_locale');
            $table->index(['locale', 'status']);
            $table->index('status');
            $table->index('updated_at');
            $table->index(['locale', 'updated_at']);

            $table->foreign('segment_id')->references('id')->on($prefix . 'segments')->cascadeOnDelete();
        });

        // Settings saved from the control panel.
        Schema::create($prefix . 'settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->longText('value')->nullable();
            $table->timestamps();
        });

        // Provider usage, one row per month and provider.
        Schema::create($prefix . 'usage', function (Blueprint $table) {
            $table->string('month', 7);
            $table->string('provider', 60);
            $table->unsignedBigInteger('characters')->default(0);
            $table->unsignedBigInteger('segments')->default(0);
            $table->unsignedBigInteger('requests')->default(0);

            $table->primary(['month', 'provider']);
        });
    }

    public function down(): void
    {
        $prefix = config('translator.table_prefix', 'translator_');

        Schema::dropIfExists($prefix . 'usage');
        Schema::dropIfExists($prefix . 'settings');
        Schema::dropIfExists($prefix . 'translations');
        Schema::dropIfExists($prefix . 'segments');
    }
};
