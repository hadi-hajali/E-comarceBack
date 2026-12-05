<?php

use App\Http\Controllers\Api\V1\AdminController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\StorefrontController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/store', [StorefrontController::class, 'bootstrap']);
    Route::get('/home', [StorefrontController::class, 'home']);
    Route::get('/categories', [StorefrontController::class, 'categories']);
    Route::get('/products', [StorefrontController::class, 'products']);
    Route::get('/products/{slug}', [StorefrontController::class, 'product']);
    Route::get('/pages/{slug}', [StorefrontController::class, 'page']);
    Route::get('/shipping-zones', [StorefrontController::class, 'shippingZones']);
    Route::post('/orders', [OrderController::class, 'checkout'])->middleware('throttle:20,1');
    Route::post('/orders/track', [OrderController::class, 'track'])->middleware('throttle:20,1');
    Route::post('/returns', [OrderController::class, 'requestReturn'])->middleware('throttle:10,1');

    Route::prefix('admin')->group(function (): void {
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
        Route::middleware(['auth:sanctum', 'admin'])->group(function (): void {
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::get('/me', [AuthController::class, 'me']);
            Route::put('/password', [AuthController::class, 'changePassword']);
            Route::get('/dashboard', [AdminController::class, 'dashboard']);
            Route::get('/products', [AdminController::class, 'products']);
            Route::post('/products', [AdminController::class, 'createProduct']);
            Route::put('/products/{product}', [AdminController::class, 'updateProduct']);
            Route::delete('/products/{product}', [AdminController::class, 'deleteProduct']);
            Route::post('/products/{product}/variants', [AdminController::class, 'saveVariants']);
            Route::delete('/products/{product}/variants', [AdminController::class, 'deleteVariants']);
            Route::get('/categories', [AdminController::class, 'categories']);
            Route::post('/categories', [AdminController::class, 'createCategory']);
            Route::put('/categories/{category}', [AdminController::class, 'updateCategory']);
            Route::delete('/categories/{category}', [AdminController::class, 'deleteCategory']);
            Route::get('/brands', [AdminController::class, 'brands']);
            Route::post('/brands', [AdminController::class, 'createBrand']);
            Route::put('/brands/{brand}', [AdminController::class, 'updateBrand']);
            Route::delete('/brands/{brand}', [AdminController::class, 'deleteBrand']);
            Route::get('/tags', [AdminController::class, 'tags']);
            Route::post('/tags', [AdminController::class, 'createTag']);
            Route::put('/tags/{tag}', [AdminController::class, 'updateTag']);
            Route::delete('/tags/{tag}', [AdminController::class, 'deleteTag']);
            Route::get('/orders', [AdminController::class, 'orders']);
            Route::put('/orders/{order}/status', [AdminController::class, 'updateOrderStatus']);
            Route::get('/orders/{order}/invoice', [AdminController::class, 'invoice']);
            Route::get('/orders-export', [AdminController::class, 'exportOrders']);
            Route::get('/returns', [AdminController::class, 'returns']);
            Route::put('/returns/{returnRequest}', [AdminController::class, 'updateReturn']);
            Route::get('/settings', [AdminController::class, 'settings']);
            Route::put('/settings', [AdminController::class, 'updateSettings']);
            Route::get('/homepage-sections', [AdminController::class, 'homepageSections']);
            Route::post('/homepage-sections', [AdminController::class, 'createHomepageSection']);
            Route::put('/homepage-sections/reorder', [AdminController::class, 'reorderHomepageSections']);
            Route::put('/homepage-sections/{section}', [AdminController::class, 'updateHomepageSection']);
            Route::delete('/homepage-sections/{section}', [AdminController::class, 'deleteHomepageSection']);
            Route::get('/shipping-zones', [AdminController::class, 'shippingZones']);
            Route::post('/shipping-zones', [AdminController::class, 'createShippingZone']);
            Route::put('/shipping-zones/{zone}', [AdminController::class, 'updateShippingZone']);
            Route::delete('/shipping-zones/{zone}', [AdminController::class, 'deleteShippingZone']);
            Route::get('/media', [AdminController::class, 'media']);
            Route::post('/media', [AdminController::class, 'uploadMedia']);
            Route::delete('/media/{media}', [AdminController::class, 'deleteMedia']);
            Route::get('/notifications', [AdminController::class, 'notifications']);
            Route::put('/notifications/{notification}/read', [AdminController::class, 'readNotification']);
        });
    });
});
