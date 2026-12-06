<?php

use App\Http\Controllers\ChatController;
use App\Http\Controllers\EvaluationPlaygroundController;
use App\Http\Controllers\EvaluationReportController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SupportTicketController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SessionController::class, 'create'])->name('home');
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:20,1')->name('login-store');
});
Route::middleware('auth')->group(function (): void {
    Route::prefix('evaluation-playground')->name('evaluation-playground.')->group(function (): void {
        Route::get('/', [EvaluationPlaygroundController::class, 'show'])->name('show');
        Route::post('/run', [EvaluationPlaygroundController::class, 'run'])->name('run');
        Route::get('/reports/{run?}', [EvaluationReportController::class, 'show'])->name('report');
    });
    Route::get('/home', [HomeController::class, 'index'])->name('workspace');
    Route::post('/chat/messages', [ChatController::class, 'store'])->middleware('throttle:10,1')->block(130, 10)->name('chat-store');
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    Route::get('/tickets', [SupportTicketController::class, 'index'])->name('my-support-tickets');
    Route::get('/tickets/{ticket}', [SupportTicketController::class, 'show'])->whereNumber('ticket')->name('my-support-tickets-show');
    Route::get('/support/tickets', [SupportTicketController::class, 'index'])->name('support-tickets');
    Route::get('/support/tickets/{ticket}', [SupportTicketController::class, 'show'])->whereNumber('ticket')->name('support-tickets-show');
});
