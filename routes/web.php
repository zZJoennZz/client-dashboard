<?php

use App\Http\Controllers\BusinessController;
use App\Http\Controllers\BusinessMediaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MemberAccountController;
use App\Http\Controllers\MemberActivityController;
use App\Http\Controllers\MemberAddonController;
use App\Http\Controllers\MemberBillingController;
use App\Http\Controllers\MemberBusinessProfileController;
use App\Http\Controllers\MemberCommunicationPreferenceController;
use App\Http\Controllers\MemberEventController;
use App\Http\Controllers\MemberFileController;
use App\Http\Controllers\MemberManagementController;
use App\Http\Controllers\MemberReportController;
use App\Http\Controllers\MemberResourceController;
use App\Http\Controllers\PublicPageController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\SuperAdminAddonController;
use App\Http\Controllers\SuperAdminBackupController;
use App\Http\Controllers\SuperAdminBusinessController;
use App\Http\Controllers\SuperAdminCommunicationController;
use App\Http\Controllers\SuperAdminContentController;
use App\Http\Controllers\SuperAdminController;
use App\Http\Controllers\SuperAdminEngagementController;
use App\Http\Controllers\SuperAdminEventController;
use App\Http\Controllers\SuperAdminExportController;
use App\Http\Controllers\SuperAdminMarketingController;
use App\Http\Controllers\SuperAdminMembershipController;
use App\Http\Controllers\SuperAdminMembershipPlanController;
use App\Http\Controllers\SuperAdminOrderServiceController;
use App\Http\Controllers\SuperAdminPlatformSettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PublicPageController::class, 'home'])->name('home');
Route::get('/benefits', [PublicPageController::class, 'benefits'])->name('benefits');
Route::get('/businesses', [BusinessController::class, 'index'])->name('businesses.index');
Route::get('/businesses/{slug}', [BusinessController::class, 'show'])->name('businesses.show');
Route::get('/business-media/images/{image}', [BusinessMediaController::class, 'image'])->name('business-media.images');
Route::get('/business-media/videos/{video}', [BusinessMediaController::class, 'video'])->name('business-media.videos');
Route::get('/pricing', [PublicPageController::class, 'pricing'])->name('pricing');
Route::get('/contact', [PublicPageController::class, 'contact'])->name('contact');
Route::post('/stripe/webhook', StripeWebhookController::class)->name('stripe.webhook');

