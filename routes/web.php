<?php

use App\Http\Controllers\AttachmentDownloadController;
use App\Http\Controllers\ExportDownloadController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware('auth')->get('/attachments/{attachment}', AttachmentDownloadController::class)
    ->name('attachments.download');

Route::get('/exports/download/{export}', ExportDownloadController::class)
    ->where('export', '.*')
    ->name('exports.download');
