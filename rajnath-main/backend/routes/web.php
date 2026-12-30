<?php

use App\Domain\Astro\Gochar;
use App\Domain\Astro\Muhurat;
use App\Http\Controllers\Admin;
use App\Http\Controllers\FileLinkController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\LeadWebhookController;
use App\Http\Controllers\ProviderWebhookController;
use App\Http\Controllers\RazorpayWebhookController;
use App\Http\Controllers\Staff\StaffAuthController;
use App\Http\Controllers\Web;
use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

// ---- Public website ----
Route::get('/', [Web\SiteController::class, 'home'])->name('home');
Route::get('/services', [Web\SiteController::class, 'services'])->name('services.index');
Route::get('/services/{slug}', [Web\SiteController::class, 'service'])->name('services.show');
// Enquiries, puja requests and the AI chat need a customer signed in with a verified OTP (no guest mode).
Route::post('/enquiries', [Web\SiteController::class, 'enquire'])->middleware(['customer', 'throttle:enquiry'])->name('enquiries.store');
Route::get('/enquiries/{ref}/received', [Web\SiteController::class, 'thanks'])->name('enquiry.thanks');
Route::get('/ads.txt', Web\AdsTxtController::class)->name('ads.txt');
Route::get('/puja', [Web\PujaRequestController::class, 'create'])->name('puja-request.create');
Route::post('/puja', [Web\PujaRequestController::class, 'store'])->middleware(['customer', 'throttle:enquiry'])->name('puja-request.store');
Route::get('/puja/{ref}/received', [Web\PujaRequestController::class, 'thanks'])->name('puja-request.thanks');
Route::get('/faq', [Web\SiteController::class, 'faq'])->name('faq');
Route::get('/rashifal', [Web\ContentController::class, 'rashifal'])->name('rashifal');
Route::get('/rashifal/{kind}', [Web\ContentController::class, 'rashifal'])->whereIn('kind', ['nakshatra', 'chinese', 'numerology', 'tarot'])->name('rashifal.kind');
Route::get('/rashi/{sign}', [Web\ContentController::class, 'rashi'])->middleware('throttle:tools')->name('rashi');
Route::get('/gochar', [Web\JyotishController::class, 'gochar'])->middleware('throttle:tools')->name('gochar');
Route::get('/gochar/{planet}', [Web\JyotishController::class, 'planet'])->whereIn('planet', Gochar::PLANETS)->middleware('throttle:tools')->name('gochar.planet');
Route::get('/navagraha', [Web\JyotishController::class, 'navagraha'])->middleware('throttle:tools')->name('navagraha');
Route::get('/muhurat', [Web\JyotishController::class, 'muhuratIndex'])->name('muhurat.index');
Route::get('/muhurat/{event}', [Web\JyotishController::class, 'muhurat'])->whereIn('event', array_keys(Muhurat::EVENTS))->middleware('throttle:tools')->name('muhurat.show');
Route::get('/festivals', [Web\JyotishController::class, 'festivals'])->middleware('throttle:tools')->name('festivals');
Route::get('/assistant', [Web\AssistantController::class, 'page'])->name('assistant');
Route::post('/assistant/chat', [Web\AssistantController::class, 'chat'])->middleware('throttle:assistant')->name('assistant.chat');
Route::get('/calendar', [Web\ContentController::class, 'calendar'])->middleware('throttle:tools')->name('calendar');
Route::get('/gems', [Web\StoreController::class, 'index'])->name('store.index');
Route::get('/gems/{slug}', [Web\StoreController::class, 'show'])->name('store.show');
Route::post('/gems/buy', [Web\StoreController::class, 'buy'])->middleware(['customer', 'throttle:checkout'])->name('store.buy');
Route::get('/tools', [Web\ToolController::class, 'index'])->name('tools.index');
Route::permanentRedirect('/tools/match-making', '/tools/kundli-matching');
Route::get('/tools/{slug}', [Web\ToolController::class, 'show'])->name('tools.show');
Route::post('/tools/{slug}', [Web\ToolController::class, 'compute'])->middleware('throttle:tools')->name('tools.compute');
Route::get('/tools/{slug}/pdf/{run}', [Web\ToolController::class, 'pdf'])->middleware(['signed', 'throttle:tools'])->name('tools.pdf');
Route::post('/analytics/event', Web\AnalyticsBeaconController::class)->middleware('throttle:analytics')->name('analytics.event');
Route::get('/panchang', [Web\ToolController::class, 'panchang'])->middleware('throttle:tools')->name('panchang');
Route::get('/about', [Web\ShowcaseController::class, 'about'])->name('about');
Route::get('/awards', [Web\ShowcaseController::class, 'awards'])->name('awards');
Route::get('/gallery', [Web\ShowcaseController::class, 'gallery'])->name('gallery');
Route::get('/gallery/{slug}', [Web\ShowcaseController::class, 'album'])->name('gallery.show');
Route::view('/contact', 'public.contact')->name('contact');
Route::get('/privacy', [Web\LegalController::class, 'show'])->defaults('kind', 'privacy')->name('privacy');
Route::get('/terms', [Web\LegalController::class, 'show'])->defaults('kind', 'terms')->name('terms');
// Public account deletion (the address given to Google Play): works without the app, by one-time code.
Route::get('/delete-account', [Web\AccountDeletionController::class, 'show'])->name('account-deletion.show');
Route::post('/delete-account', [Web\AccountDeletionController::class, 'start'])->middleware('throttle:otp')->name('account-deletion.start');
Route::post('/delete-account/confirm', [Web\AccountDeletionController::class, 'confirm'])->middleware('throttle:otp')->name('account-deletion.confirm');
Route::get('/refund-policy', [Web\LegalController::class, 'show'])->defaults('kind', 'refunds')->name('legal.refunds');
Route::get('/shipping-policy', [Web\LegalController::class, 'show'])->defaults('kind', 'shipping')->name('legal.shipping');
Route::get('/legal/{kind}/history', [Web\LegalController::class, 'history'])->name('legal.history');
Route::get('/reviews', [Web\ReviewController::class, 'index'])->name('reviews');
Route::view('/courses', 'public.courses')->name('courses');
Route::view('/learn', 'public.learn')->name('learn');
Route::get('/blog', [Web\BlogController::class, 'index'])->name('blog');
Route::get('/blog/{slug}', [Web\BlogController::class, 'show'])->name('blog.show');
Route::view('/offline', 'public.offline')->name('offline');
Route::view('/design-system', 'public.design-system')->name('design-system');
Route::get('/sitemap.xml', [Web\SeoController::class, 'sitemap'])->name('sitemap');
Route::get('/robots.txt', [Web\SeoController::class, 'robots'])->name('robots');
Route::get('/llms.txt', [Web\SeoController::class, 'llms'])->name('llms');
Route::get('/.well-known/security.txt', [Web\SeoController::class, 'securityTxt'])->name('security-txt');
Route::get('/llms-full.txt', [Web\SeoController::class, 'llmsFull'])->name('llms.full');
Route::get('/manifest.webmanifest', [Web\SiteController::class, 'manifest'])->name('manifest');
Route::get('/places/search', [Web\SiteController::class, 'places'])->middleware('throttle:places')->name('places.search');
// Readiness probe for monitors and deploy/deploy.sh; it writes to the cache and disk, so it is rate limited (use /up for frequent checks).
Route::get('/ready', [HealthController::class, 'ready'])->middleware('throttle:30,1')->name('ready');

