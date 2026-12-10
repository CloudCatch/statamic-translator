<?php

use Illuminate\Support\Facades\Route;

/*
| Flag images for the language switcher.
|
| Served from the addon's own files, so nothing has to be published into the site. Each is a
| few hundred bytes and immutable, so browsers and CDNs keep them for a year.
*/
Route::get('/!/translator/flags/{region}.svg', function (string $region) {
    $path = realpath(__DIR__ . '/../resources/flags/' . $region . '.svg');
    $root = realpath(__DIR__ . '/../resources/flags');

    // The pattern already refuses anything but a region code; this is the second lock on the door.
    abort_unless($path !== false && $root !== false && str_starts_with($path, $root . DIRECTORY_SEPARATOR), 404);

    return response()->file($path, [
        'Content-Type'  => 'image/svg+xml',
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]);
})->where('region', '[a-z]{2,5}(-[a-z]{2,3})?')->name('translator.flag');
