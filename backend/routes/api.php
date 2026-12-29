<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\Api\BookController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\SponsorController;
use App\Http\Controllers\Api\LoanController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\TwoFactorController;
use App\Http\Controllers\Api\HeroController;
use App\Http\Controllers\Api\LoanRequestController;
use App\Http\Controllers\Api\AiChatController;

Route::get('/health', fn() => response()->json(['status' => 'ok', 'time' => now()]));

// Public
Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:auth');
Route::post('/contact/verify', [ContactController::class, 'verify'])->middleware('throttle:contact-code');
Route::post('/contact/resend', [ContactController::class, 'resend'])->middleware('throttle:contact-code');
// Lectures publiques : cache HTTP court pour les visiteurs non connectés (App\Http\Middleware\CachePublic)
Route::middleware(\App\Http\Middleware\CachePublic::class)->group(function () {
    Route::get('/books', [BookController::class, 'index']);
    Route::get('/books-nouveautes', [BookController::class, 'nouveautes']);
    Route::get('/books/{book:slug}', [BookController::class, 'show']);
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/sponsors', [SponsorController::class, 'index']);
    Route::get('/hero', [HeroController::class, 'show']);
});

// 🛡️ Auth (protégé par rate limiter)
Route::middleware('throttle:auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/two-factor-challenge', [AuthController::class, 'twoFactorChallenge']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);
});

// Authentifié
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::put('/profile', [AuthController::class, 'updateProfile']);
    // Preuve que l'adresse e-mail est bien à lui : code reçu à l'inscription ou au changement d'adresse
    Route::post('/email/verify', [AuthController::class, 'verifyEmail'])->middleware('throttle:contact-code');
    Route::post('/email/resend', [AuthController::class, 'resendEmailCode'])->middleware('throttle:contact-code');
    Route::delete('/email/pending', [AuthController::class, 'cancelEmailChange']);
    // Photo de profil : avatar du site, image envoyée (WebP), ou retour aux initiales
    Route::put('/profile/photo/avatar', [PhotoController::class, 'avatar'])->middleware('throttle:20,1');
    Route::post('/profile/photo', [PhotoController::class, 'upload'])->middleware('throttle:10,1');
    Route::delete('/profile/photo', [PhotoController::class, 'destroy'])->middleware('throttle:20,1');

    // Loi 09-08 : droit d'accès et droit à l'effacement
    Route::get('/me/export', [AuthController::class, 'exportData']);
    Route::delete('/me', [AuthController::class, 'deleteAccount']);

    // Double authentification
    Route::get('/two-factor', [TwoFactorController::class, 'status']);
    Route::post('/two-factor/enable', [TwoFactorController::class, 'enable']);
    Route::post('/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:auth');
    Route::post('/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes']);
    Route::post('/two-factor/disable', [TwoFactorController::class, 'disable']);

    Route::get('/favorites', [FavoriteController::class, 'index']);
    Route::post('/favorites/{book}', [FavoriteController::class, 'toggle']);
    Route::get('/my-loans', [LoanController::class, 'myLoans']);
    Route::post('/loans', [LoanController::class, 'store'])->middleware('throttle:loans');

    // Demandes d'emprunt (assistant IA) : validées par l'admin
    Route::get('/my-loan-requests', [LoanRequestController::class, 'mine']);
    Route::post('/loan-requests', [LoanRequestController::class, 'store'])->middleware('throttle:ai');
    Route::post('/loan-requests/{loanRequest}/cancel', [LoanRequestController::class, 'cancel']);

    // Assistant IA
    Route::get('/assistant/status', [AiChatController::class, 'status']);
    Route::get('/assistant/conversation', [AiChatController::class, 'conversation']);
    Route::delete('/assistant/conversation', [AiChatController::class, 'reset']);
    Route::patch('/assistant/messages/{aiMessage}/done', [AiChatController::class, 'markDone']);
    Route::post('/assistant/chat', [AiChatController::class, 'chat'])->middleware('throttle:ai');

    // Avis
    Route::get('/my-reviews', [ReviewController::class, 'mine']);
    Route::post('/books/{book}/reviews', [ReviewController::class, 'store']);
    Route::delete('/reviews/{review}', [ReviewController::class, 'destroy']);
});

// Admin
// Double authentification obligatoire pour l'admin (ExigerDoubleAuthAdmin, ADMIN_REQUIRE_2FA)
Route::middleware(['auth:sanctum', 'role:admin', \App\Http\Middleware\ExigerDoubleAuthAdmin::class])->prefix('admin')->group(function () {
    Route::get('/dashboard', [AdminController::class, 'dashboard']);

    // Livres (la liste admin inclut les archivés, contrairement à /books public)
    Route::get('/books', [BookController::class, 'adminIndex']);
    Route::apiResource('books', BookController::class)->except(['index', 'show']);
    Route::post('/books/{book}/archive', [BookController::class, 'archive']);
    Route::post('/books/{book}/restore', [BookController::class, 'restore']);

    // Catégories
    Route::apiResource('categories', CategoryController::class)->except(['show']);
    Route::post('/categories/{category}/archive', [CategoryController::class, 'archive']);
    Route::post('/categories/{category}/restore', [CategoryController::class, 'restore']);

    // Prêts
    Route::get('/loans', [LoanController::class, 'index']);
    Route::post('/loans/{loan}/return', [LoanController::class, 'returnBook']);
    Route::post('/loans/{loan}/picked-up', [LoanController::class, 'pickedUp']);
    Route::delete('/loans/{loan}', [LoanController::class, 'destroy']);

    // Demandes d'emprunt faites via l'assistant
    Route::get('/loan-requests', [LoanRequestController::class, 'index']);
    Route::post('/loan-requests/{loanRequest}/approve', [LoanRequestController::class, 'approve']);
    Route::post('/loan-requests/{loanRequest}/reject', [LoanRequestController::class, 'reject']);

    // Utilisateurs
    // Journal de l'assistant IA (traçage)
    Route::get('/ai-traces', [\App\Http\Controllers\Api\AiTraceController::class, 'index']);
    Route::get('/ai-traces/stats', [\App\Http\Controllers\Api\AiTraceController::class, 'stats']);
    Route::get('/users', [AdminController::class, 'users']);
    Route::patch('/users/{user}/archive', [AdminController::class, 'archiveUser']);
    Route::patch('/users/{user}/restore', [AdminController::class, 'restoreUser']);
    Route::delete('/users/{user}', [AdminController::class, 'deleteUser']);

    // Sponsors
    Route::apiResource('sponsors', SponsorController::class)->except(['index', 'show']);

    // Bannière de la page d'accueil
    Route::get('/hero', [HeroController::class, 'adminIndex']);
    Route::put('/hero/settings', [HeroController::class, 'updateSettings']);
    Route::post('/hero/slides/reorder', [HeroController::class, 'reorder']);
    Route::post('/hero/slides', [HeroController::class, 'store']);
    Route::put('/hero/slides/{heroSlide}', [HeroController::class, 'update']);
    Route::delete('/hero/slides/{heroSlide}', [HeroController::class, 'destroy']);

    // Messages de contact
    Route::get('/contacts', [ContactController::class, 'index']);
    Route::patch('/contacts/{contactRequest}/read', [ContactController::class, 'markAsRead']);
    Route::delete('/contacts/{contactRequest}', [ContactController::class, 'destroy']);
});
