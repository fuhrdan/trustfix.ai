<?php

//*****************************************************************************
//*8 Endpoints hum, the data flows,
//** Tokens guard where no one goes.
//** Requests arrive, responses fly,
//** APIs connect earth to sky
//*****************************************************************************

use App\Http\Controllers\AdminBadgeController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminDocumentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AdminPartnerIntegrationController;
use App\Http\Controllers\ChangeOrderController;
use App\Http\Controllers\ContractorProfileController;
use App\Http\Controllers\ContractorInvitationController;
use App\Http\Controllers\ContractorDashboardController;
use App\Http\Controllers\DisputeController;
use App\Http\Controllers\HandymanController;
use App\Http\Controllers\JobController;
use App\Http\Controllers\JobWorkspaceController;
use App\Http\Controllers\ProfileClaimController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\PropertyController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\JobEstimateController;
use App\Http\Controllers\EstimatePricingProfileController;
use App\Http\Controllers\MaterialPriceController;
use App\Http\Controllers\EstimateTrainingDataController;
use App\Http\Controllers\EstimateAccuracyController;
use App\Http\Controllers\LoginSecurityController;
use App\Http\Controllers\OperationsController;
use App\Http\Controllers\OidcController;
use App\Http\Controllers\PartnerApiController;
use App\Http\Controllers\PrivateFileController;
use App\Http\Controllers\SupportCaseController;
use App\Http\Middleware\AdminAuditMiddleware;
use Illuminate\Support\Facades\Route;

// Public routes
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
Route::post('/login', [AuthController::class, 'login']);
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');
Route::post('/email/verification-notification', [AuthController::class, 'resendVerification'])
    ->middleware('throttle:6,1');