Route::middleware('auth')->group(function (): void {
    Route::get('/dashboard/data', [DashboardController::class, 'data'])->name('dashboard.data');
    Route::get('/dashboard/api/members', [MemberManagementController::class, 'index'])
        ->middleware('dashboard.module:users')->name('dashboard.members.index');
    Route::put('/dashboard/api/members/{user}', [MemberManagementController::class, 'update'])
        ->middleware('dashboard.module:users,write')->name('dashboard.members.update');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::put('/dashboard/businesses/{business}/profile', [MemberBusinessProfileController::class, 'update'])
        ->middleware('dashboard.module:business,write')->name('dashboard.businesses.profile.update');
    Route::patch('/dashboard/businesses/{business}/publication', [MemberBusinessProfileController::class, 'publish'])
        ->middleware('dashboard.module:business,write')->name('dashboard.businesses.publication');
    Route::post('/dashboard/businesses/{business}/images', [MemberBusinessProfileController::class, 'uploadImages'])
        ->middleware('dashboard.module:business,write')->name('dashboard.businesses.images.store');
    Route::put('/dashboard/email-preferences', [MemberCommunicationPreferenceController::class, 'update'])
        ->middleware('dashboard.module:settings,write')->name('dashboard.email-preferences');
    Route::put('/dashboard/account/profile', [MemberAccountController::class, 'updateProfile'])
        ->middleware('dashboard.module:settings,write')->name('dashboard.account.profile.update');
    Route::put('/dashboard/account/password', [MemberAccountController::class, 'updatePassword'])
        ->middleware('dashboard.module:settings,write')->name('dashboard.account.password.update');
    Route::post('/dashboard/events', [MemberEventController::class, 'storeEvent'])
        ->middleware('dashboard.module:events,write')->name('dashboard.events.store');
    Route::put('/dashboard/events/{event}', [MemberEventController::class, 'updateEvent'])
        ->middleware('dashboard.module:events,write')->name('dashboard.events.update');
    Route::post('/dashboard/events/{event}/registrations', [MemberEventController::class, 'store'])
        ->middleware('dashboard.module:events,write')->name('dashboard.events.register');
    Route::delete('/dashboard/event-registrations/{registration}', [MemberEventController::class, 'cancel'])
        ->middleware('dashboard.module:events,write')->name('dashboard.events.cancel');
    Route::post('/dashboard/activity/reports/{report}/viewed', [MemberActivityController::class, 'reportViewed'])
        ->middleware('dashboard.module:reports')->name('dashboard.activity.reports.viewed');
    Route::post('/dashboard/activity/resources/{resource}/viewed', [MemberActivityController::class, 'resourceViewed'])
        ->middleware('dashboard.module:resources')->name('dashboard.activity.resources.viewed');
    Route::post('/dashboard/resources/{resource}/acknowledge', [MemberResourceController::class, 'acknowledge'])
        ->middleware('dashboard.module:resources,write')->name('dashboard.resources.acknowledge');
    Route::get('/dashboard/files/resources/{resource}', [MemberFileController::class, 'resource'])
        ->middleware('dashboard.module:resources')->name('dashboard.files.resources');
    Route::get('/dashboard/files/reports/{report}', [MemberFileController::class, 'report'])
        ->middleware('dashboard.module:reports')->name('dashboard.files.reports');
    Route::post('/dashboard/reports/submissions', [MemberReportController::class, 'store'])
        ->middleware('dashboard.module:reports,write')->name('dashboard.reports.submissions.store');
    Route::get('/dashboard/reports/submissions/{report}/summary', [MemberReportController::class, 'summary'])
        ->middleware('dashboard.module:reports')->name('dashboard.reports.submissions.summary');
    Route::get('/dashboard/reports/submissions/{report}/download', [MemberReportController::class, 'download'])
        ->middleware('dashboard.module:reports')->name('dashboard.reports.submissions.download');
    Route::post('/dashboard/billing/membership/checkout', [MemberBillingController::class, 'checkoutMembership'])
        ->middleware('dashboard.module:membership,write')->name('dashboard.billing.membership.checkout');
    Route::get('/dashboard/billing/membership/success', [MemberBillingController::class, 'membershipSuccess'])
        ->middleware('dashboard.module:membership')->name('dashboard.billing.membership.success');
    Route::post('/dashboard/billing/membership/cancel', [MemberBillingController::class, 'cancelMembership'])
        ->middleware('dashboard.module:membership,write')->name('dashboard.billing.membership.cancel');
    Route::post('/dashboard/billing/portal', [MemberBillingController::class, 'billingPortal'])
        ->middleware('dashboard.module:membership,write')->name('dashboard.billing.portal');
    Route::post('/dashboard/addons/checkout', [MemberBillingController::class, 'checkoutAddon'])
        ->middleware('dashboard.module:addons,write')->name('dashboard.addons.checkout');
    Route::get('/dashboard/addons/success', [MemberBillingController::class, 'addonSuccess'])
        ->middleware('dashboard.module:addons')->name('dashboard.addons.success');
    Route::post('/dashboard/addons/{addonProduct}/purchase', [MemberAddonController::class, 'purchase'])
        ->middleware('dashboard.module:addons,write')->name('dashboard.member-addons.purchase');
    Route::post('/dashboard/addons/{addonProduct}/quote', [MemberAddonController::class, 'requestQuote'])
        ->middleware('dashboard.module:addons,write')->name('dashboard.member-addons.quote');
    Route::post('/dashboard/member-addons/{memberAddon}/accept', [MemberAddonController::class, 'acceptQuote'])
        ->middleware('dashboard.module:addons,write')->name('dashboard.member-addons.accept');
    Route::post('/dashboard/member-addons/{memberAddon}/decline', [MemberAddonController::class, 'declineQuote'])
        ->middleware('dashboard.module:addons,write')->name('dashboard.member-addons.decline');
    Route::post('/dashboard/member-addons/{memberAddon}/cancel', [MemberAddonController::class, 'cancel'])
        ->middleware('dashboard.module:addons,write')->name('dashboard.member-addons.cancel');
    Route::get('/dashboard/{path?}', DashboardController::class)
        ->where('path', '.*')
        ->middleware('dashboard.module:path')
        ->name('dashboard.spa');
});

