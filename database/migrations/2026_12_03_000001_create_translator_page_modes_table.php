<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A page that does not exist in a language. Everything else is the default: translate it.
        Schema::create(config('translator.table_prefix', 'translator_') . 'page_modes', function (Blueprint $table) {
            $table->id();
            $table->string('object_type', 20);
            $table->string('object_id', 191);
            $table->string('locale', 20);
            $table->string('mode', 20)->default('disabled');
            $table->timestamps();

            $table->unique(['object_type', 'object_id', 'locale'], 'translator_page_modes_object_locale');
            $table->index(['locale', 'mode']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('translator.table_prefix', 'translator_') . 'page_modes');
    }
};
