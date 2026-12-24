<?php

use App\Http\Controllers\Auth\GoogleAuthenticationController;
use App\Http\Controllers\BancaOnlineController;
use App\Http\Controllers\MarketingTrackingController;
use App\Http\Controllers\ProveedorRegisterController;
use App\Http\Controllers\RegisterV2Controller;
use Illuminate\Support\Facades\Route;

// Explicit public entry points. Internal application routes belong in web.php.
Route::post('/registro/confirmacion/enviar', [\App\Http\Controllers\RegistrationEmailVerificationController::class, 'send'])->middleware('throttle:3,1')->name('registration-email.send');
Route::get('/registro/confirmacion/estado', [\App\Http\Controllers\RegistrationEmailVerificationController::class, 'status'])->middleware('throttle:30,1')->name('registration-email.status');
Route::get('/registro/confirmar/{token}', [\App\Http\Controllers\RegistrationEmailVerificationController::class, 'confirm'])->where('token', '[a-f0-9]{64}')->middleware('throttle:30,1')->name('registration-email.confirm');
Route::get('/f/{slug}',[\App\Http\Controllers\CrmCaptureController::class,'show'])->whereUuid('slug')->middleware('throttle:90,1')->name('crm.capture.public');
// Personal proposal links authorize only their quote, including payment and receipts, without an account.
Route::prefix('presupuesto/{token}')->where(['token'=>'[a-f0-9]{64}'])->middleware('throttle:60,1')->name('quotes.public.')->group(function () {
    $controller=\App\Http\Controllers\CrmQuotePublicController::class;
    Route::get('/',[$controller,'show'])->name('show');
    Route::get('/apertura.gif',[$controller,'pixel'])->name('open');
    Route::get('/pdf',[$controller,'pdf'])->name('pdf');
    Route::post('/respuesta',[$controller,'response'])->middleware('throttle:10,1')->name('response');
    Route::get('/baja',[$controller,'unsubscribeForm'])->name('unsubscribe.show');
    Route::post('/baja',[$controller,'unsubscribe'])->middleware('throttle:10,1')->name('unsubscribe');
    Route::get('/pagar',[$controller,'pay'])->name('pay');
    Route::post('/pago',[$controller,'publicIntent'])->middleware('throttle:quote-public-payments')->name('intent');
    Route::post('/cambiar-importe',[$controller,'publicCancelPayment'])->middleware('throttle:quote-public-payments')->name('cancel-payment');
    Route::get('/confirmar',[$controller,'publicComplete'])->middleware('throttle:quote-public-confirmations')->name('complete');
    Route::get('/comprobante',[$controller,'publicReceipt'])->name('receipt');
});
Route::middleware('auth')->prefix('mis-presupuestos')->name('quotes.client.')->group(function () {
    $controller=\App\Http\Controllers\CrmQuotePublicController::class;
    Route::get('/',[$controller,'listing'])->name('index');
    Route::get('/{quote}',[$controller,'client'])->whereNumber('quote')->name('show');
    Route::post('/{quote}/pago',[$controller,'intent'])->whereNumber('quote')->middleware('throttle:6,1')->name('intent');
    Route::post('/{quote}/cambiar-importe',[$controller,'cancelPayment'])->whereNumber('quote')->middleware('throttle:6,1')->name('cancel-payment');
    Route::get('/{quote}/confirmar',[$controller,'complete'])->whereNumber('quote')->middleware('throttle:20,1')->name('complete');
    Route::get('/{quote}/comprobante',[$controller,'receipt'])->whereNumber('quote')->name('receipt');
});
Route::get('/registerv2', [RegisterV2Controller::class, 'index'])->name('register.v2.form');
Route::post('/registerv2', [RegisterV2Controller::class, 'store'])->name('register.v2');
Route::get('/auth/google', [GoogleAuthenticationController::class, 'loginRedirect'])
    ->middleware(['guest', 'throttle:10,1'])->name('login.google.redirect');
Route::post('/auth/captcha/google', [\App\Http\Controllers\RegistrationSecurityController::class, 'googleCaptcha'])
    ->middleware(['guest', 'throttle:10,1'])->name('security.google-captcha');
Route::get('/registerv2/google', [GoogleAuthenticationController::class, 'redirect'])
    ->middleware(['guest', 'throttle:10,1'])
    ->name('register.v2.google.redirect');
Route::get('/registerv2/google/callback', [GoogleAuthenticationController::class, 'callback'])
    ->middleware(['guest', 'throttle:10,1'])
    ->name('register.v2.google.callback');