Route::middleware(['auth', 'can:system-admin', 'system.module'])
    ->prefix('system')
    ->name('super-admin.')
    ->group(function (): void {
        Route::get('/api/overview', [SuperAdminController::class, 'overview'])->name('overview');
        Route::get('/api/backups', [SuperAdminBackupController::class, 'index'])->name('backups.index');
        Route::put('/api/backups/settings', [SuperAdminBackupController::class, 'updateSettings'])->name('backups.settings.update');
        Route::post('/api/backups/run', [SuperAdminBackupController::class, 'run'])->name('backups.run');
        Route::get('/api/backups/{backupRun}/inspect', [SuperAdminBackupController::class, 'inspect'])->name('backups.inspect');
        Route::post('/api/backups/{backupRun}/restore', [SuperAdminBackupController::class, 'restore'])->name('backups.restore');
        Route::get('/api/backups/{backupRun}/download', [SuperAdminBackupController::class, 'download'])->name('backups.download');
        Route::delete('/api/backups/{backupRun}', [SuperAdminBackupController::class, 'destroy'])->name('backups.destroy');
        Route::get('/api/settings', [SuperAdminPlatformSettingsController::class, 'show'])->name('settings.show');
        Route::put('/api/settings/membership-pricing', [SuperAdminPlatformSettingsController::class, 'updateMembershipPricing'])
            ->name('settings.membership-pricing.update');
        Route::get('/api/membership-plans', [SuperAdminMembershipPlanController::class, 'index'])->name('membership-plans.index');
        Route::post('/api/membership-plans', [SuperAdminMembershipPlanController::class, 'store'])->name('membership-plans.store');
        Route::put('/api/membership-plans/{plan}', [SuperAdminMembershipPlanController::class, 'update'])->name('membership-plans.update');
        Route::delete('/api/membership-plans/{plan}', [SuperAdminMembershipPlanController::class, 'destroy'])->name('membership-plans.destroy');
        Route::get('/api/engagement', SuperAdminEngagementController::class)->name('engagement');
        Route::get('/api/businesses', [SuperAdminController::class, 'businesses'])->name('businesses.index');
        Route::post('/api/businesses', [SuperAdminBusinessController::class, 'store'])->name('businesses.store');
        Route::get('/api/businesses/{business}', [SuperAdminController::class, 'businessDetails'])->name('businesses.show');
        Route::get('/businesses/{business}/preview', [BusinessController::class, 'preview'])->name('businesses.preview');
        Route::put('/api/businesses/{business}', [SuperAdminBusinessController::class, 'update'])->name('businesses.update');
        Route::post('/api/businesses/{business}/images', [SuperAdminBusinessController::class, 'uploadImages'])->name('businesses.images.store');
        Route::put('/api/businesses/{business}/images/{image}', [SuperAdminBusinessController::class, 'updateImage'])->name('businesses.images.update');
        Route::delete('/api/businesses/{business}/images/{image}', [SuperAdminBusinessController::class, 'deleteImage'])->name('businesses.images.destroy');
        Route::post('/api/businesses/{business}/video', [SuperAdminBusinessController::class, 'saveVideo'])->name('businesses.video.update');
        Route::delete('/api/businesses/{business}/video', [SuperAdminBusinessController::class, 'deleteVideo'])->name('businesses.video.destroy');
        Route::patch('/api/businesses/{business}/publication', [SuperAdminController::class, 'updateBusinessPublication'])
            ->name('businesses.publication');
        Route::get('/api/memberships/{membership}', [SuperAdminController::class, 'membershipDetails'])->name('memberships.show');
        Route::patch('/api/memberships/{membership}', [SuperAdminMembershipController::class, 'update'])->name('memberships.update');
        Route::post('/api/memberships/{membership}/complimentary-extension', [SuperAdminMembershipController::class, 'extend'])->name('memberships.extend');
        Route::post('/api/resources', [SuperAdminContentController::class, 'storeResource'])->name('resources.store');
        Route::put('/api/resources/{resource}', [SuperAdminContentController::class, 'updateResource'])->name('resources.update');
        Route::delete('/api/resources/{resource}', [SuperAdminContentController::class, 'archiveResource'])->name('resources.archive');
        Route::get('/api/resources/{resource}/download', [SuperAdminContentController::class, 'downloadResource'])->name('resources.download');
        Route::get('/api/resources/{resource}/versions/{version}/download', [SuperAdminContentController::class, 'downloadResourceVersion'])->name('resources.versions.download');
        Route::post('/api/reports', [SuperAdminContentController::class, 'storeReport'])->name('reports.store');
        Route::patch('/api/reports/{report}/review', [SuperAdminContentController::class, 'reviewReport'])->name('reports.review');
        Route::post('/api/reports/{report}/ai-summary/regenerate', [SuperAdminContentController::class, 'regenerateReportAiSummary'])->name('reports.ai-summary.regenerate');
        Route::put('/api/reports/{report}', [SuperAdminContentController::class, 'updateReport'])->name('reports.update');
        Route::delete('/api/reports/{report}', [SuperAdminContentController::class, 'archiveReport'])->name('reports.archive');
        Route::get('/api/reports/{report}/download', [SuperAdminContentController::class, 'downloadReport'])->name('reports.download');
        Route::post('/api/events', [SuperAdminEventController::class, 'store'])->name('events.store');
        Route::put('/api/events/{event}', [SuperAdminEventController::class, 'update'])->name('events.update');
        Route::patch('/api/events/{event}/status', [SuperAdminEventController::class, 'setStatus'])->name('events.status');
        Route::get('/api/events/{event}/registrations', [SuperAdminEventController::class, 'registrations'])->name('events.registrations');
        Route::patch('/api/event-registrations/{registration}', [SuperAdminEventController::class, 'updateRegistration'])->name('event-registrations.update');
        Route::post('/api/marketing', [SuperAdminMarketingController::class, 'store'])->name('marketing.store');
        Route::put('/api/marketing/{activity}', [SuperAdminMarketingController::class, 'update'])->name('marketing.update');
        Route::post('/api/marketing/{activity}/duplicate', [SuperAdminMarketingController::class, 'duplicate'])->name('marketing.duplicate');
        Route::patch('/api/marketing/{activity}/status', [SuperAdminMarketingController::class, 'setStatus'])->name('marketing.status');
        Route::delete('/api/marketing/{activity}', [SuperAdminMarketingController::class, 'archive'])->name('marketing.archive');
        Route::post('/api/services', [SuperAdminOrderServiceController::class, 'storeService'])->name('services.store');
        Route::put('/api/services/{service}', [SuperAdminOrderServiceController::class, 'updateService'])->name('services.update');
        Route::get('/api/addon-products', [SuperAdminAddonController::class, 'index'])
            ->can('super-admin')->name('addon-products.index');
        Route::post('/api/addon-products', [SuperAdminAddonController::class, 'store'])
            ->can('super-admin')->name('addon-products.store');
        Route::put('/api/addon-products/{addonProduct}', [SuperAdminAddonController::class, 'update'])
            ->can('super-admin')->name('addon-products.update');
        Route::patch('/api/addon-products/{addonProduct}/deactivate', [SuperAdminAddonController::class, 'deactivate'])
            ->can('super-admin')->name('addon-products.deactivate');
        Route::get('/api/member-addons/quotes', [SuperAdminAddonController::class, 'quoteRequests'])
            ->can('super-admin')->name('member-addons.quotes');
        Route::put('/api/member-addons/{memberAddon}/quote', [SuperAdminAddonController::class, 'submitQuote'])
            ->can('super-admin')->name('member-addons.quote');
        Route::patch('/api/orders/{order}/fulfillment', [SuperAdminOrderServiceController::class, 'updateOrder'])->name('orders.fulfillment');
        Route::get('/api/announcements', [SuperAdminCommunicationController::class, 'index'])->name('announcements.index');
        Route::post('/api/announcements/preview', [SuperAdminCommunicationController::class, 'preview'])->name('announcements.preview');
        Route::post('/api/announcements', [SuperAdminCommunicationController::class, 'store'])->name('announcements.store');
        Route::put('/api/announcements/{announcement}', [SuperAdminCommunicationController::class, 'update'])->name('announcements.update');
        Route::post('/api/announcements/{announcement}/send', [SuperAdminCommunicationController::class, 'send'])->name('announcements.send');
        Route::post('/api/exports/{type}', [SuperAdminExportController::class, 'export'])->name('exports');
        Route::get('/api/accounts', [SuperAdminController::class, 'accounts'])->name('accounts.index');
        Route::post('/api/accounts', [SuperAdminController::class, 'storeAccount'])->name('accounts.store');
        Route::put('/api/accounts/{user}', [SuperAdminController::class, 'updateAccount'])->name('accounts.update');
        Route::get('/api/access-roles', [SuperAdminController::class, 'accessRoles'])->name('access-roles.index');
        Route::post('/api/access-roles', [SuperAdminController::class, 'storeAccessRole'])->name('access-roles.store');
        Route::put('/api/access-roles/{accessRole}', [SuperAdminController::class, 'updateAccessRole'])->name('access-roles.update');
        Route::delete('/api/access-roles/{accessRole}', [SuperAdminController::class, 'deleteAccessRole'])->name('access-roles.destroy');
        Route::get('/api/workspace/{section}', [SuperAdminController::class, 'workspaceData'])
            ->whereIn('section', ['memberships', 'content', 'reports', 'events', 'marketing', 'orders', 'services', 'billing', 'analytics', 'audit'])
            ->name('workspace');
        Route::get('/{path?}', SuperAdminController::class)
            ->where('path', '(?!api(?:/|$)).*')
            ->name('spa');
    });