// ---- Customer sign-in (email / mobile OTP) and account ----
Route::prefix('account')->name('account.')->group(function () {
    Route::get('sign-in', [Web\CustomerAuthController::class, 'show'])->name('sign-in');
    Route::post('sign-in', [Web\CustomerAuthController::class, 'start'])->middleware('throttle:otp');
    Route::get('verify', [Web\CustomerAuthController::class, 'showVerify'])->name('verify');
    Route::post('verify', [Web\CustomerAuthController::class, 'verify'])->middleware('throttle:otp');
    Route::post('verify/resend', [Web\CustomerAuthController::class, 'resend'])->middleware('throttle:otp')->name('verify.resend');

    Route::middleware('customer')->group(function () {
        Route::post('sign-out', [Web\CustomerAuthController::class, 'logout'])->name('sign-out');
        Route::get('/', [Web\AccountController::class, 'dashboard'])->name('dashboard');
        Route::get('profile', [Web\AccountController::class, 'editProfile'])->name('profile');
        Route::put('profile', [Web\AccountController::class, 'updateProfile']);
        Route::post('contact', [Web\AccountController::class, 'startContactChange'])->middleware('throttle:otp')->name('contact.start');
        Route::post('contact/confirm', [Web\AccountController::class, 'confirmContactChange'])->middleware('throttle:otp')->name('contact.confirm');
        Route::get('devices', [Web\AccountController::class, 'devices'])->name('devices');
        Route::delete('devices/sessions/{id}', [Web\AccountController::class, 'revokeSession'])->name('devices.session.revoke');
        Route::delete('devices/tokens/{id}', [Web\AccountController::class, 'revokeToken'])->whereNumber('id')->name('devices.token.revoke');
        Route::post('devices/sign-out-others', [Web\AccountController::class, 'revokeAllOthers'])->name('devices.others');
        Route::resource('birth-profiles', Web\BirthProfileController::class)->except('show')->parameters(['birth-profiles' => 'profile']);
        Route::get('palmistry', [Web\PalmController::class, 'index'])->name('palm.index');
        Route::get('palmistry/{ref}', [Web\PalmController::class, 'show'])->name('palm.show');
        Route::post('palmistry/{ref}/photos', [Web\PalmController::class, 'upload'])->middleware('throttle:checkout')->name('palm.upload');
        Route::get('bookings', [Web\BookingController::class, 'index'])->name('bookings');
        Route::post('bookings/{ref}/cancel', [Web\BookingController::class, 'cancel'])->name('bookings.cancel');
        Route::get('bookings/{ref}/reschedule', [Web\BookingController::class, 'rescheduleForm'])->name('bookings.reschedule');
        Route::post('bookings/{ref}/reschedule', [Web\BookingController::class, 'reschedule'])->middleware('throttle:checkout');
        Route::get('book/{variant}', [Web\BookingController::class, 'pick'])->name('book');
        Route::post('book/{variant}', [Web\BookingController::class, 'hold'])->middleware('throttle:checkout');
        Route::get('puja', [Web\CustomerOpsController::class, 'pujaIndex'])->name('puja.index');
        Route::get('puja/{ref}', [Web\CustomerOpsController::class, 'pujaShow'])->name('puja.show');
        Route::post('puja/{ref}/details', [Web\CustomerOpsController::class, 'pujaDetails'])->middleware('throttle:checkout')->name('puja.details');
        Route::get('reports', [Web\CustomerOpsController::class, 'reportIndex'])->name('reports.index');
        Route::get('reports/{ref}', [Web\CustomerOpsController::class, 'reportShow'])->name('reports.show');
        Route::post('reports/{ref}/details', [Web\CustomerOpsController::class, 'reportDetails'])->middleware('throttle:checkout')->name('reports.details');
        Route::get('support', [Web\CustomerOpsController::class, 'supportIndex'])->name('support.index');
        Route::post('support', [Web\CustomerOpsController::class, 'supportStore'])->middleware('throttle:checkout')->name('support.store');
        Route::get('support/{ref}', [Web\CustomerOpsController::class, 'supportShow'])->name('support.show');
        Route::post('support/{ref}/reply', [Web\CustomerOpsController::class, 'supportReply'])->middleware('throttle:checkout')->name('support.reply');
        Route::post('support/{ref}/close', [Web\CustomerOpsController::class, 'supportClose'])->name('support.close');
        Route::get('privacy', [Web\CustomerOpsController::class, 'privacy'])->name('privacy');
        Route::get('notifications', [Web\CustomerOpsController::class, 'notifications'])->name('notifications');
        Route::post('notifications/read-all', [Web\CustomerOpsController::class, 'readAllNotifications'])->name('notifications.read-all');
        Route::post('privacy/export', [Web\CustomerOpsController::class, 'export'])->middleware('throttle:checkout')->name('privacy.export');
        Route::post('privacy/delete', [Web\CustomerOpsController::class, 'destroy'])->middleware('throttle:checkout')->name('privacy.delete');
        Route::get('apply-astrologer', [Web\ApplyController::class, 'show'])->name('apply');
        Route::post('apply-astrologer', [Web\ApplyController::class, 'store'])->middleware('throttle:checkout');
        Route::post('apply-astrologer/{ref}/withdraw', [Web\ApplyController::class, 'withdraw'])->name('apply.withdraw');
        Route::get('wallet', [Web\PaymentController::class, 'wallet'])->name('wallet');
        Route::post('wallet/recharge', [Web\PaymentController::class, 'recharge'])->middleware('throttle:checkout')->name('wallet.recharge');
        Route::get('orders', [Web\PaymentController::class, 'orders'])->name('orders');
        Route::get('reviews', [Web\ReviewController::class, 'mine'])->name('reviews.index');
        Route::get('reviews/new/{orderRef}', [Web\ReviewController::class, 'create'])->name('reviews.create');
        Route::post('reviews/new/{orderRef}', [Web\ReviewController::class, 'store'])->middleware('throttle:reviews')->name('reviews.store');
        Route::get('reviews/{ref}/edit', [Web\ReviewController::class, 'edit'])->name('reviews.edit');
        Route::put('reviews/{ref}', [Web\ReviewController::class, 'update'])->middleware('throttle:reviews')->name('reviews.update');
        Route::delete('reviews/{ref}', [Web\ReviewController::class, 'destroy'])->name('reviews.destroy');
        Route::get('orders/{ref}', [Web\PaymentController::class, 'receipt'])->name('receipt');
        Route::get('invoices/{ref}', [Web\DocumentController::class, 'invoice'])->name('invoice');
        Route::get('invoices/{ref}/pdf', [Web\DocumentController::class, 'invoicePdf'])->middleware('throttle:checkout')->name('invoice.pdf');
        Route::get('reports/{ref}/pdf', [Web\DocumentController::class, 'reportPdf'])->middleware('throttle:checkout')->name('reports.pdf');
        Route::get('palmistry/{ref}/pdf', [Web\DocumentController::class, 'palmPdf'])->middleware('throttle:checkout')->name('palm.pdf');
    });
});