Route::get('/registerv2/google/cancelar', [GoogleAuthenticationController::class, 'cancel'])
    ->middleware('guest')->name('register.v2.google.cancel');

//Route::get('/registro-coordinador', [ProveedorRegisterController::class, 'create'])->name('proveedor.register');
//Route::post('/registro-coordinador', [ProveedorRegisterController::class, 'store'])->name('proveedor.register.store');

Route::get('/email/t/{recipient}/open', [MarketingTrackingController::class, 'open'])->name('marketing.track.open');
Route::get('/email/t/{recipient}/click/{url}', [MarketingTrackingController::class, 'click'])->name('marketing.track.click');
Route::get('/email/unsubscribe/{recipient}', [MarketingTrackingController::class, 'unsubscribeForm'])->name('marketing.unsubscribe.show');
Route::post('/email/unsubscribe/{recipient}', [MarketingTrackingController::class, 'unsubscribe'])->name('marketing.unsubscribe');

Route::prefix('banca-online-2026-anterior')
    ->name('banca-online.')
    ->group(function () {
        Route::get('/', [BancaOnlineController::class, 'landing'])->name('index');
        Route::get('/cliente', [BancaOnlineController::class, 'lookupClient'])->middleware('throttle:10,1,bank-client-lookup')->name('client.lookup');
        Route::get('/pago/{token}', [BancaOnlineController::class, 'payment'])->name('payment');
        Route::post('/pago/{token}/stripe', [BancaOnlineController::class, 'processPayment'])->name('payment.process');
        Route::get('/gracias/{token}', [BancaOnlineController::class, 'thankYou'])->name('thank-you');
        Route::get('/{country}', [BancaOnlineController::class, 'landingForCountry'])
            ->whereIn('country', ['espana', 'portugal', 'italia'])
            ->name('country');
        Route::get('/{country}/{plan}', [BancaOnlineController::class, 'configureForCountry'])->name('configure.country');
        Route::post('/{country}/{plan}', [BancaOnlineController::class, 'checkoutForCountry'])->name('checkout.country');
        Route::get('/{plan}', [BancaOnlineController::class, 'configure'])->name('configure');
        Route::post('/{plan}', [BancaOnlineController::class, 'checkout'])->name('checkout');
    });

Route::get('/gracias', function () {
    return view('clientes.gracias');
})->name('gracias');

Route::get('/noservices', function () {
    return view('clientes.noservices');
})->name('noservices');

// Guest payments use a random capability, never an account lookup or a login.
Route::get('/banca-online-2026', [\App\Http\Controllers\QuickPaymentController::class, 'create'])->middleware('throttle:30,1')->name('quick-payments.create');
Route::post('/banca-online-2026', [\App\Http\Controllers\QuickPaymentController::class, 'store'])->middleware('throttle:6,1')->name('quick-payments.store');
Route::any('/banca-online-2026/{path}', fn () => redirect()->route('quick-payments.create', [], 303)
    ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer'))
    ->where('path','.+')->middleware('throttle:30,1')->name('banca-online.redirect');

// Temporary aliases preserve previously shared payment links and Stripe return URLs.
Route::get('/pago-rapido', fn () => redirect()->route('quick-payments.create'))->name('quick-payments.alias.create');
Route::post('/pago-rapido', [\App\Http\Controllers\QuickPaymentController::class, 'store'])->middleware('throttle:6,1')->name('quick-payments.alias.store');
Route::get('/pago-rapido/{token}', [\App\Http\Controllers\QuickPaymentController::class, 'status'])
    ->where('token','[a-f0-9]{64}')->middleware('throttle:20,1')->name('quick-payments.status');
Route::get('/pago-rapido/{token}/estado', [\App\Http\Controllers\QuickPaymentController::class, 'state'])
    ->where('token','[a-f0-9]{64}')->middleware('throttle:30,1')->name('quick-payments.state');
Route::get('/pago-rapido/{token}/sesion', [\App\Http\Controllers\QuickPaymentController::class, 'session'])
    ->where('token','[a-f0-9]{64}')->middleware('throttle:10,1')->name('quick-payments.session');
Route::post('/pago-rapido/{token}/cancelar', [\App\Http\Controllers\QuickPaymentController::class, 'cancel'])
    ->where('token','[a-f0-9]{64}')->middleware('throttle:6,1')->name('quick-payments.cancel');
