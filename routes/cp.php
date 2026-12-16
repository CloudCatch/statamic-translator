<?php

use CloudCatch\StatamicTranslator\Http\Controllers\CP\EntryPanelController;
use CloudCatch\StatamicTranslator\Http\Controllers\CP\SettingsController;
use CloudCatch\StatamicTranslator\Http\Controllers\CP\ToolsController;
use CloudCatch\StatamicTranslator\Http\Controllers\CP\TranslationsController;
use CloudCatch\StatamicTranslator\Http\Controllers\CP\UrlsController;
use Illuminate\Support\Facades\Route;

Route::prefix('translator')->name('translator.')->group(function () {
    Route::redirect('/', 'translator/translations')->name('index');

    // Translations
    Route::get('translations', [TranslationsController::class, 'index'])->name('translations.index');
    Route::get('translations/list', [TranslationsController::class, 'list'])->name('translations.list');
    Route::post('translations/bulk', [TranslationsController::class, 'bulk'])->name('translations.bulk');
    Route::patch('translations/{id}', [TranslationsController::class, 'update'])->whereNumber('id')->name('translations.update');
    Route::post('translations/{id}/lock', [TranslationsController::class, 'lock'])->whereNumber('id')->name('translations.lock');
    Route::post('translations/{id}/unlock', [TranslationsController::class, 'unlock'])->whereNumber('id')->name('translations.unlock');
    Route::post('translations/{id}/revert', [TranslationsController::class, 'revert'])->whereNumber('id')->name('translations.revert');
    Route::post('translations/{id}/regenerate', [TranslationsController::class, 'regenerate'])->whereNumber('id')->name('translations.regenerate');
    Route::delete('translations/{id}', [TranslationsController::class, 'destroy'])->whereNumber('id')->name('translations.destroy');

    // URLs: translated slugs
    Route::get('urls', [UrlsController::class, 'index'])->name('urls.index');
    Route::get('urls/list', [UrlsController::class, 'list'])->name('urls.list');
    Route::put('urls/{type}/{id}/{locale}', [UrlsController::class, 'update'])->where('type', 'entry|term')->name('urls.update');
    Route::put('urls/{type}/{id}/{locale}/availability', [UrlsController::class, 'availability'])->where('type', 'entry|term')->name('urls.availability');
    Route::post('urls/suggest', [UrlsController::class, 'suggest'])->name('urls.suggest');

    // The panel on an entry's edit screen
    Route::get('entries/{id}', [EntryPanelController::class, 'show'])->name('entry.show');
    Route::put('entries/{id}/mode', [EntryPanelController::class, 'mode'])->name('entry.mode');
    Route::post('entries/{id}/copy', [EntryPanelController::class, 'copy'])->name('entry.copy');
    Route::post('entries/{id}/translate', [EntryPanelController::class, 'translate'])->name('entry.translate');

    // Settings
    Route::get('settings', [SettingsController::class, 'show'])->name('settings.show');
    Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::post('settings/preview', [SettingsController::class, 'preview'])->name('settings.preview');

    // Tools: usage, providers, import and export
    Route::get('tools', [ToolsController::class, 'show'])->name('tools.show');
    Route::get('tools/export', [ToolsController::class, 'export'])->name('tools.export');
    Route::post('tools/import', [ToolsController::class, 'import'])->name('tools.import');
    Route::post('tools/doctor', [ToolsController::class, 'doctor'])->name('tools.doctor');
    Route::post('tools/flush-cache', [ToolsController::class, 'flushCache'])->name('tools.flush-cache');
    Route::post('tools/test-provider', [ToolsController::class, 'testProvider'])->name('tools.test-provider');
    Route::post('tools/close-circuit', [ToolsController::class, 'closeCircuit'])->name('tools.close-circuit');
});
