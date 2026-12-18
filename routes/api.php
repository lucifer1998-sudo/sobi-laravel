<?php

use App\Http\Controllers\Api\AmentiesController;
use App\Http\Controllers\Api\LeadsController;
use App\Http\Controllers\Api\LeasesController;
use App\Http\Controllers\Api\PropertiesController;
use App\Http\Controllers\Api\RentalApplicationsController;
use App\Http\Controllers\Api\RolesController;
use App\Http\Controllers\Api\SiteContentController;
use App\Http\Controllers\Api\UsersController;
use Illuminate\Support\Facades\Route;

// Hospitable calls this; it is authenticated by the HMAC signature, not a session.
Route::post('/webhooks/hospitable', [\App\Http\Controllers\Api\Webhooks\HospitableWebhookController::class, 'store']);
Route::post('/webhooks/stripe', [\App\Http\Controllers\Api\Webhooks\StripeWebhookController::class, 'store']);

// The guest's ID upload, through the signed link in the verification email.
// One signed URL serves both: the page reads the booking, then posts the files.
Route::middleware('signed')->group(function () {
    Route::get('/verification/{reference}', [\App\Http\Controllers\Api\BookingVerificationController::class, 'show'])
        ->name('bookings.verification');
    Route::post('/verification/{reference}', [\App\Http\Controllers\Api\BookingVerificationController::class, 'store'])
        ->middleware('throttle:10,1');
});

// A stay's condition statement, through the token in its email (or My
// Bookings): the form reads it, saves drafts, takes photos, then the signature.
Route::prefix('condition-statements/{token}')->middleware('throttle:60,1')->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\ConditionStatementFormController::class, 'show']);
    Route::post('draft', [\App\Http\Controllers\Api\ConditionStatementFormController::class, 'saveDraft']);
    Route::post('photos', [\App\Http\Controllers\Api\ConditionStatementFormController::class, 'storePhoto']);
    Route::get('photo', [\App\Http\Controllers\Api\ConditionStatementFormController::class, 'photo']);
    Route::post('submit', [\App\Http\Controllers\Api\ConditionStatementFormController::class, 'submit']);
});

// The rental application for a long stay, through the signed link on the
// booking. Same pattern: the wizard reads the booking, then posts the form.
Route::middleware('signed')->group(function () {
    Route::get('/booking-application/{reference}', [RentalApplicationsController::class, 'showForBooking'])
        ->name('bookings.application');
    Route::post('/booking-application/{reference}', [RentalApplicationsController::class, 'storeForBooking'])
        ->middleware('throttle:10,1');
});

Route::get('/properties', [PropertiesController::class, 'index']);
// Must stay above /properties/{id}, otherwise these are read as an id.
Route::get('/properties/locations', [PropertiesController::class, 'getLocations']);
Route::get('/properties/options', [PropertiesController::class, 'getOptions']);
Route::get('/properties/{id}', [PropertiesController::class, 'showPublic']);
Route::get('/properties/{id}/availability', [PropertiesController::class, 'availability']);
// Each discount code attempt asks Stripe, so guessing codes is rate limited.
Route::post('/properties/{id}/quote', [PropertiesController::class, 'quote'])->middleware('throttle:60,1');

// Public forms post enquiries here.
Route::post('/leads', [LeadsController::class, 'store']);
Route::post('/set-password', [\App\Http\Controllers\Api\SetPasswordController::class, 'store'])->middleware('throttle:10,1');

// The rental application wizard is a guest flow, so these three are open.
// The receipt is addressed by the random application_id, never the row id, and
// the upload endpoint is reachable only through a link signed by us.
Route::post('/applications', [RentalApplicationsController::class, 'store']);
Route::get('/applications/{applicationId}', [RentalApplicationsController::class, 'show']);
Route::post('/applications/{applicationId}/documents', [RentalApplicationsController::class, 'storeDocuments'])
    ->middleware('signed')
    ->name('applications.documents.store');

// The site copy the public pages read.
Route::get('/content', [SiteContentController::class, 'index']);

