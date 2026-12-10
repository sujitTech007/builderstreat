<?php

use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\BuyerController;
use App\Http\Controllers\API\CatalogController;
use App\Http\Controllers\API\ChatController;
use App\Http\Controllers\API\PaymentController;
use App\Http\Controllers\API\SellerController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::prefix('auth')->middleware('throttle:10,1')->group(function () {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('register/{role}', [AuthController::class, 'register'])->whereIn('role', ['buyer', 'seller']);
        Route::post('otp/send', [AuthController::class, 'sendOtp']);
        Route::post('otp/resend', [AuthController::class, 'resendOtp']);
        Route::post('otp/verify', [AuthController::class, 'verifyOtp']);
        Route::post('{role}/otp/send', [AuthController::class, 'sendOtp'])->whereIn('role', ['buyer', 'seller']);
        Route::post('{role}/otp/verify', [AuthController::class, 'verifyOtp'])->whereIn('role', ['buyer', 'seller']);
    });

    Route::get('home', [CatalogController::class, 'home']);
    Route::get('categories', [CatalogController::class, 'categories']);
    Route::get('categories/{category}/products', [BuyerController::class, 'categoryProducts']);
    Route::get('products', [CatalogController::class, 'products']);
    Route::get('products/{product}', [CatalogController::class, 'product']);
    Route::get('subscription-plans', [CatalogController::class, 'plans']);
    Route::post('contact-messages', [CatalogController::class, 'submitContact'])->middleware('throttle:5,1');

    Route::middleware(['api.auth'])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::prefix('buyer')->middleware('api.role:buyer')->group(function () {
            Route::get('dashboard', [BuyerController::class, 'dashboard']);
            Route::get('profile', [BuyerController::class, 'profile']);
            Route::put('profile', [BuyerController::class, 'updateProfile']);
            Route::put('address', [BuyerController::class, 'saveAddress']);
            Route::put('bank-details', [BuyerController::class, 'updateBankDetails']);
            Route::get('categories', [BuyerController::class, 'categories']);
            Route::get('categories/{categoryId}/products', [BuyerController::class, 'categoryProducts'])->whereNumber('categoryId');
            Route::get('inquiries', [BuyerController::class, 'inquiries']);
            Route::post('products/{product}/inquiries', [BuyerController::class, 'createInquiry']);
            Route::get('inquiries/{inquiry}', [BuyerController::class, 'inquiry']);
            Route::patch('inquiries/{inquiry}/address', [BuyerController::class, 'updateInquiryAddress']);
            Route::get('wishlist', [BuyerController::class, 'wishlist']);
            Route::get('wishlist/count', [BuyerController::class, 'wishlistCount']);
            Route::get('wishlist/{productId}/status', [BuyerController::class, 'wishlistStatus'])->whereNumber('productId');
            Route::post('products/{product}/wishlist', [BuyerController::class, 'addWishlist']);
            Route::delete('wishlist/{productId}', [BuyerController::class, 'removeWishlist'])->whereNumber('productId');
            Route::get('orders', [BuyerController::class, 'orders']);
            Route::get('payments/subscriptions', [BuyerController::class, 'subscriptionPayments']);
            Route::get('payments/orders', [BuyerController::class, 'orderPayments']);
            Route::post('orders/{order}/pay', [PaymentController::class, 'payOrder']);
            Route::get('notifications', [BuyerController::class, 'notifications']);
            Route::patch('notifications/{notification}/read', [BuyerController::class, 'markNotificationRead']);
            Route::get('inquiries/{inquiry}/messages', [ChatController::class, 'messages']);
            Route::post('inquiries/{inquiry}/messages', [ChatController::class, 'send']);
        });

        Route::prefix('seller')->middleware('api.role:seller')->group(function () {
            Route::get('dashboard', [SellerController::class, 'dashboard']);
            Route::get('profile', [SellerController::class, 'profile']);
            Route::put('profile', [SellerController::class, 'updateProfile']);
            Route::put('address', [SellerController::class, 'saveAddress']);
            Route::put('bank-details', [SellerController::class, 'updateBankDetails']);
            Route::get('categories', [SellerController::class, 'categories']);
            Route::get('inquiries', [SellerController::class, 'inquiries']);
            Route::get('inquiries/{inquiry}', [SellerController::class, 'inquiry']);
            Route::patch('inquiries/{inquiry}/status', [SellerController::class, 'updateInquiryStatus']);
            Route::post('inquiries/{inquiry}/approve', [SellerController::class, 'approveInquiry']);
            Route::get('orders', [SellerController::class, 'orders']);
            Route::get('payments', [SellerController::class, 'payments']);
            Route::get('subscriptions', [SellerController::class, 'subscriptions']);
            Route::get('subscription-plans', [SellerController::class, 'plans']);
            Route::post('subscriptions', [PaymentController::class, 'subscribe']);
            Route::post('subscriptions/{subscription}/renew', [PaymentController::class, 'renew']);
            Route::get('notifications', [SellerController::class, 'notifications']);
            Route::patch('notifications/{notification}/read', [SellerController::class, 'markNotificationRead']);
            Route::get('inquiries/{inquiry}/messages', [ChatController::class, 'messages']);
            Route::post('inquiries/{inquiry}/messages', [ChatController::class, 'send']);

            Route::middleware('api.subscribed')->group(function () {
                Route::get('products', [SellerController::class, 'products']);
                Route::post('products', [SellerController::class, 'createProduct']);
                Route::get('products/{product}', [SellerController::class, 'product']);
                Route::match(['put', 'patch'], 'products/{product}', [SellerController::class, 'updateProduct']);
                Route::delete('products/{product}', [SellerController::class, 'deleteProduct']);
            });
        });
    });
});
