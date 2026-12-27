<?php

use App\Http\Controllers\Api\AcquisitionController;
use App\Http\Controllers\Api\AnnouncementController;
use App\Http\Controllers\Api\AppVersionController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CommentController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\ConcoursController;
use App\Http\Controllers\Api\FormationController;
use App\Http\Controllers\Api\InscriptionController;
use App\Http\Controllers\Api\MatiereController;
use App\Http\Controllers\Api\MinistereController;
use App\Http\Controllers\Api\MobileMoneyController;
use App\Http\Controllers\Api\NiveauController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OcrController;
use App\Http\Controllers\Api\PaiementController;
use App\Http\Controllers\Api\PreparationController;
use App\Http\Controllers\Api\PushTokenController;
use App\Http\Controllers\Api\SebpayCredentialController;
use App\Http\Controllers\Api\SebpayWebhookController;
use App\Http\Controllers\Api\SecuritySettingController;
use App\Http\Controllers\Api\StatsController;
use App\Http\Controllers\Api\SujetController;
use App\Http\Controllers\Api\TypeConcoursController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::middleware('throttle:auth')->prefix('auth')->group(function (): void {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login', [AuthController::class, 'login']);
        Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
        Route::post('reset-password', [AuthController::class, 'resetPassword']);
    });

    // Compteur à part : les essais de code ne doivent pas bloquer la connexion qui suit.
    Route::middleware('throttle:password-otp')->prefix('auth')->group(function (): void {
        Route::post('password-otp', [AuthController::class, 'sendPasswordOtp']);
        Route::post('password-otp/verify', [AuthController::class, 'verifyPasswordOtp']);
    });

    Route::get('app-version', AppVersionController::class);
    Route::get('security/gestures', [SecuritySettingController::class, 'show']);

    // Routes publiques sensibles : limite par adresse IP seule.
    Route::middleware('throttle:sensitive')->group(function (): void {
        Route::post('security/gestures/verify', [SecuritySettingController::class, 'verify']);
        Route::post('auth/register-super-admin', [SecuritySettingController::class, 'registerSuperAdmin']);
        Route::post('companies/self-service', [CompanyController::class, 'selfStore']);
    });

    Route::get('sujets/{sujet}/file', [SujetController::class, 'file'])
        ->middleware('signed')
        ->name('sujets.file');

    // Authentifiée par la signature SebPay.
    Route::post('webhooks/sebpay/{company}', SebpayWebhookController::class)->name('webhooks.sebpay');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::prefix('auth')->group(function (): void {
            Route::get('me', [AuthController::class, 'me']);
            Route::patch('me', [AuthController::class, 'updateMe']);
            Route::put('password', [AuthController::class, 'updatePassword']);
            Route::post('logout', [AuthController::class, 'logout']);
        });

        Route::patch('security/settings', [SecuritySettingController::class, 'update']);

        Route::post('companies/toggle-active', [CompanyController::class, 'toggleActive']);
        Route::post('companies/{company}/validate', [CompanyController::class, 'validateCompany']);
        Route::post('companies/{company}/reject', [CompanyController::class, 'rejectCompany']);
        Route::get('companies/{company}/sebpay', [SebpayCredentialController::class, 'show']);
        Route::put('companies/{company}/sebpay', [SebpayCredentialController::class, 'update']);
        Route::delete('companies/{company}/sebpay', [SebpayCredentialController::class, 'destroy']);
        Route::apiResource('companies', CompanyController::class);

        Route::post('users/toggle-active', [UserController::class, 'toggleActive']);
        Route::post('users/{user}/password-reset', [UserController::class, 'sendPasswordReset']);
        Route::apiResource('users', UserController::class);

        $catalogue = [
            'types-concours' => TypeConcoursController::class,
            'ministeres' => MinistereController::class,
            'niveaux' => NiveauController::class,
            'concours' => ConcoursController::class,
            'matieres' => MatiereController::class,
            'sujets' => SujetController::class,
            'formations' => FormationController::class,
            'mobile-money' => MobileMoneyController::class,
        ];

        foreach ($catalogue as $uri => $controller) {
            Route::post("{$uri}/toggle-active", [$controller, 'toggleActive']);
            Route::apiResource($uri, $controller)->parameters([$uri => 'id']);
        }

        Route::get('preparation', [PreparationController::class, 'show']);
        Route::patch('preparation', [PreparationController::class, 'update']);
        Route::get('preparation/candidats', [PreparationController::class, 'candidates']);

        Route::get('sujets/{sujet}/access', [SujetController::class, 'access']);
        Route::get('concours/{concours}/matieres', [AcquisitionController::class, 'matieresOfConcours']);

        Route::apiResource('inscriptions', InscriptionController::class)->only(['index', 'store', 'destroy']);

        Route::prefix('me/acquisitions')->controller(AcquisitionController::class)->group(function (): void {
            Route::get('concours', 'concours');
            Route::get('niveaux', 'niveaux');
            Route::get('matieres', 'matieres');
            Route::get('sujets', 'sujets');
            Route::get('offline', 'offline');
        });

        Route::prefix('paiements')->controller(PaiementController::class)->group(function (): void {
            Route::get('mine', 'mine');
            Route::get('for-target', 'forTarget');
            Route::get('target-name', 'targetName');
            Route::post('sessions', 'initiate');
            Route::post('{paiement}/proof', 'submitProof');
            Route::post('{paiement}/cancel', 'cancel');
            Route::post('{paiement}/sync', 'sync');
            Route::delete('{paiement}/mine', 'hide');
            Route::post('{paiement}/validate', 'validatePayment');
            Route::post('{paiement}/reject', 'reject');
            Route::get('/', 'index');
            Route::get('{paiement}', 'show');
            Route::delete('{paiement}', 'destroy');
        });

        Route::post('payments/ocr', OcrController::class)->middleware('throttle:ocr');

        Route::post('announcements/{announcement}/like', [AnnouncementController::class, 'toggleLike']);
        Route::get('announcements/{announcement}/comments', [CommentController::class, 'index']);
        Route::post('announcements/{announcement}/comments', [CommentController::class, 'store']);
        Route::apiResource('announcements', AnnouncementController::class);
        Route::post('comments/{comment}/like', [CommentController::class, 'toggleLike']);
        Route::delete('comments/{comment}', [CommentController::class, 'destroy']);

        Route::prefix('notifications')->controller(NotificationController::class)->group(function (): void {
            Route::get('/', 'index');
            Route::get('unread-count', 'unreadCount');
            Route::post('read-all', 'markAllRead');
            Route::post('{notification}/read', 'markRead');
        });

        Route::post('push-tokens', [PushTokenController::class, 'store']);
        Route::delete('push-tokens', [PushTokenController::class, 'destroy']);

        Route::get('stats/platform', [StatsController::class, 'platform']);
        Route::get('stats/companies', [StatsController::class, 'perCompany']);
    });
});