// Private palm photo (owner or authorised fulfilment staff with MFA session).
Route::get('/palm-photos/{ref}/{side}', [Web\PalmController::class, 'photo'])->middleware('auth')->name('palm.photo');

Route::middleware('auth')->group(function () {
    Route::get('/call/{ref}', [Web\CallController::class, 'page'])->name('call.join');
    Route::post('/call/{ref}/token', [Web\CallController::class, 'token'])->middleware('throttle:call')->name('call.token');
    Route::post('/call/{ref}/event', [Web\CallController::class, 'event'])->middleware('throttle:call')->name('call.event');
});
Route::get('/puja-photos/{ref}/{i}', [Web\CustomerOpsController::class, 'pujaPhoto'])->whereNumber('i')->middleware('auth')->name('puja.photo');

// ---- Checkout (customer) and Razorpay webhook ----
Route::middleware('customer')->prefix('checkout')->name('checkout.')->group(function () {
    Route::post('/', [Web\PaymentController::class, 'buy'])->middleware('throttle:checkout')->name('buy');
    Route::get('details/{variant}', [Web\PaymentController::class, 'details'])->name('details');
    Route::post('details/{variant}', [Web\PaymentController::class, 'submitDetails'])->middleware('throttle:checkout')->name('details.submit');
    Route::post('balance/{ref}', [Web\PaymentController::class, 'payBalance'])->middleware('throttle:checkout')->name('balance');
    Route::get('{ref}', [Web\PaymentController::class, 'show'])->name('show');
    Route::post('{ref}/verify', [Web\PaymentController::class, 'verify'])->middleware('throttle:checkout')->name('verify');
    Route::post('{ref}/cancel', [Web\PaymentController::class, 'cancel'])->middleware('throttle:checkout')->name('cancel');
});
Route::post('/webhooks/razorpay', RazorpayWebhookController::class)->withoutMiddleware([ValidateCsrfToken::class])->name('webhooks.razorpay');
// Justdial lead API (secret address; Justdial cannot sign requests).
Route::match(['get', 'post'], '/webhooks/justdial/{token}', [LeadWebhookController::class, 'justdial'])->where('token', '[A-Za-z0-9]{20,80}')
    ->withoutMiddleware([ValidateCsrfToken::class])->middleware('throttle:120,1')->name('webhooks.justdial');
