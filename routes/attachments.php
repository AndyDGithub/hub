<?php

use App\Http\Controllers\AttachmentController;
use Illuminate\Support\Facades\Route;

Route::prefix('attachments')->middleware(['jwt.auth', 'not_banned'])->group(function () {
    Route::get('/{id}/download', [AttachmentController::class, 'show'])->middleware('permission:attachment.download');
    Route::post('/', [AttachmentController::class, 'store'])->middleware('permission:attachment.create');
});