/**
 * Protected API routes - require authentication via Sanctum
 */
Route::middleware('auth:sanctum')->group(function () {

    Route::get('/user', [UsersController::class, 'getAuthUser']);

    // Managing accounts is for the backoffice only. Anyone can sign up, so a
    // signed-in guest must not reach these. UsersController adds the owner-only
    // rules (changing roles, touching an owner's account).
    Route::middleware('role.any:owner,staff')->group(function () {
        Route::get('/hosts', [UsersController::class, 'getHostsList']);
        Route::resource('users', UsersController::class);
        // Add POST route for updates to handle file uploads
        Route::post('users/{id}', [UsersController::class, 'update'])->where('id', '[0-9]+');
        Route::post('users/{id}/welcome-email', [UsersController::class, 'resendWelcome'])->where('id', '[0-9]+')->middleware('throttle:10,1');
        Route::get('roles', [RolesController::class, 'index']);
    });

    // Must stay above /leads/{id}, otherwise "sources" is read as an id.
    Route::get('leads/sources', [LeadsController::class, 'getSources']);
    Route::get('leads', [LeadsController::class, 'index']);
    Route::delete('leads/{id}', [LeadsController::class, 'destroy']);

    // The admin side of applications. Reading one application is public above,
    // because the applicant needs their own receipt without an account.
    Route::get('applications', [RentalApplicationsController::class, 'index']);
    Route::delete('applications/{applicationId}', [RentalApplicationsController::class, 'destroy']);
    Route::get('applications/{applicationId}/upload-link', [RentalApplicationsController::class, 'documentUploadLink']);
    Route::get('applications/{applicationId}/signature', [RentalApplicationsController::class, 'downloadSignature']);
    Route::get('applications/{applicationId}/documents/{documentId}', [RentalApplicationsController::class, 'downloadDocument']);

    Route::resource('amenities', AmentiesController::class)->middleware('role.any:owner,staff');

    Route::prefix('/a/listings/')->middleware('role.any:owner,staff')->group(function () {
        Route::get('table', [PropertiesController::class, 'getListingsTable']);
        // Must stay above POST {id}, otherwise "sync" is read as a listing id.
        Route::post('sync', [\App\Http\Controllers\Api\HospitableSyncController::class, 'properties']);
        Route::get('{id}/booking-settings', [\App\Http\Controllers\Api\BookingSettingsController::class, 'show']);
        Route::get('{id}/booking-settings/hospitable-fees', [\App\Http\Controllers\Api\BookingSettingsController::class, 'hospitableFees']);
        Route::post('{id}/booking-settings', [\App\Http\Controllers\Api\BookingSettingsController::class, 'update']);
        Route::post('{id}/blocked-dates', [\App\Http\Controllers\Api\BlockedDatesController::class, 'store']);
        Route::post('{id}/blocked-dates/{blockId}/delete', [\App\Http\Controllers\Api\BlockedDatesController::class, 'destroy']);
        Route::post('{id}/rates', [\App\Http\Controllers\Api\BlockedDatesController::class, 'updateRates']);
        Route::get('{id}', [PropertiesController::class, 'show']);
        Route::post('{id}', [PropertiesController::class, 'update']);
        Route::post('{id}/listed', [PropertiesController::class, 'updateListedStatus']);
        Route::post('{id}/translations/{locale}', [PropertiesController::class, 'updateTranslation']);
        Route::post('{id}/photos/update', [PropertiesController::class, 'updatePhotos']);
        Route::post('{id}/photos/upload', [PropertiesController::class, 'uploadPhotos']);
        Route::post('{id}/photos/refresh', [PropertiesController::class, 'refreshPhotos'])->middleware('throttle:10,1');
        Route::post('{id}/photo/delete', [PropertiesController::class, 'deletePhoto']);
    });

    // The editor reads the raw values for one language, not the merged ones the
    // public endpoint serves, so a save cannot write English into a translation.
    Route::get('a/content/{locale}', [SiteContentController::class, 'adminIndex']);
    Route::post('a/content/{section}', [SiteContentController::class, 'update']);

    // Guest booking on the website: saved cards, checkout, My bookings.
    Route::post('me/profile', [\App\Http\Controllers\Api\ProfileController::class, 'update']);
    Route::get('me/payment-methods', [\App\Http\Controllers\Api\GuestBookingsController::class, 'cards']);
    Route::post('me/payment-methods', [\App\Http\Controllers\Api\GuestBookingsController::class, 'saveCard'])->middleware('throttle:20,1');
    Route::post('me/payment-methods/{paymentMethodId}/delete', [\App\Http\Controllers\Api\GuestBookingsController::class, 'removeCard']);
    Route::post('me/payment-methods/bank', [\App\Http\Controllers\Api\GuestBookingsController::class, 'bankSetup'])->middleware('throttle:20,1');
    Route::get('me/bookings', [\App\Http\Controllers\Api\GuestBookingsController::class, 'index']);
    Route::get('me/bookings/{reference}', [\App\Http\Controllers\Api\GuestBookingsController::class, 'show']);
    Route::get('me/bookings/{reference}/verification-link', [\App\Http\Controllers\Api\GuestBookingsController::class, 'verificationLink']);
    Route::get('me/bookings/{reference}/application-link', [\App\Http\Controllers\Api\GuestBookingsController::class, 'applicationLink']);
    // An approved long-stay candidate pays the move-in payment.
    Route::get('me/bookings/{reference}/move-in', [\App\Http\Controllers\Api\GuestBookingsController::class, 'moveIn']);
    Route::post('me/bookings/{reference}/move-in', [\App\Http\Controllers\Api\GuestBookingsController::class, 'startMoveIn'])->middleware('throttle:20,1');
    Route::post('me/bookings/{reference}/move-in/confirm', [\App\Http\Controllers\Api\GuestBookingsController::class, 'confirmMoveIn']);
    Route::post('me/bookings/{reference}/move-in/zelle', [\App\Http\Controllers\Api\GuestBookingsController::class, 'zelleMoveIn']);
    Route::post('me/bookings/{reference}/move-in/zelle/sent', [\App\Http\Controllers\Api\GuestBookingsController::class, 'zelleSent']);
    // A declined, returned or overdue payment, paid from the link in the email.
    Route::get('me/bookings/{reference}/payments/{sequence}', [\App\Http\Controllers\Api\GuestBookingsController::class, 'outstanding'])->whereNumber('sequence');
    Route::post('me/bookings/{reference}/payments/{sequence}', [\App\Http\Controllers\Api\GuestBookingsController::class, 'payOutstanding'])->whereNumber('sequence')->middleware('throttle:20,1');
    Route::post('me/bookings/{reference}/payments/{sequence}/confirm', [\App\Http\Controllers\Api\GuestBookingsController::class, 'confirmOutstanding'])->whereNumber('sequence');
    Route::post('me/bookings/{reference}/payment-method', [\App\Http\Controllers\Api\GuestBookingsController::class, 'changePaymentMethod']);
    Route::get('me/bookings/{reference}/review', [\App\Http\Controllers\Api\GuestBookingsController::class, 'review']);
    Route::post('me/bookings/{reference}/review', [\App\Http\Controllers\Api\GuestBookingsController::class, 'storeReview'])->middleware('throttle:10,1');
    Route::post('bookings', [\App\Http\Controllers\Api\GuestBookingsController::class, 'store'])->middleware('throttle:20,1');
    Route::post('bookings/{reference}/confirm', [\App\Http\Controllers\Api\GuestBookingsController::class, 'confirm']);

    Route::prefix('a/settings')->middleware('role.any:owner,staff')->group(function () {
        Route::get('rules', [\App\Http\Controllers\Api\SettingsController::class, 'rules']);
        Route::post('rules', [\App\Http\Controllers\Api\SettingsController::class, 'updateRules']);
        Route::get('emails', [\App\Http\Controllers\Api\SettingsController::class, 'emails']);
        Route::get('emails/{key}', [\App\Http\Controllers\Api\SettingsController::class, 'email']);
        Route::post('emails/{key}', [\App\Http\Controllers\Api\SettingsController::class, 'updateEmail']);
    });

    Route::prefix('/a')->middleware('role.any:owner,staff')->group(function () {
        Route::get('condition-statements', [\App\Http\Controllers\Api\ConditionStatementsController::class, 'index']);
        Route::get('condition-statements/{id}', [\App\Http\Controllers\Api\ConditionStatementsController::class, 'show'])->whereNumber('id');
        Route::get('condition-statements/{id}/file', [\App\Http\Controllers\Api\ConditionStatementsController::class, 'file'])->whereNumber('id');
        Route::get('condition-statements/{id}/pdf', [\App\Http\Controllers\Api\ConditionStatementsController::class, 'pdf'])->whereNumber('id');
        Route::post('condition-statements/{id}/countersign', [\App\Http\Controllers\Api\ConditionStatementsController::class, 'countersign'])->whereNumber('id');
        Route::delete('condition-statements/{id}', [\App\Http\Controllers\Api\ConditionStatementsController::class, 'destroy'])->whereNumber('id');
        Route::post('bookings/{bookingId}/condition-statement', [\App\Http\Controllers\Api\ConditionStatementsController::class, 'send'])->whereNumber('bookingId');
        Route::get('listings/{propertyId}/condition-statement', [\App\Http\Controllers\Api\ConditionStatementsController::class, 'template']);
        Route::get('listings/{propertyId}/reviews', [\App\Http\Controllers\Api\ReviewsController::class, 'index']);
        Route::post('listings/{propertyId}/reviews/sync', [\App\Http\Controllers\Api\ReviewsController::class, 'sync'])->middleware('throttle:6,1');
        Route::post('reviews/{id}', [\App\Http\Controllers\Api\ReviewsController::class, 'update']);
        Route::post('reviews/{id}/reply', [\App\Http\Controllers\Api\ReviewsController::class, 'reply']);
        Route::delete('reviews/{id}', [\App\Http\Controllers\Api\ReviewsController::class, 'destroy']);
        Route::post('listings/{propertyId}/condition-statement', [\App\Http\Controllers\Api\ConditionStatementsController::class, 'saveTemplate']);
    });

    Route::prefix('/a/bookings')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\BookingsController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Api\BookingsController::class, 'store']);
        // Must stay above {id}, otherwise these are read as booking ids.
        Route::get('calendar', [\App\Http\Controllers\Api\BookingsController::class, 'calendar']);
        Route::get('listings', [\App\Http\Controllers\Api\BookingsController::class, 'listings']);
        Route::post('calendar/sync/{propertyId}', [\App\Http\Controllers\Api\BookingsController::class, 'syncCalendar'])->middleware('throttle:60,1');
        Route::get('{id}', [\App\Http\Controllers\Api\BookingsController::class, 'show'])->whereNumber('id');
        Route::post('{id}/{action}', [\App\Http\Controllers\Api\BookingsController::class, 'action'])
            ->whereNumber('id')
            ->whereIn('action', ['accept', 'reject', 'verify', 'cancel', 'mark-refunded', 'mark-deposit-returned', 'resend-verification', 'resend-payment-link']);
        Route::get('{id}/documents/{documentId}', [\App\Http\Controllers\Api\BookingsController::class, 'document'])->whereNumber(['id', 'documentId']);
        Route::get('{id}/cancellation-refund', [\App\Http\Controllers\Api\BookingsController::class, 'cancellationRefund'])->whereNumber('id');
        Route::post('{id}/payments/{sequence}/mark-paid', [\App\Http\Controllers\Api\BookingsController::class, 'markPaymentPaid'])->whereNumber(['id', 'sequence']);
    });

    Route::prefix('/a/leases')->group(function () {
        Route::get('/', [LeasesController::class, 'index']);
        Route::get('{signatureId}', [LeasesController::class, 'show']);
    });

});