// Booking links sent on WhatsApp: open the customer's checkout signed in (signed, 24 h, 5 uses).
Route::get('/wa/continue', Web\WhatsAppContinueController::class)->middleware(['signed', 'throttle:20,1'])->name('wa.continue');
// WhatsApp: Meta Cloud API (verify + signed events) and the WhatsApp Web sidecar (shared secret).
Route::get('/webhooks/whatsapp/cloud', [WhatsAppWebhookController::class, 'verify'])->middleware('throttle:30,1')->name('webhooks.whatsapp.verify');
Route::post('/webhooks/whatsapp/cloud', [WhatsAppWebhookController::class, 'cloud'])->withoutMiddleware([ValidateCsrfToken::class])->middleware('throttle:600,1')->name('webhooks.whatsapp.cloud');
Route::post('/webhooks/whatsapp/web', [WhatsAppWebhookController::class, 'web'])->withoutMiddleware([ValidateCsrfToken::class])->middleware('throttle:600,1')->name('webhooks.whatsapp.web');
Route::get('/files/{kind}/{ref}', FileLinkController::class)->whereIn('kind', FileLinkController::KINDS)
    ->middleware(['signed', 'throttle:60,1'])->name('files.show');
Route::post('/webhooks/razorpayx', [ProviderWebhookController::class, 'razorpayx'])->withoutMiddleware([ValidateCsrfToken::class])->middleware('throttle:60,1')->name('webhooks.razorpayx');
Route::post('/webhooks/courier-tracking', [ProviderWebhookController::class, 'courier'])->withoutMiddleware([ValidateCsrfToken::class])->middleware('throttle:120,1')->name('webhooks.courier');

// ---- Staff authentication ----
Route::prefix('staff')->name('staff.')->controller(StaffAuthController::class)->group(function () {
    Route::get('invitation/{token}', 'showInvitation')->name('invitation');
    Route::post('invitation/{token}', 'acceptInvitation')->middleware('throttle:staff-mfa')->name('invitation.accept');
    Route::get('login', 'showLogin')->name('login');
    Route::post('login', 'login')->middleware('throttle:staff-login');
    Route::get('mfa', 'showMfa')->name('mfa');
    Route::post('mfa', 'verifyMfa')->middleware('throttle:staff-mfa');
    Route::middleware(['auth', 'staff'])->group(function () {
        Route::get('step-up', 'showStepUp')->name('step-up');
        Route::post('step-up', 'stepUp')->middleware('throttle:staff-mfa');
        Route::post('logout', 'logout')->name('logout');
    });
});