Route::get('/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
    ->middleware('throttle:6,1')
    ->name('verification.verify');
Route::post('/auth/oidc/complete', [OidcController::class, 'complete'])
    ->middleware('throttle:10,1');
Route::post('/contractor-invitations/accept', [ContractorInvitationController::class, 'accept'])
    ->middleware('throttle:10,1');

Route::get('/contractors', [ContractorProfileController::class, 'index']);
Route::get('/contractors/{id}', [ContractorProfileController::class, 'show']);
Route::get('/contractors/{id}/reviews', [ReviewController::class, 'contractorReviews']);
Route::get('/payments/config', [PaymentController::class, 'publicConfig']);
Route::post('/stripe/webhook', [PaymentController::class, 'webhook']);

// Partner credentials are intentionally separate from customer JWTs. Each
// route checks a scoped, revocable client credential and never impersonates a
// customer account without an explicit member-account mapping.
Route::prefix('/partner/v1')->middleware(['partner.auth'])->group(function () {
    Route::post('/service-requests', [PartnerApiController::class, 'createServiceRequest'])
        ->middleware('partner.scope:service_requests:write');
    Route::get('/service-requests/{externalRequestId}', [PartnerApiController::class, 'showServiceRequest'])
        ->middleware('partner.scope:service_requests:read');
    Route::get('/service-requests/{externalRequestId}/activities', [PartnerApiController::class, 'activities'])
        ->middleware('partner.scope:service_requests:read');
    Route::post('/service-requests/{externalRequestId}/schedule', [PartnerApiController::class, 'recordSchedule'])
        ->middleware('partner.scope:service_requests:schedule');
});

// M3 contract. Use separate credentials containing only integration:* scopes.
Route::prefix('/partner/v2')->middleware(['throttle:120,1,trustfix-v2-ip','partner.auth:v2', \App\Http\Middleware\EnsurePartnerV2Enabled::class])->group(function () {
    $v2 = \App\Http\Controllers\PartnerV2Controller::class;
    Route::get('/capabilities', [$v2, 'capabilities']);
    Route::get('/services', [$v2, 'services'])->middleware('partner.scope:integration:read');
    Route::get('/service-requests', [$v2, 'index'])->middleware('partner.scope:integration:read');
    Route::post('/service-requests', [$v2, 'store'])->middleware('partner.scope:integration:write');
    Route::get('/service-requests/{externalRequestId}', [$v2, 'show'])->middleware('partner.scope:integration:read');
    Route::get('/service-requests/{externalRequestId}/appointments', [$v2, 'appointments'])
        ->middleware('partner.scope:integration:appointments:read');
    Route::get('/service-requests/{externalRequestId}/appointment-intents', [$v2, 'intents'])
        ->middleware('partner.scope:integration:appointments:read');
    Route::post('/service-requests/{externalRequestId}/appointment-intents', [$v2, 'requestAppointment'])
        ->middleware('partner.scope:integration:appointments:request,integration:appointments:read');
    Route::get('/service-requests/{externalRequestId}/events', [$v2, 'events'])->middleware('partner.scope:integration:read');
});

// Personal OAuth calendar routes deliberately separate from the administrator
// audit-input logger: authorization codes and state must never be stored there.
Route::prefix('/calendar/connections')->middleware(['auth:api','account.active','throttle:30,1,trustfix-calendar-connect'])->group(function () {
    $controller = \App\Http\Controllers\CalendarConnectionController::class;
    Route::get('/', [$controller,'index']);
    Route::post('/{provider}/start', [$controller,'start']);
    Route::post('/{provider}/finish', [$controller,'finish']);
    Route::post('/{provider}/disconnect', [$controller,'disconnect']);
    Route::post('/{provider}/sync', [$controller,'sync']);
});

// Protected routes
Route::middleware(['auth:api', 'account.active', AdminAuditMiddleware::class])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/me/update', [AuthController::class, 'updateMe']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/refresh', [AuthController::class, 'refresh']);
    Route::post('/auth/oidc/link', [OidcController::class, 'link'])->middleware('throttle:10,1');
    Route::get('/notifications/messages', [JobWorkspaceController::class, 'messageSummary']);

    Route::get('/private-files/job-images/{image}', [PrivateFileController::class, 'jobImage']);
    Route::get('/private-files/property-images/{image}', [PrivateFileController::class, 'propertyImage']);
    Route::get('/private-files/contractor-documents/{document}', [PrivateFileController::class, 'contractorDocument']);
    Route::get('/private-files/handyman-documents/{document}', [PrivateFileController::class, 'handymanDocument']);
    Route::get('/private-files/profile-claim-documents/{claim}', [PrivateFileController::class, 'profileClaimDocument']);

    Route::get('/jobs/my', [JobController::class, 'myJobs']);
    Route::get('/jobs/available', [JobController::class, 'availableJobs']);
    Route::get('/jobs/nearby', [JobController::class, 'nearbyHandymen']);
    Route::get('/jobs/{id}', [JobController::class, 'show']);
    Route::get('/jobs/{id}/workspace', [JobWorkspaceController::class, 'show']);

    Route::middleware('throttle:60,1,trustfix-scheduling')->group(function () {
        Route::get('/calendar/appointments', [\App\Http\Controllers\AppointmentController::class, 'calendar']);
        Route::get('/jobs/{id}/appointments', [\App\Http\Controllers\AppointmentController::class, 'show'])->whereNumber('id');
        Route::post('/jobs/{id}/appointments', [\App\Http\Controllers\AppointmentController::class, 'store'])->whereNumber('id');
        Route::post('/jobs/{id}/appointments/start-next', [\App\Http\Controllers\AppointmentController::class, 'startNext'])->whereNumber('id');
        Route::post('/jobs/{id}/appointments/{appointmentId}/{action}', [\App\Http\Controllers\AppointmentController::class, 'action'])
            ->whereNumber(['id', 'appointmentId'])->where('action', 'confirm|reschedule|cancel|finish');
    });
    Route::get('/jobs/{id}/messages', [JobWorkspaceController::class, 'messages']);
    Route::post('/jobs/{id}/messages', [JobWorkspaceController::class, 'storeMessage']);
    Route::get('/jobs/{id}/activities', [JobWorkspaceController::class, 'activities']);
    Route::get('/jobs/{id}/estimate', [JobEstimateController::class, 'show']);
    Route::post('/jobs/{id}/estimate/analyze', [JobEstimateController::class, 'analyze']);
    Route::put('/jobs/{id}/estimate', [JobEstimateController::class, 'update']);
    Route::post('/jobs/{id}/estimate/quote', [JobEstimateController::class, 'quote']);
    Route::post('/jobs/{id}/estimate/accept', [JobEstimateController::class, 'accept']);
    Route::post('/jobs/{id}/estimate/actuals', [JobEstimateController::class, 'actuals']);
    Route::get('/jobs/{id}/estimate/revisions', [JobEstimateController::class, 'revisions']);
    Route::get('/estimate-pricing-profile', [EstimatePricingProfileController::class, 'show']);
    Route::put('/estimate-pricing-profile', [EstimatePricingProfileController::class, 'update']);

    // Job creation and image upload are authenticated-user actions.
    // The controller still checks ownership for update/upload/delete.
    Route::post('/jobs', [JobController::class, 'postJob']);
    Route::put('/jobs/{id}', [JobController::class, 'update']);
    Route::post('/jobs/{id}/images', [JobController::class, 'uploadImages']);
    Route::delete('/jobs/{jobId}/images/{imageId}', [JobController::class, 'deleteImage']);
    Route::post('/properties/{id}/images', [PropertyController::class, 'uploadImage']);
    Route::delete('/property-images/{imageId}', [PropertyController::class, 'deleteImage']);

    Route::get('/contractor/profile', [ContractorProfileController::class, 'myProfile']);
    Route::post('/contractor/profile', [ContractorProfileController::class, 'storeOrUpdate']);
    Route::get('/contractor/documents', [ContractorProfileController::class, 'myDocuments']);
    Route::post('/contractor/documents', [ContractorProfileController::class, 'uploadDocument']);
    Route::get('/contractor/dashboard', [ContractorDashboardController::class, 'show']);
    Route::post('/contractor/payout-account', [PaymentController::class, 'createConnectAccount']);
    Route::post('/contractor/payout-account/refresh', [PaymentController::class, 'refreshConnectAccount']);
    Route::middleware('throttle:30,1,trustfix-payments')->group(function () {
        Route::post('/jobs/{id}/payment-agreement', [PaymentController::class, 'proposeAgreement'])->whereNumber('id');
        Route::post('/payment-agreements/{agreementId}/decisions', [PaymentController::class, 'recordAgreementDecision'])
            ->whereNumber('agreementId');
        Route::post('/jobs/{id}/payment-intent', [PaymentController::class, 'createIntent'])->whereNumber('id');
        Route::get('/jobs/{id}/payment-intent', [PaymentController::class, 'checkoutStatus'])->whereNumber('id');
    });

    Route::post('/jobs/{id}/change-orders', [ChangeOrderController::class, 'store']);
    Route::post('/change-orders/{id}/status', [ChangeOrderController::class, 'updateStatus']);

    Route::post('/reports', [ReportController::class, 'store']);
    Route::get('/reports/my', [ReportController::class, 'myReports']);

    Route::post('/support-cases', [SupportCaseController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/support-cases/my', [SupportCaseController::class, 'myCases']);

    Route::post('/jobs/{id}/disputes', [DisputeController::class, 'store']);
    Route::get('/disputes/my', [DisputeController::class, 'myDisputes']);

    Route::middleware(['role:handyman'])->group(function () {
        Route::get('/handyman/profile', [HandymanController::class, 'profile']);
        Route::post('/handyman/profile', [HandymanController::class, 'updateProfile']);
        Route::post('/handyman/skills', [HandymanController::class, 'updateSkills']);
        Route::post('/handyman/documents', [HandymanController::class, 'uploadDocument']);

        Route::post('/contractors/{id}/claim', [ProfileClaimController::class, 'store']);
        Route::get('/profile-claims/my', [ProfileClaimController::class, 'myClaims']);
    });

    Route::middleware(['role:handyman,company'])->group(function () {
        Route::post('/jobs/{id}/accept', [JobController::class, 'acceptJob']);
        Route::post('/jobs/{id}/start', [JobController::class, 'startJob']);
        Route::post('/jobs/{id}/complete', [JobController::class, 'completeJob']);
    });

    Route::middleware(['role:customer,company'])->group(function () {
        Route::post('/jobs/{id}/cancel', [JobController::class, 'cancelJob']);
        Route::post('/jobs/{id}/review', [ReviewController::class, 'store']);
        Route::get('/reviews/my', [ReviewController::class, 'myReviews']);
    });

    Route::middleware(['role:customer,handyman,company,admin'])->group(function () {
        Route::post('/jobs/{id}/status', [JobController::class, 'updateStatus']);
        Route::delete('/jobs/{id}', [JobController::class, 'destroy']);
    });

    Route::middleware(['role:admin'])->group(function () {
        Route::get('/admin/partner-clients', [AdminPartnerIntegrationController::class, 'index']);
        Route::post('/admin/partner-clients', [AdminPartnerIntegrationController::class, 'store']);
        Route::put('/admin/partner-clients/{id}', [AdminPartnerIntegrationController::class, 'update']);
        Route::post('/admin/partner-clients/{id}/activation', [AdminPartnerIntegrationController::class, 'activation']);
        Route::post('/admin/partner-clients/{id}/rotate-api-token', [AdminPartnerIntegrationController::class, 'rotateApiToken']);
        Route::post('/admin/partner-clients/{id}/rotate-webhook-secret', [AdminPartnerIntegrationController::class, 'rotateWebhookSecret']);
        Route::get('/admin/partner-clients/{id}/member-accounts', [AdminPartnerIntegrationController::class, 'memberAccounts']);
        Route::post('/admin/partner-clients/{id}/member-accounts', [AdminPartnerIntegrationController::class, 'storeMemberAccount']);

        Route::get('/admin/contractor-invitations', [ContractorInvitationController::class, 'index']);
        Route::post('/admin/contractor-invitations', [ContractorInvitationController::class, 'store']);
        Route::post('/admin/contractor-invitations/{id}/revoke', [ContractorInvitationController::class, 'revoke']);

        Route::get('/admin/operations/summary', [OperationsController::class, 'summary']);
        Route::get('/admin/audit-logs', [OperationsController::class, 'auditLogs']);
        Route::get('/admin/support-cases', [OperationsController::class, 'supportCases']);
        Route::patch('/admin/support-cases/{id}', [OperationsController::class, 'updateSupportCase']);

        Route::get('/admin/login-security/summary', [LoginSecurityController::class, 'summary']);
        Route::get('/admin/login-security/attempts', [LoginSecurityController::class, 'attempts']);
        Route::get('/admin/login-security/blocked-ips', [LoginSecurityController::class, 'blockedIps']);
        Route::post('/admin/login-security/blocked-ips', [LoginSecurityController::class, 'block']);
        Route::delete('/admin/login-security/blocked-ips/{id}', [LoginSecurityController::class, 'unblock']);

        Route::get('/admin/dashboard/stats', [AdminDashboardController::class, 'stats']);
        Route::get('/admin/dashboard/activity', [AdminDashboardController::class, 'activity']);
        Route::get('/admin/users', [AdminDashboardController::class, 'users']);
        Route::delete('/admin/users/{id}', [AdminDashboardController::class, 'deleteUser']);
        Route::get('/admin/contractors', [AdminDashboardController::class, 'contractors']);
        Route::get('/admin/jobs', [AdminDashboardController::class, 'jobs']);
        Route::get('/admin/jobs/{id}', [AdminDashboardController::class, 'getJob']);
        Route::get('/admin/jobs/{id}/payment-release', [PaymentController::class, 'releaseStatus'])
            ->whereNumber('id');
        Route::post('/admin/payments/{paymentId}/release', [PaymentController::class, 'releasePayment'])
            ->whereNumber('paymentId')
            ->middleware('throttle:10,1,trustfix-payment-releases');
        Route::post('/admin/payments/{paymentId}/refund', [PaymentController::class, 'refundPayment'])
            ->whereNumber('paymentId')
            ->middleware('throttle:5,1,trustfix-payment-refunds');
        Route::put('/admin/jobs/{id}', [AdminDashboardController::class, 'updateJob']);
        Route::delete('/admin/jobs/{id}', [JobController::class, 'destroy']);
        
        Route::get('/admin/profile-claims/pending', [ProfileClaimController::class, 'pending']);
        Route::post('/admin/profile-claims/{id}/status', [ProfileClaimController::class, 'updateStatus']);

        Route::get('/admin/documents', [AdminDocumentController::class, 'index']);
        Route::get('/admin/documents/pending', [AdminDocumentController::class, 'pending']);
        Route::get('/admin/documents/{id}', [AdminDocumentController::class, 'show']);
        Route::post('/admin/documents/{id}/status', [AdminDocumentController::class, 'updateStatus']);
        Route::post('/admin/contractor-documents/{id}/status', [AdminDashboardController::class, 'updateContractorDocumentStatus']);

        Route::get('/admin/badges', [AdminBadgeController::class, 'index']);
        Route::post('/admin/badges', [AdminBadgeController::class, 'store']);
        Route::post('/admin/contractors/{id}/badges', [AdminBadgeController::class, 'assign']);
        Route::delete('/admin/contractors/{contractorProfileId}/badges/{badgeId}', [AdminBadgeController::class, 'remove']);

        Route::get('/admin/reviews', [ReviewController::class, 'adminIndex']);
        Route::post('/admin/reviews/{id}/visibility', [ReviewController::class, 'adminUpdateVisibility']);

        Route::get(
            '/admin/users/{id}',
            [AdminDashboardController::class, 'getUser']
        );

        Route::put(
            '/admin/users/{id}',
            [AdminDashboardController::class, 'updateUser']
        );

        Route::post(
            '/admin/users/{id}/reset-password',
            [AdminDashboardController::class, 'resetUserPassword']
        );
        
        Route::get('/admin/reports', [ReportController::class, 'adminIndex']);
        Route::post('/admin/reports/{id}/status', [ReportController::class, 'adminUpdateStatus']);
        Route::post('/admin/users/{id}/account-status', [ReportController::class, 'adminSuspendUser']);
        Route::post('/admin/contractor-profiles/{id}/status', [ReportController::class, 'adminUpdateContractorProfileStatus']);

        Route::get('/admin/disputes', [DisputeController::class, 'adminIndex']);
        Route::post('/admin/disputes/{id}/status', [DisputeController::class, 'adminUpdateStatus']);

        Route::get('/admin/material-prices', [MaterialPriceController::class, 'index']);
        Route::post('/admin/material-prices', [MaterialPriceController::class, 'store']);
        Route::put('/admin/material-prices/{id}', [MaterialPriceController::class, 'update']);
        Route::delete('/admin/material-prices/{id}', [MaterialPriceController::class, 'destroy']);
        Route::get('/admin/estimate-training-data', [EstimateTrainingDataController::class, 'index']);
        Route::get('/admin/estimate-accuracy', [EstimateAccuracyController::class, 'index']);
    });
    
    Route::middleware('auth:api')->group(function ()
    {
        Route::post('/properties/{id}/authorized-users', [PropertyController::class, 'addAuthorizedUser']);
        Route::delete('/properties/{id}/authorized-users/{userId}', [PropertyController::class, 'removeAuthorizedUser']);

        Route::apiResource(
            'properties',
            PropertyController::class
        );

        // Keep the existing property-list endpoint mapped to myProperties().
        // This returns both owned properties and properties shared with the user.
        Route::get('/properties', [PropertyController::class, 'myProperties']);
    });
});
