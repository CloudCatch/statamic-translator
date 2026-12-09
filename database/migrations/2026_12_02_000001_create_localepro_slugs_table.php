<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('localepro.table_prefix', 'localepro_');

        // The reverse index that turns a translated URL segment back into the source object,
        // and the forward map that builds a translated address.
        Schema::create($prefix . 'slugs', function (Blueprint $table) {
            $table->id();
            $table->string('object_type', 20);
            $table->string('object_id', 191);
            $table->string('locale', 20);
            $table->string('translated_slug', 191);
            $table->string('source_slug', 191)->default('');
            $table->string('parent_id', 191)->default('');
            $table->timestamps();

            $table->unique(['object_type', 'object_id', 'locale'], 'localepro_slugs_object_locale');
            $table->index(['locale', 'object_type', 'translated_slug', 'parent_id'], 'localepro_slugs_reverse');
            $table->index(['object_type', 'object_id'], 'localepro_slugs_object');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('localepro.table_prefix', 'localepro_') . 'slugs');
    }
};
