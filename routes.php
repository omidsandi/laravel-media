<?php

use Illuminate\Support\Facades\Route;
use Omidsandi\Media\MediaController;

Route::prefix(config('omid-media.prefix', 'admin/media'))
    ->middleware(config('omid-media.middleware', ['web', 'auth']))
    ->name('omid.')
    ->group(function () {
        Route::middleware('can:media.browse')->get('/browse', [MediaController::class, 'browse'])->name('media.browse');
        Route::middleware('can:media.browse')->get('/folders-tree', [MediaController::class, 'foldersTree'])->name('media.folders.tree');
        Route::middleware('can:media.upload')->post('/upload', [MediaController::class, 'upload'])->name('media.upload');
        Route::middleware('can:media.upload')->post('/upload-cropped', [MediaController::class, 'uploadCropped'])->name('media.upload-cropped');
        Route::middleware('can:media.delete')->post('/bulk-destroy', [MediaController::class, 'bulkDestroy'])->name('media.bulk-destroy');
        Route::middleware('can:media.update')->post('/bulk-move', [MediaController::class, 'bulkMove'])->name('media.bulk-move');
        Route::middleware('can:media.update')->put('/{media}', [MediaController::class, 'update'])->name('media.update');
        Route::middleware('can:media.delete')->delete('/{media}', [MediaController::class, 'destroy'])->name('media.destroy');
        Route::middleware('can:media.update')->post('/folders', [MediaController::class, 'storeFolder'])->name('media.folders.store');
        Route::middleware('can:media.update')->put('/folders/{folder}', [MediaController::class, 'updateFolder'])->name('media.folders.update');
        Route::middleware('can:media.delete')->delete('/folders/{folder}', [MediaController::class, 'destroyFolder'])->name('media.folders.destroy');
    });