// ---- Admin control centre ----
Route::prefix('admin')->name('admin.')->middleware(['auth', 'staff'])->group(function () {
    Route::post('ai/assist', Admin\AiAssistController::class)->middleware('throttle:admin-ai')->name('ai.assist');
    Route::get('/', Admin\DashboardController::class)->name('dashboard');
    Route::view('manual', 'admin.manual')->name('manual');
    Route::controller(Admin\AccountController::class)->prefix('account')->name('account.')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::put('profile', 'updateProfile')->middleware('throttle:staff-account')->name('profile');
        Route::put('password', 'updatePassword')->middleware('throttle:staff-account')->name('password');
        Route::post('mfa', 'enableMfa')->middleware('throttle:staff-mfa')->name('mfa.enable');
        Route::delete('mfa', 'disableMfa')->middleware('throttle:staff-mfa')->name('mfa.disable');
    });

    Route::get('team', [Admin\TeamController::class, 'index'])->name('team.index');
    Route::get('settings', [Admin\SettingsController::class, 'edit'])->name('settings.edit');
    Route::get('google', [Admin\GoogleController::class, 'edit'])->name('google.edit');
    Route::get('audit', [Admin\AuditController::class, 'index'])->name('audit.index');
    Route::get('audit/verify', [Admin\AuditController::class, 'verify'])->name('audit.verify');
    Route::get('providers', [Admin\ProvidersController::class, 'edit'])->name('providers.edit');
    Route::get('push', [Admin\IntegrationsController::class, 'push'])->name('push.edit');
    Route::get('calling', [Admin\CallingController::class, 'edit'])->name('calling.edit');
    Route::get('calling/google/callback', [Admin\CallingController::class, 'googleCallback'])->name('calling.google.callback');
    Route::get('assistant', [Admin\IntegrationsController::class, 'assistant'])->name('assistant.edit');
    Route::get('assistant/models/{provider}', [Admin\IntegrationsController::class, 'aiModels'])->where('provider', '[a-z0-9_]{2,30}')->middleware('throttle:admin-ai')->name('assistant.models');
    Route::get('whatsapp', [Admin\WhatsAppController::class, 'edit'])->name('whatsapp.edit');
    Route::get('whatsapp/web/status', [Admin\WhatsAppController::class, 'webStatus'])->middleware('throttle:60,1')->name('whatsapp.web.status');
    Route::get('whatsapp/inbox', [Admin\WhatsAppController::class, 'inbox'])->name('whatsapp.inbox');
    Route::post('enquiries/leads', [Admin\EnquiryController::class, 'addLead'])->middleware('throttle:30,1')->name('enquiries.lead');
    Route::get('whatsapp/inbox/{id}', [Admin\WhatsAppController::class, 'show'])->whereNumber('id')->name('whatsapp.inbox.show');
    Route::post('whatsapp/inbox/{id}/reply', [Admin\WhatsAppController::class, 'reply'])->whereNumber('id')->middleware('throttle:30,1')->name('whatsapp.inbox.reply');
    Route::post('whatsapp/inbox/{id}/toggle', [Admin\WhatsAppController::class, 'toggle'])->whereNumber('id')->name('whatsapp.inbox.toggle');
    Route::post('assistant/knowledge', [Admin\IntegrationsController::class, 'saveKnowledge'])->name('assistant.knowledge');
    Route::get('assistant/conversations/{ref}', [Admin\IntegrationsController::class, 'conversation'])->name('assistant.conversation');
    Route::get('health', Admin\HealthController::class)->name('health');
    Route::get('privacy', [Admin\PrivacyController::class, 'index'])->name('privacy.index');
    Route::get('privacy/{ref}', [Admin\PrivacyController::class, 'show'])->name('privacy.show');
    Route::post('privacy/{ref}', [Admin\PrivacyController::class, 'update'])->name('privacy.update');
    Route::post('privacy/{ref}/export', [Admin\PrivacyController::class, 'export'])->name('privacy.export');
    Route::get('practitioner-applications', [Admin\ApplicationController::class, 'index'])->name('applications.index');
    Route::get('coupons', [Admin\FinanceController::class, 'coupons'])->name('coupons.index');
    Route::get('finance/invoices/{ref}', [Admin\FinanceController::class, 'invoice'])->name('finance.invoice');
    Route::post('store/orders/{ref}/courier', [Admin\StoreAdminController::class, 'bookCourier'])->middleware('throttle:provider-test')->name('store.courier');
    Route::get('practitioners', [Admin\PractitionerController::class, 'index'])->name('practitioners.index');
    Route::get('practitioners/{ref}', [Admin\PractitionerController::class, 'show'])->name('practitioners.show');
    Route::post('practitioners/{ref}/review', [Admin\PractitionerController::class, 'review'])->name('practitioners.review');
    Route::post('practitioners/{ref}/commission', [Admin\PractitionerController::class, 'proposeCommission'])->name('practitioners.commission');
    Route::post('practitioners/{ref}/payout', [Admin\PractitionerController::class, 'proposePayout'])->name('practitioners.payout');
    Route::controller(Admin\PracticeController::class)->prefix('practice')->name('practice.')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::put('profile', 'saveProfile')->name('profile');
        Route::post('hours', 'saveHours')->name('hours');
        Route::delete('hours/{id}', 'deleteHours')->whereNumber('id')->name('hours.delete');
        Route::post('leave', 'addLeave')->name('leave');
        Route::put('bookings/{ref}', 'updateBooking')->name('booking');
        Route::get('statement', 'statement')->name('statement');
    });

    Route::get('catalogue', [Admin\CatalogueController::class, 'index'])->name('catalogue.index');
    Route::get('catalogue/new', [Admin\CatalogueController::class, 'create'])->name('catalogue.create');
    Route::post('catalogue', [Admin\CatalogueController::class, 'store'])->name('catalogue.store');
    Route::get('catalogue/{ref}', [Admin\CatalogueController::class, 'edit'])->name('catalogue.edit');
    Route::put('catalogue/{ref}', [Admin\CatalogueController::class, 'update'])->name('catalogue.update');
    Route::put('catalogue/{ref}/status', [Admin\CatalogueController::class, 'setStatus'])->name('catalogue.status');
    Route::put('catalogue/{ref}/translations/{locale}', [Admin\CatalogueController::class, 'saveTranslation'])->name('catalogue.translation');

    Route::get('enquiries', [Admin\EnquiryController::class, 'index'])->name('enquiries.index');
    Route::get('enquiries/export', [Admin\EnquiryController::class, 'export'])->name('enquiries.export');
    Route::get('enquiries/automation', [Admin\EnquiryController::class, 'settings'])->name('enquiries.settings');
    Route::post('enquiries/import', [Admin\EnquiryController::class, 'import'])->middleware('throttle:10,1')->name('enquiries.import');
    Route::post('enquiries/{enquiry}/automation', [Admin\EnquiryController::class, 'automation'])->middleware('throttle:60,1')->name('enquiries.automation');
    Route::get('enquiries/{enquiry}', [Admin\EnquiryController::class, 'show'])->whereUlid('enquiry')->name('enquiries.show');
    Route::put('enquiries/{enquiry}', [Admin\EnquiryController::class, 'update'])->whereUlid('enquiry')->name('enquiries.update');

    Route::controller(Admin\PujaRequestController::class)->prefix('puja-requests')->name('puja-requests.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('export', 'export')->name('export');
        Route::put('settings', 'settings')->name('settings');
        Route::get('{pujaRequest}', 'show')->name('show');
        Route::put('{pujaRequest}', 'update')->name('update');
    });

    Route::get('customers', [Admin\CustomerController::class, 'index'])->name('customers.index');
    Route::get('customers/{customer}', [Admin\CustomerController::class, 'show'])->name('customers.show');
    Route::put('customers/{customer}/status', [Admin\CustomerController::class, 'setStatus'])->name('customers.status');

    Route::get('finance', [Admin\FinanceController::class, 'index'])->name('finance.index');
    Route::get('finance/orders/{ref}', [Admin\FinanceController::class, 'order'])->name('finance.order');
    Route::post('finance/orders/{ref}/refunds', [Admin\FinanceController::class, 'requestRefund'])->name('finance.refund.request');
    Route::post('finance/orders/{ref}/appointment', [Admin\FinanceController::class, 'confirmAppointment'])->name('finance.appointment');
    Route::post('finance/reconcile', [Admin\FinanceController::class, 'reconcile'])->name('finance.reconcile');
    Route::post('finance/findings/{id}/resolve', [Admin\FinanceController::class, 'resolveFinding'])->whereNumber('id')->name('finance.finding.resolve');
    Route::get('payments', [Admin\FinanceController::class, 'settings'])->name('payments.settings');
    Route::get('store/products', [Admin\StoreAdminController::class, 'products'])->name('store.products');
    Route::get('store/products/new', [Admin\StoreAdminController::class, 'edit'])->name('store.new');
    Route::get('store/products/{ref}', [Admin\StoreAdminController::class, 'edit'])->name('store.edit');
    Route::post('store/products/{ref}/ai', [Admin\StoreAdminController::class, 'enhance'])->middleware('throttle:provider-test')->name('store.ai');
    Route::get('store/orders', [Admin\StoreAdminController::class, 'orders'])->name('store.orders');
    Route::get('store/orders/{ref}', [Admin\StoreAdminController::class, 'order'])->name('store.order');
    Route::put('store/orders/{ref}/shipment', [Admin\StoreAdminController::class, 'updateShipment'])->name('store.shipment');
    Route::get('palmistry', [Admin\PalmAdminController::class, 'index'])->name('palm.index');
    Route::get('palmistry/{ref}', [Admin\PalmAdminController::class, 'show'])->name('palm.show');
    Route::post('palmistry/{ref}/claim', [Admin\PalmAdminController::class, 'claim'])->name('palm.claim');
    Route::post('palmistry/{ref}/report', [Admin\PalmAdminController::class, 'report'])->name('palm.report');
    Route::post('palmistry/{ref}/need-photos', [Admin\PalmAdminController::class, 'needPhotos'])->name('palm.need');
    Route::post('palmistry/{ref}/cancel', [Admin\PalmAdminController::class, 'cancel'])->name('palm.cancel');
    Route::post('palmistry/{ref}/ai-draft', [Admin\PalmAdminController::class, 'aiDraft'])->middleware('throttle:admin-ai')->name('palm.ai');
    Route::controller(Admin\OperationsController::class)->group(function () {
        Route::get('bookings', 'bookings')->name('ops.bookings');
        Route::post('bookings/rules', 'saveRule')->name('ops.rule');
        Route::delete('bookings/rules/{id}', 'deleteRule')->whereNumber('id')->name('ops.rule.delete');
        Route::post('bookings/leave', 'addLeave')->name('ops.leave');
        Route::delete('bookings/leave/{id}', 'deleteLeave')->whereNumber('id')->name('ops.leave.delete');
        Route::put('bookings/{ref}', 'updateBooking')->name('ops.booking');
        Route::post('bookings/{ref}/move', 'moveBooking')->name('ops.booking.move');
        Route::get('bookings/{ref}/calls', 'callLog')->name('ops.booking.calls');
        Route::get('suppliers', 'suppliers')->name('ops.suppliers');
        Route::post('suppliers', 'saveSupplier')->name('ops.supplier');
        Route::get('suppliers/{ref}/authorization', 'supplierAuthorization')->name('ops.supplier.authorization');
        Route::get('pujas', 'pujas')->name('ops.pujas');
        Route::get('pujas/{ref}', 'puja')->name('ops.puja');
        Route::post('pujas/{ref}', 'pujaAction')->name('ops.puja.action');
        Route::get('reports', 'reports')->name('ops.reports');
        Route::get('reports/{ref}', 'report')->name('ops.report');
        Route::post('reports/{ref}', 'saveReport')->name('ops.report.save');
        Route::post('reports/{ref}/cancel', 'cancelReport')->name('ops.report.cancel');
        Route::post('reports/{ref}/ai-draft', 'redraftReport')->middleware('throttle:admin-ai')->name('ops.report.ai');
        Route::post('reports/{ref}/ai-section', 'redraftReportSection')->middleware('throttle:admin-ai')->name('ops.report.ai.section');
        Route::get('support', 'tickets')->name('ops.tickets');
        Route::get('support/{ref}', 'ticket')->name('ops.ticket');
        Route::post('support/{ref}', 'ticketReply')->name('ops.ticket.reply');
        Route::get('rashifal', 'horoscopes')->name('ops.horoscopes');
        Route::post('rashifal', 'saveHoroscope')->name('ops.horoscope');
        Route::post('rashifal/{id}/decision', 'decideHoroscope')->whereNumber('id')->name('ops.horoscope.decide');
    });
    Route::get('languages', [Admin\LanguageController::class, 'index'])->name('languages.index');
    Route::controller(Admin\AnalyticsController::class)->prefix('analytics')->name('analytics.')->group(function () {
        Route::get('/', 'website')->name('website');
        Route::get('tools', 'tools')->name('tools');
        Route::get('tools/export', 'exportTools')->name('tools.export');
        Route::get('tools/{run}', 'toolRun')->name('tools.show');
        Route::get('tools/{run}/pdf', 'toolRunPdf')->name('tools.pdf');
        Route::get('app', 'app')->name('app');
        Route::get('visits', 'visits')->name('visits');
        Route::get('visits/{session}', 'visit')->where('session', '[A-Za-z0-9-]{8,40}')->name('visit');
        Route::get('people/{user}', 'person')->whereNumber('user')->name('person');
    });
    Route::controller(Admin\PdfTemplateController::class)->prefix('pdf-templates')->name('pdf-templates.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('{slug}', 'edit')->name('edit');
        Route::put('{slug}', 'update')->name('update');
        Route::get('{slug}/preview', 'preview')->name('preview');
    });
    Route::get('rashifal/live', [Admin\RashifalController::class, 'live'])->name('rashifal.live');
    Route::put('rashifal/entries/{id}', [Admin\RashifalController::class, 'update'])->whereNumber('id')->name('rashifal.update');
    Route::post('languages/translate', [Admin\LanguageController::class, 'translate'])->middleware('throttle:provider-test')->name('languages.translate');
    Route::post('languages/scan', [Admin\LanguageController::class, 'scan'])->middleware('throttle:provider-test')->name('languages.scan');
    Route::put('languages/lines/{id}', [Admin\LanguageController::class, 'saveLine'])->whereNumber('id')->name('languages.line');
    Route::get('faqs', [Admin\FaqController::class, 'index'])->name('faqs.index');
    Route::post('faqs', [Admin\FaqController::class, 'save'])->name('faqs.save');
    Route::delete('faqs/{id}', [Admin\FaqController::class, 'destroy'])->whereNumber('id')->name('faqs.destroy');
    Route::get('website', [Admin\WebsiteController::class, 'edit'])->name('website.edit');
    Route::put('website', [Admin\WebsiteController::class, 'update'])->name('website.update');
    Route::get('app', [Admin\AppController::class, 'edit'])->name('app.edit');
    Route::get('broadcast', [Admin\BroadcastController::class, 'index'])->name('broadcast.index');
    Route::post('broadcast/ai', [Admin\BroadcastController::class, 'ai'])->middleware('throttle:provider-test')->name('broadcast.ai');
    Route::get('blog', [Admin\BlogController::class, 'index'])->name('blog.index');
    Route::get('blog/new', [Admin\BlogController::class, 'edit'])->name('blog.create');
    Route::post('blog/new', [Admin\BlogController::class, 'save'])->name('blog.store');
    Route::post('blog/actions', [Admin\BlogController::class, 'action'])->name('blog.action');
    Route::get('blog/{ref}', [Admin\BlogController::class, 'edit'])->name('blog.edit');
    Route::post('blog/{ref}', [Admin\BlogController::class, 'save'])->name('blog.update');
    Route::get('reviews', [Admin\ReviewController::class, 'index'])->name('reviews.index');
    Route::post('reviews', [Admin\ReviewController::class, 'store'])->name('reviews.store');
    Route::post('reviews/{ref}', [Admin\ReviewController::class, 'moderate'])->name('reviews.moderate');
    Route::get('legal', [Admin\LegalController::class, 'index'])->name('legal.index');
    Route::get('legal/{kind}/{locale}', [Admin\LegalController::class, 'edit'])->name('legal.edit');
    Route::put('legal/{kind}/{locale}', [Admin\LegalController::class, 'save'])->name('legal.save');
    Route::delete('legal/{kind}/{locale}/draft', [Admin\LegalController::class, 'discard'])->name('legal.discard');
    Route::get('about', [Admin\ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('about', [Admin\ProfileController::class, 'saveText'])->name('profile.text');
    Route::post('about/entries', [Admin\ProfileController::class, 'saveEntry'])->name('profile.entry');
    Route::delete('about/entries/{id}', [Admin\ProfileController::class, 'destroyEntry'])->whereNumber('id')->name('profile.entry.destroy');
    Route::controller(Admin\GalleryController::class)->prefix('gallery')->name('gallery.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('{ref}', 'edit')->name('edit');
        Route::put('{ref}', 'update')->name('update');
        Route::delete('{ref}', 'destroy')->name('destroy');
        Route::post('{ref}/photos', 'upload')->name('upload');
        Route::post('{ref}/videos', 'addVideo')->name('video');
        Route::put('{ref}/items/{id}', 'updateItem')->whereNumber('id')->name('item');
        Route::post('{ref}/ai-captions', 'aiCaptions')->middleware('throttle:provider-test')->name('ai-captions');
        Route::put('{ref}/captions', 'saveCaptions')->name('captions');
        Route::delete('{ref}/items/{id}', 'destroyItem')->whereNumber('id')->name('item.destroy');
    });

    // Sensitive changes: fresh password + TOTP confirmation required.
    Route::middleware('step.up')->group(function () {
        // Prices, app switches (maintenance, forced update) and payout bank details change money or lock users out.
        Route::post('store/products', [Admin\StoreAdminController::class, 'save'])->name('store.create');
        Route::post('store/products/{ref}', [Admin\StoreAdminController::class, 'save'])->name('store.update');
        Route::put('app', [Admin\AppController::class, 'update'])->name('app.update');
        Route::put('practice/payout', [Admin\PracticeController::class, 'savePayout'])->name('practice.payout');
        Route::post('broadcast', [Admin\BroadcastController::class, 'send'])->middleware('throttle:provider-test')->name('broadcast.send');
        Route::put('push', [Admin\IntegrationsController::class, 'savePush'])->name('push.save');
        Route::put('calling', [Admin\CallingController::class, 'update'])->name('calling.update');
        Route::post('calling/test', [Admin\CallingController::class, 'test'])->middleware('throttle:provider-test')->name('calling.test');
        Route::post('calling/google/connect', [Admin\CallingController::class, 'googleConnect'])->name('calling.google.connect');
        Route::post('push/test', [Admin\IntegrationsController::class, 'testPush'])->middleware('throttle:provider-test')->name('push.test');
        Route::put('assistant', [Admin\IntegrationsController::class, 'saveAssistant'])->name('assistant.save');
        Route::post('assistant/test', [Admin\IntegrationsController::class, 'testAssistant'])->middleware('throttle:provider-test')->name('assistant.test');
        Route::post('assistant/test-all', [Admin\IntegrationsController::class, 'testAllAssistant'])->middleware('throttle:provider-test')->name('assistant.test-all');
        Route::post('assistant/cooldowns', [Admin\IntegrationsController::class, 'resetAiCooldowns'])->name('assistant.cooldowns');
        Route::post('assistant/custom', [Admin\IntegrationsController::class, 'addCustomProvider'])->name('assistant.custom.add');
        Route::delete('assistant/custom/{id}', [Admin\IntegrationsController::class, 'deleteCustomProvider'])->name('assistant.custom.delete');
        Route::put('whatsapp', [Admin\WhatsAppController::class, 'update'])->name('whatsapp.save');
        Route::post('whatsapp/web', [Admin\WhatsAppController::class, 'webAction'])->middleware('throttle:provider-test')->name('whatsapp.web.action');
        Route::post('whatsapp/test', [Admin\WhatsAppController::class, 'test'])->middleware('throttle:provider-test')->name('whatsapp.test');
        Route::post('whatsapp/leads', [Admin\WhatsAppController::class, 'saveLeads'])->name('whatsapp.leads');
        Route::put('enquiries/automation', [Admin\EnquiryController::class, 'saveSettings'])->name('enquiries.settings.save');
        Route::post('practitioners/invite', [Admin\PractitionerController::class, 'invite'])->name('practitioners.invite');
        Route::post('commission/{id}/decision', [Admin\PractitionerController::class, 'decideCommission'])->whereNumber('id')->name('practitioners.commission.decide');
        Route::post('payouts/{ref}', [Admin\PractitionerController::class, 'payoutAction'])->name('payouts.action');
        Route::post('team/invitations', [Admin\TeamController::class, 'invite'])->name('team.invite');
        Route::post('team/members', [Admin\TeamController::class, 'store'])->name('team.store');
        Route::put('team/{user}/password', [Admin\TeamController::class, 'resetPassword'])->name('team.password');
        Route::delete('team/invitations/{ref}', [Admin\TeamController::class, 'revokeInvitation'])->name('team.invitations.revoke');
        Route::put('team/{user}/roles', [Admin\TeamController::class, 'updateRoles'])->name('team.roles');
        Route::put('team/{user}/status', [Admin\TeamController::class, 'setStatus'])->name('team.status');
        Route::put('settings', [Admin\SettingsController::class, 'update'])->name('settings.update');
        Route::post('app/reviewer', [Admin\AppController::class, 'reviewer'])->name('app.reviewer');
        Route::put('google', [Admin\GoogleController::class, 'update'])->name('google.update');
        Route::put('languages', [Admin\LanguageController::class, 'update'])->name('languages.update');
        Route::put('analytics/settings', [Admin\AnalyticsController::class, 'saveSettings'])->name('analytics.settings');
        Route::post('legal/{kind}/{locale}/publish', [Admin\LegalController::class, 'publish'])->name('legal.publish');
        Route::post('legal/{kind}/{locale}/unpublish', [Admin\LegalController::class, 'unpublish'])->name('legal.unpublish');
        Route::put('providers/mail', [Admin\ProvidersController::class, 'updateMail'])->name('providers.mail');
        Route::put('providers/sms', [Admin\ProvidersController::class, 'updateSms'])->name('providers.sms');
        Route::post('providers/mail/test', [Admin\ProvidersController::class, 'testMail'])->middleware('throttle:provider-test')->name('providers.mail.test');
        Route::post('providers/sms/test', [Admin\ProvidersController::class, 'testSms'])->middleware('throttle:provider-test')->name('providers.sms.test');
        Route::post('catalogue/{ref}/variants', [Admin\CatalogueController::class, 'saveVariant'])->name('catalogue.variant');
        Route::post('finance/refunds/{ref}/decision', [Admin\FinanceController::class, 'decideRefund'])->name('finance.refund.decide');
        Route::put('payments', [Admin\FinanceController::class, 'saveSettings'])->name('payments.save');
        Route::post('payments/packages', [Admin\FinanceController::class, 'savePackage'])->name('payments.package');
        Route::put('payments/tax', [Admin\FinanceController::class, 'saveTax'])->name('payments.tax');
        Route::put('payments/payouts', [Admin\FinanceController::class, 'savePayouts'])->name('payments.payouts');
        Route::put('payments/courier', [Admin\FinanceController::class, 'saveCourier'])->name('payments.courier');
        Route::post('coupons', [Admin\FinanceController::class, 'saveCoupon'])->name('coupons.save');
        Route::post('practitioner-applications/{ref}/decision', [Admin\ApplicationController::class, 'decide'])->name('applications.decide');
        Route::post('privacy/{ref}/delete', [Admin\PrivacyController::class, 'runDeletion'])->name('privacy.delete');
        Route::post('privacy/{ref}/hold', [Admin\PrivacyController::class, 'hold'])->name('privacy.hold');
    });
});

// Laravel's default "login" route name is used by the auth middleware for guests.
Route::redirect('/login', '/account/sign-in')->name('login');
