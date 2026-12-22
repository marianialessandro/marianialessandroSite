<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CapodannoController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:admin-login');

Route::post('/apps/auth/login', [AuthController::class, 'appsLogin'])->middleware('throttle:admin-login');
Route::middleware(['auth:web'])->prefix('apps/auth')->group(function () {
    Route::get('/me', [AuthController::class, 'appsMe']);
    Route::post('/logout', [AuthController::class, 'logout']);
});

Route::middleware(['auth:web', 'can:access-capodanno', 'throttle:120,1', 'cache.headers:no_store;private'])->prefix('capodanno')->group(function () {
    Route::get('/guests', [CapodannoController::class, 'index']);
    Route::post('/guests', [CapodannoController::class, 'store']);
    Route::patch('/guests/{guestId}', [CapodannoController::class, 'updateGuestEmail'])->whereNumber('guestId');
    Route::delete('/guests/{guestId}', [CapodannoController::class, 'deleteGuest'])->whereNumber('guestId');
    Route::post('/guests/import', [CapodannoController::class, 'import']);
    Route::post('/tickets', [CapodannoController::class, 'issue']);
    Route::post('/tickets/revoke', [CapodannoController::class, 'revoke']);
    Route::delete('/tickets', [CapodannoController::class, 'deleteTicket']);
    Route::get('/ticket', [CapodannoController::class, 'ticket']);
    Route::post('/ticket', [CapodannoController::class, 'ticket']);
});

Route::get('/posts', [PostController::class, 'index']);
Route::get('/posts/{post}', [PostController::class, 'show']);

Route::get('/uploads/{path}', [UploadController::class, 'show'])->where('path', '.*');

Route::middleware(['auth:web', 'admin'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);

    Route::get('/admin/posts', [PostController::class, 'adminIndex']);
    Route::get('/admin/posts/{post}', [PostController::class, 'adminShow']);
    Route::post('/uploads', [UploadController::class, 'store']);
    Route::post('/posts', [PostController::class, 'store']);
    Route::put('/posts/{post}', [PostController::class, 'update']);
    Route::delete('/posts/{post}', [PostController::class, 'destroy']);

    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::put('/users/{user}', [UserController::class, 'update']);
    Route::delete('/users/{user}', [UserController::class, 'destroy']);
});

Route::get('/health', function () {
    try {
        DB::select('select 1');
    } catch (Throwable $exception) {
        $payload = [
            'status' => 'error',
            'database' => 'unreachable',
        ];

        if (config('app.debug')) {
            $payload['message'] = $exception->getMessage();
        }

        return response()->json($payload, 500);
    }

    return response()->json([
        'status' => 'ok',
        'database' => 'connected',
    ]);
});

Route::middleware([\App\Http\Middleware\AuthenticateNutrition::class, 'admin', 'throttle:60,1'])->prefix('nutrition')->group(function () {
    Route::get('/openapi.json', [\App\Http\Controllers\NutritionController::class, 'openapi']);
    Route::get('/queries', [\App\Http\Controllers\NutritionController::class, 'index']);
    Route::get('/queries/{operation}', [\App\Http\Controllers\NutritionController::class, 'show']);
    Route::post('/queries/{operation}/execute', [\App\Http\Controllers\NutritionController::class, 'execute']);
});

Route::middleware(['auth:web', 'admin', 'throttle:10,1'])->prefix('nutrition/tokens')->group(function () {
    Route::get('/', [\App\Http\Controllers\NutritionTokenController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\NutritionTokenController::class, 'store']);
    Route::delete('/{token}', [\App\Http\Controllers\NutritionTokenController::class, 'destroy']);
});
