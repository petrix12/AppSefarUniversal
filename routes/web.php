<?php

use App\Http\Controllers\AgclienteController;
use App\Http\Controllers\AdminConsultationCalendarController;
use App\Http\Controllers\AdminIntegrationTokenController;
use App\Http\Controllers\AdminAiModelSettingsController;
use App\Http\Controllers\AdminClientExportController;
use App\Http\Controllers\AlberoController;
use App\Http\Controllers\BookController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\ConnectionController;
use App\Http\Controllers\CoordinatorReferralCodeController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\CountryController;
use App\Http\Controllers\FamilyController;
use App\Http\Controllers\FamilyGroupController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\FormatController;
use App\Http\Controllers\LadoController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\EtiquetaGenealogiaController;
use App\Http\Controllers\MiscelaneoController;
use App\Http\Controllers\OlivoController;
use App\Http\Controllers\OnidexController;
use App\Http\Controllers\ParentescoController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\TFileController;
use App\Http\Controllers\TreeController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\StripeController;
use App\Http\Controllers\CouponController;
use App\Http\Controllers\ServicioController;
use App\Http\Controllers\ServiceStoreController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\HsReferidoController;
use App\Http\Controllers\MondayController;
use App\Http\Controllers\MondayMirrorController;
use App\Http\Controllers\FacturaController;
use App\Http\Controllers\CorreoController;
use App\Http\Controllers\GedcomController;
use App\Http\Controllers\TeamLeaderController;
use App\Http\Controllers\HermanoController;
use App\Http\Controllers\AgClienteNewController;
use App\Http\Controllers\SolicitudCuponController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\AdminBancaOnlineController;
use App\Http\Controllers\GeneralCouponController;
use App\Http\Controllers\GoogleReviewInvitationController;
use App\Http\Controllers\NegocioController;
use App\Http\Controllers\TreenaController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use JeroenNoten\LaravelAdminLte\Http\Controllers\DarkModeController;
use App\Http\Controllers\DocumentRequestController;
use App\Http\Controllers\CosVisitController;
use App\Http\Controllers\WhatsappBotURLController;
use App\Http\Controllers\WhatsappController;
use App\Http\Controllers\ReportPhoneNumbersController;
use App\Http\Controllers\CosPasoEditorController;
use App\Http\Controllers\DeployController;
use App\Http\Controllers\DeploymentHistoryController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\ListController;
use App\Http\Controllers\HubspotOwnerController;
use App\Http\Controllers\StrategicSuggestionAttachmentController;
use App\Http\Controllers\StrategicSuggestionController;
use App\Http\Controllers\Teamleader\TlProjectController;
use App\Http\Controllers\Teamleader\TlDealController;
use App\Http\Controllers\Teamleader\DocumentDownloadController as TlDocumentDownloadController;
use App\Http\Controllers\Teamleader\TlDocumentController;
use App\Http\Controllers\TlContactController;
use App\Http\Controllers\TlInvoiceController;
use App\Http\Controllers\Teamleader\InvoicePdfController as TlInvoicePdfController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InvoicePdfController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\AdminTaskController;
use App\Http\Controllers\ContratoCoordinadorController;
use App\Http\Controllers\RequestAuditController;
use App\Http\Controllers\UserSyncController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\ClientChatController;
use App\Http\Controllers\ClientNoteController;
use App\Http\Controllers\ClientNotificationController;
use App\Http\Controllers\ExternalClientImportController;
use App\Http\Controllers\TeamleaderJobController;
use App\Http\Controllers\KanbanBoardController;
use App\Http\Controllers\RoleAiAssistantController;
use App\Http\Controllers\AdminRoleAiAssistantController;
use App\Http\Controllers\AutomationRuleController;
use App\Http\Controllers\UnificationMapController;
use App\Http\Controllers\MarketingCampaignController;

// Todas las rutas internas requieren sesión, incluso al cargar este archivo por separado.
// Los accesos públicos y las integraciones se registran en archivos independientes.
Route::middleware(['auth', \App\Http\Middleware\RestrictClientRoutes::class])->group(function () {
    require base_path('routes/client-ownership.php');
    require base_path('routes/analytics.php');
    require base_path('routes/cos-banner.php');
    Route::middleware('can:notCliente')->prefix('comunicaciones/seguimientos')->name('communications.followups.')->group(function () {
        Route::get('/',[\App\Http\Controllers\CrmFollowupController::class,'listing'])->name('index');
        Route::put('/configuracion',[\App\Http\Controllers\CrmFollowupController::class,'settings'])->name('settings');
        Route::get('/{followup}',[\App\Http\Controllers\CrmFollowupController::class,'show'])->whereNumber('followup')->name('show');
    });
    Route::middleware('can:communications.use')->prefix('comunicaciones')->name('communications.')->group(function () {
        Route::get('/', [\App\Http\Controllers\CommunicationController::class,'inbox'])->name('index');
        Route::get('/contactos', [\App\Http\Controllers\CommunicationController::class,'contacts'])->name('contacts');
        Route::post('/enviar', [\App\Http\Controllers\CommunicationController::class,'send'])->middleware('throttle:20,1')->name('send');
        Route::post('/conversaciones/{thread}/borrador-ia', [\App\Http\Controllers\CommunicationController::class,'draftAi'])->whereNumber('thread')->middleware('throttle:10,1')->name('draft-ai');
        Route::post('/mensajes/{message}/atendido', [\App\Http\Controllers\CommunicationController::class,'handled'])->whereNumber('message')->name('handled');
        Route::post('/mensajes/{message}/atencion', [\App\Http\Controllers\CommunicationController::class,'attention'])->whereNumber('message')->name('attention');
        Route::post('/conversaciones/{thread}/vincular', [\App\Http\Controllers\CommunicationController::class,'associate'])->whereNumber('thread')->name('associate');
        Route::get('/configuracion', [\App\Http\Controllers\CommunicationSettingsController::class,'settings'])->name('settings');
        Route::get('/configuracion/google', [\App\Http\Controllers\CommunicationGoogleMailController::class, 'redirect'])->middleware('throttle:10,1')->name('google.redirect');
        Route::get('/configuracion/google/callback', [\App\Http\Controllers\CommunicationGoogleMailController::class, 'callback'])->middleware('throttle:10,1')->name('google.callback');
        Route::post('/configuracion/google/desconectar', [\App\Http\Controllers\CommunicationGoogleMailController::class, 'disconnect'])->middleware('throttle:10,1')->name('google.disconnect');

        Route::get('/numeros-y-redes', [\App\Http\Controllers\CommunicationChannelAccountController::class,'overview'])->name('channel-accounts');
        Route::put('/numeros-y-redes/{account}', [\App\Http\Controllers\CommunicationChannelAccountController::class,'update'])
            ->where('account','[a-f0-9]{64}')->middleware('throttle:20,1')->name('channel-accounts.update');
        Route::get('/whatsapp-qr', [\App\Http\Controllers\WhatsappQrAccountController::class,'overview'])->name('whatsapp-qr');
        Route::post('/whatsapp-qr', [\App\Http\Controllers\WhatsappQrAccountController::class,'store'])->middleware('throttle:10,1')->name('whatsapp-qr.store');
        Route::get('/whatsapp-qr/{qrAccount}/estado', [\App\Http\Controllers\WhatsappQrAccountController::class,'state'])
            ->whereNumber('qrAccount')->middleware('throttle:60,1')->name('whatsapp-qr.state');
        Route::post('/whatsapp-qr/{qrAccount}/accion', [\App\Http\Controllers\WhatsappQrAccountController::class,'action'])
            ->whereNumber('qrAccount')->middleware('throttle:10,1')->name('whatsapp-qr.action');
        Route::post('/configuracion/cuenta', [\App\Http\Controllers\CommunicationSettingsController::class,'account'])->middleware('throttle:5,1')->name('account');
        Route::post('/configuracion/cuenta-compartida', [\App\Http\Controllers\CommunicationSettingsController::class,'sharedAccount'])->middleware('throttle:5,1')->name('shared-account');
        Route::put('/configuracion/automatizacion', [\App\Http\Controllers\CommunicationSettingsController::class,'automation'])->name('automation');
        Route::put('/configuracion/prompts', [\App\Http\Controllers\CommunicationSettingsController::class,'prompts'])->name('prompts');
    });
    Route::middleware(['can:administrador','can:notCliente'])->prefix('admin/crm/capture')->name('crm.capture.')->group(function () {
        $controller=\App\Http\Controllers\CrmCaptureController::class;
        Route::get('/',[$controller,'listing'])->name('index');
        Route::get('/create',[$controller,'create'])->name('create');
        Route::post('/',[$controller,'save'])->name('store');
        Route::get('/{asset}/edit',[$controller,'edit'])->whereNumber('asset')->name('edit');
        Route::put('/{asset}',[$controller,'save'])->whereNumber('asset')->name('update');
        Route::get('/{asset}/responses',[$controller,'responses'])->whereNumber('asset')->name('responses');
    });
    Route::get('/crm/capture/email-options',[\App\Http\Controllers\CrmCaptureController::class,'emailOptions'])->middleware('can:notCliente')->name('crm.capture.email-options');
    Route::get('/crm/contacts/{user}/form-responses',[\App\Http\Controllers\CrmCaptureController::class,'clientResponses'])
        ->middleware('can:notCliente')->whereNumber('user')->name('crm.capture.client-responses');
    Route::post('/adminlte/darkmode/toggle', [DarkModeController::class, 'toggle'])
        ->name('adminlte.darkmode.toggle');

    Route::middleware(['can:crud.users.index', 'can:communications.use'])->prefix('users/{user}/communications')->whereNumber('user')->name('crud.users.communications.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ClientCommunicationController::class, 'listing'])->name('index');
        Route::post('/', [\App\Http\Controllers\ClientCommunicationController::class, 'send'])->middleware('throttle:20,1')->name('send');
        Route::post('/{message}/handled', [\App\Http\Controllers\ClientCommunicationController::class, 'handled'])->whereNumber('message')->name('handled');
    });

    Route::post('/users/{user}/sync-deals', [UserSyncController::class, 'sync'])
        ->name('users.sync-deals')
        ->middleware(['auth']);

    Route::middleware(['auth'])
        ->prefix('notifications')
        ->name('notifications.')
        ->group(function () {
            Route::get('/', [ClientNotificationController::class, 'index'])->name('index');
            Route::patch('/{notification}/read', [ClientNotificationController::class, 'markAsRead'])->name('read');
            Route::post('/read-all', [ClientNotificationController::class, 'markAllAsRead'])->name('read-all');
        });

    Route::middleware(['auth', 'can:notCliente'])
        ->prefix('role-ai')
        ->name('role-ai.')
        ->group(function () {
            Route::get('/access', [RoleAiAssistantController::class, 'access'])->name('access');
            Route::post('/sessions', [RoleAiAssistantController::class, 'start'])->name('sessions.store');
            Route::post('/messages', [RoleAiAssistantController::class, 'message'])->name('messages.store');
            Route::get('/knowledge', [RoleAiAssistantController::class, 'knowledge'])->name('knowledge.index');
            Route::post('/knowledge', [RoleAiAssistantController::class, 'train'])->name('knowledge.store');
        });

    Route::middleware(['auth', 'can:administrador'])
        ->prefix('admin/role-ai-assistants')
        ->name('admin.role-ai-assistants.')
        ->group(function () {
            Route::get('/', [AdminRoleAiAssistantController::class, 'index'])->name('index');
            Route::get('/{assistant}', [AdminRoleAiAssistantController::class, 'show'])->name('show');
            Route::put('/{assistant}', [AdminRoleAiAssistantController::class, 'update'])->name('update');
            Route::post('/{assistant}/knowledge', [AdminRoleAiAssistantController::class, 'storeKnowledge'])->middleware('can:notCliente')->name('knowledge.store');
            Route::post('/{assistant}/knowledge/bundle', [AdminRoleAiAssistantController::class, 'installBundledKnowledge'])->middleware('can:notCliente')->name('knowledge.bundle');
            Route::patch('/{assistant}/knowledge/{knowledgeEntry}/archive', [AdminRoleAiAssistantController::class, 'archiveKnowledge'])->name('knowledge.archive');
            Route::patch('/{assistant}/knowledge/{knowledgeEntry}/restore', [AdminRoleAiAssistantController::class, 'restoreKnowledge'])->name('knowledge.restore');
        });

    Route::middleware(['auth', 'can:administrador', 'can:notCliente'])
        ->prefix('admin/email-branding')->name('admin.email-branding.')->group(function () {
            Route::get('/', [\App\Http\Controllers\AdminEmailBrandingController::class, 'edit'])->name('edit');
            Route::put('/', [\App\Http\Controllers\AdminEmailBrandingController::class, 'update'])->name('update');
            Route::post('/preview', [\App\Http\Controllers\AdminEmailBrandingController::class, 'preview'])->name('preview');
        });

    Route::middleware(['auth', 'can:integrations.manage'])
        ->prefix('admin/integrations')
        ->name('admin.integrations.')
        ->group(function () {
            Route::get('/app-mail', [\App\Http\Controllers\AdminAppMailController::class, 'show'])->name('app-mail.index');
            Route::put('/app-mail', [\App\Http\Controllers\AdminAppMailController::class, 'update'])->name('app-mail.update');
            Route::post('/app-mail/test', [\App\Http\Controllers\AdminAppMailController::class, 'test'])
                ->middleware('throttle:3,1')->name('app-mail.test');
            Route::post('/app-mail/suppressions/{suppression}/clear', [\App\Http\Controllers\AdminAppMailController::class, 'clearSuppression'])
                ->whereNumber('suppression')->name('app-mail.suppressions.clear');
            Route::post('/app-mail/clients/{user}/response', [\App\Http\Controllers\AdminAppMailController::class, 'recordResponse'])
                ->whereNumber('user')->name('app-mail.response');
            Route::get('/crm-sync', \App\Http\Controllers\AdminCrmSyncController::class)->name('crm-sync');
            Route::get('/crm-sync/cos-progress', [\App\Http\Controllers\AdminCrmSyncController::class, 'cosProgress'])
                ->name('crm-sync.cos-progress');
            Route::get('/crm-sync/cos-reviews', [\App\Http\Controllers\AdminCrmSyncController::class, 'cosReviews'])
                ->name('crm-sync.cos-reviews');
            Route::post('/crm-sync/teamleader/register', [\App\Http\Controllers\AdminCrmSyncController::class, 'registerTeamleader'])
                ->middleware('throttle:3,1')->name('crm-sync.teamleader.register');
            Route::get('/brightbean', [\App\Http\Controllers\BrightbeanInboxController::class, 'inbox'])->name('brightbean.index');
            Route::put('/brightbean', [\App\Http\Controllers\BrightbeanInboxController::class, 'update'])->name('brightbean.update');
            Route::post('/brightbean/messages/{message}/send', [\App\Http\Controllers\BrightbeanInboxController::class, 'send'])
                ->whereNumber('message')->middleware('throttle:20,1')->name('brightbean.send');
            Route::get('/ai-models', [AdminAiModelSettingsController::class, 'show'])->name('ai-models.index');
            Route::put('/ai-models', [AdminAiModelSettingsController::class, 'update'])->name('ai-models.update');
            Route::get('/api-tokens', [AdminIntegrationTokenController::class, 'apiTokens'])->name('api-tokens.index');
            Route::post('/api-tokens', [AdminIntegrationTokenController::class, 'storeApiToken'])->name('api-tokens.store');
            Route::get('/mcp', [AdminIntegrationTokenController::class, 'mcp'])->name('mcp.index');
            Route::post('/mcp/tokens', [AdminIntegrationTokenController::class, 'storeMcpToken'])->name('mcp.tokens.store');
            Route::get('/audit', [AdminIntegrationTokenController::class, 'audit'])->name('audit.index');
            Route::delete('/tokens/{token}', [AdminIntegrationTokenController::class, 'destroy'])->name('tokens.destroy');
        });

    Route::get('/api/contacts/search', [App\Http\Controllers\Api\ContactSearchController::class, 'search'])
        ->name('api.contacts.search')
        ->middleware('auth');


    Route::get('/request-audits', [RequestAuditController::class, 'view'])
        ->name('request-audits.index')->middleware('can:administrador');
    Route::middleware('can:registration-security.manage')->prefix('admin/security/registrations')->name('registration-security.')->group(function () {
        $controller = \App\Http\Controllers\RegistrationSecurityController::class;
        Route::get('/', [$controller, 'listing'])->name('index');
        Route::put('/', [$controller, 'update'])->name('update');
        Route::put('/turnstile', [$controller, 'captchaCredentials'])->name('captcha.credentials');
        Route::post('/turnstile/test', [$controller, 'captchaTest'])->name('captcha.test');
        Route::put('/turnstile/enabled', [$controller, 'captchaEnable'])->name('captcha.enable');
    });

    Route::middleware(['auth', 'can:administrador'])
        ->prefix('client-import')
        ->name('client-import.')
        ->group(function () {
            Route::get('/', [ExternalClientImportController::class, 'showImportForm'])->name('index');
            Route::post('/', [ExternalClientImportController::class, 'importClient'])->name('store');
        });

    require base_path('routes/cos-notifications.php');

    Route::get('admin/cos-notifications/history', [\App\Http\Controllers\CosStatusNotificationController::class, 'history'])
        ->middleware(['auth', 'can:administrador'])->name('cos-notifications.history');

    Route::middleware(['auth', 'can:administrador'])
        ->prefix('admin/marketing')
        ->name('marketing.')
        ->group(function () {
            Route::get('/', [MarketingCampaignController::class, 'dashboard'])->name('dashboard');
            Route::get('/campaigns/create', [MarketingCampaignController::class, 'create'])->name('campaigns.create');
            Route::post('/campaigns/preview-random-recipient', [MarketingCampaignController::class, 'previewWithRandomUser'])->name('campaigns.preview-random-recipient');
            Route::post('/campaigns', [MarketingCampaignController::class, 'store'])->name('campaigns.store');
            Route::get('/campaigns/{campaign}', [MarketingCampaignController::class, 'show'])->name('campaigns.show');
            Route::get('/campaigns/{campaign}/edit', [MarketingCampaignController::class, 'edit'])->name('campaigns.edit');
            Route::put('/campaigns/{campaign}', [MarketingCampaignController::class, 'update'])->name('campaigns.update');
            Route::post('/campaigns/{campaign}/send', [MarketingCampaignController::class, 'send'])->name('campaigns.send');
            Route::post('/campaigns/{campaign}/pause', [MarketingCampaignController::class, 'pause'])->name('campaigns.pause');
            Route::post('/campaigns/{campaign}/test', [MarketingCampaignController::class, 'sendTest'])->name('campaigns.test');
            Route::get('/lists', [MarketingCampaignController::class, 'lists'])->name('lists.index');
            Route::post('/lists/import', [MarketingCampaignController::class, 'importList'])->name('lists.import');
            Route::get('/templates', [MarketingCampaignController::class, 'templates'])->name('templates.index');
            Route::post('/templates', [MarketingCampaignController::class, 'storeTemplate'])->name('templates.store');
            Route::post('/templates/generate', [MarketingCampaignController::class, 'generateTemplate'])
                ->middleware('throttle:5,1')->name('templates.generate');
            Route::put('/templates/prompt', [MarketingCampaignController::class, 'saveTemplatePrompt'])
                ->middleware('throttle:20,1')->name('templates.prompt.update');
            Route::get('/templates/{template}/edit', [MarketingCampaignController::class, 'editTemplate'])->whereNumber('template')->name('templates.edit');
            Route::put('/templates/{template}', [MarketingCampaignController::class, 'updateTemplate'])->whereNumber('template')->name('templates.update');
            Route::post('/templates/images', [MarketingCampaignController::class, 'uploadTemplateImage'])->name('templates.images.store');
            Route::get('/setup', [MarketingCampaignController::class, 'setup'])->name('setup');
        });

    Route::middleware(['can:admin.payments', 'can:notCliente'])->prefix('admin/quick-payments')->name('quick-payments.admin.')->group(function () {
        Route::get('/export', [\App\Http\Controllers\AdminQuickPaymentController::class, 'export'])->name('export');
        Route::get('/{payment}/transfer-receipt', \App\Http\Controllers\BankTransferReceiptController::class)
            ->whereNumber('payment')->name('transfer-receipt');
        Route::post('/{payment}/allocations/{allocation}/match', [\App\Http\Controllers\AdminQuickPaymentController::class, 'allocation'])
            ->whereNumber('payment')->whereNumber('allocation')->name('allocation');
        Route::get('/', [\App\Http\Controllers\AdminQuickPaymentController::class, 'listing'])->defaults('navigation_title', 'Banca Online 2026 · Pagos por conciliar')->name('index');
        Route::post('/{payment}/match', [\App\Http\Controllers\AdminQuickPaymentController::class, 'match'])->whereNumber('payment')->name('match');
        Route::post('/{payment}/quote', [\App\Http\Controllers\AdminQuickPaymentController::class, 'quote'])->whereNumber('payment')->middleware('can:administrador')->name('quote');
    });

    Route::middleware(['auth', 'can:administrador', 'can:notCliente'])->prefix('admin/navigation')->name('admin.navigation.')->group(function () {
        Route::get('/', [\App\Http\Controllers\AdminNavigationController::class, 'listing'])->name('index');
        Route::put('/', [\App\Http\Controllers\AdminNavigationController::class, 'update'])->name('update');
    });

    Route::middleware(['auth', 'can:administrador', 'can:notCliente'])
        ->prefix('admin/automation-webhooks')->name('admin.automation-webhooks.')->group(function () {
            $controller = \App\Http\Controllers\AutomationWebhookAdminController::class;
            Route::get('/', [$controller, 'index'])->name('index');
            Route::get('/create', [$controller, 'create'])->name('create');
            Route::post('/', [$controller, 'store'])->name('store');
            Route::get('/{source}/edit', [$controller, 'edit'])->name('edit');
            Route::patch('/{source}', [$controller, 'update'])->name('update');
            Route::patch('/{source}/disable', [$controller, 'disable'])->name('disable');
            Route::post('/{source}/dry-run', [$controller, 'dryRun'])->name('dry-run');
        });

    Route::middleware(['auth', 'can:administrador', 'can:notCliente'])
        ->prefix('admin/automations')
        ->name('automations.')
        ->group(function () {
            Route::get('/', [AutomationRuleController::class, 'listing'])->name('index');
            Route::get('/clients', [AutomationRuleController::class, 'clients'])->middleware('throttle:30,1')->name('clients');
            Route::get('/create', [AutomationRuleController::class, 'create'])->name('create');
            Route::post('/', [AutomationRuleController::class, 'store'])->name('store');
            Route::post('/run-due', [AutomationRuleController::class, 'runDue'])->name('run-due');
            Route::patch('/{automation}/toggle', [AutomationRuleController::class, 'toggle'])->name('toggle');
            Route::get('/{automation}/edit', [AutomationRuleController::class, 'edit'])->name('edit');
            Route::put('/{automation}', [AutomationRuleController::class, 'update'])->name('update');
            Route::delete('/{automation}', [AutomationRuleController::class, 'destroy'])->name('destroy');
        });

    Route::middleware(['auth', 'can:administrador'])
        ->prefix('admin/crm/leads')
        ->name('crm.leads.')
        ->group(function () {
            Route::get('/', [\App\Http\Controllers\CrmLeadController::class, 'listing'])->name('index');
            Route::get('/create', [\App\Http\Controllers\CrmLeadController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\CrmLeadController::class, 'store'])->name('store');
            Route::get('/{lead}/edit', [\App\Http\Controllers\CrmLeadController::class, 'edit'])->name('edit');
            Route::get('/{lead}', [\App\Http\Controllers\CrmLeadController::class, 'show'])->whereNumber('lead')->name('show');
            Route::put('/{lead}', [\App\Http\Controllers\CrmLeadController::class, 'update'])->name('update');
        });

    Route::middleware(['auth', 'can:administrador'])
        ->prefix('admin/crm')
        ->name('crm.')
        ->group(function () {
            Route::get('/contacts/search', \App\Http\Controllers\CrmContactLookupController::class)->name('contacts.search');
            Route::get('/activities', [\App\Http\Controllers\CrmActivityController::class, 'listing'])->name('activities.index');
            Route::get('/activities/create', [\App\Http\Controllers\CrmActivityController::class, 'create'])->name('activities.create');
            Route::post('/activities', [\App\Http\Controllers\CrmActivityController::class, 'store'])->name('activities.store');
            Route::get('/activities/{activity}/edit', [\App\Http\Controllers\CrmActivityController::class, 'edit'])->name('activities.edit');
            Route::put('/activities/{activity}', [\App\Http\Controllers\CrmActivityController::class, 'update'])->name('activities.update');
            Route::patch('/activities/{activity}/follow-up', [\App\Http\Controllers\CrmActivityController::class, 'completeFollowUp'])
                ->whereNumber('activity')->name('activities.follow-up.complete');
            Route::get('/quotes', [\App\Http\Controllers\CrmQuoteController::class, 'listing'])->name('quotes.index');
            Route::get('/quotes/dashboard', [\App\Http\Controllers\CrmQuoteController::class, 'dashboard'])->name('quotes.dashboard');
            Route::get('/quotes/create', [\App\Http\Controllers\CrmQuoteController::class, 'create'])->name('quotes.create');
            Route::prefix('quotes/batches')->name('quote-batches.')->group(function () {
                Route::get('/',[\App\Http\Controllers\CrmQuoteBatchController::class,'listing'])->name('index');
                Route::get('/create',[\App\Http\Controllers\CrmQuoteBatchController::class,'create'])->name('create');
                Route::get('/sample',[\App\Http\Controllers\CrmQuoteBatchController::class,'sample'])->name('sample');
                Route::post('/',[\App\Http\Controllers\CrmQuoteBatchController::class,'store'])->middleware('throttle:10,1')->name('store');
                Route::get('/{batch}',[\App\Http\Controllers\CrmQuoteBatchController::class,'show'])->whereNumber('batch')->name('show');
                Route::get('/{batch}/preview',[\App\Http\Controllers\CrmQuoteBatchController::class,'preview'])->whereNumber('batch')->name('preview');
                Route::post('/{batch}/confirm',[\App\Http\Controllers\CrmQuoteBatchController::class,'confirm'])->whereNumber('batch')->name('confirm');
                Route::post('/{batch}/selection',[\App\Http\Controllers\CrmQuoteBatchController::class,'selection'])->whereNumber('batch')->name('selection');
                Route::post('/{batch}/cancel',[\App\Http\Controllers\CrmQuoteBatchController::class,'cancel'])->whereNumber('batch')->name('cancel');
            });
            Route::get('/quotes/templates', [\App\Http\Controllers\CrmQuoteTemplateController::class, 'listing'])->name('quote-templates.index');
            Route::get('/quotes/templates/create', [\App\Http\Controllers\CrmQuoteTemplateController::class, 'create'])->name('quote-templates.create');
            Route::post('/quotes/templates', [\App\Http\Controllers\CrmQuoteTemplateController::class, 'store'])->name('quote-templates.store');
            Route::get('/quotes/templates/{template}/edit', [\App\Http\Controllers\CrmQuoteTemplateController::class, 'edit'])->whereNumber('template')->name('quote-templates.edit');
            Route::put('/quotes/templates/{template}', [\App\Http\Controllers\CrmQuoteTemplateController::class, 'update'])->whereNumber('template')->name('quote-templates.update');
            Route::post('/quotes', [\App\Http\Controllers\CrmQuoteController::class, 'store'])->name('quotes.store');
            Route::get('/quotes/{quote}/edit', [\App\Http\Controllers\CrmQuoteController::class, 'edit'])->name('quotes.edit');
            Route::put('/quotes/{quote}', [\App\Http\Controllers\CrmQuoteController::class, 'update'])->name('quotes.update');
            Route::delete('/quotes/{quote}', [\App\Http\Controllers\CrmQuoteController::class, 'destroy'])
                ->whereNumber('quote')->middleware('can:superadmin')->name('quotes.destroy');
            Route::get('/quotes/{quote}', [\App\Http\Controllers\CrmQuoteController::class, 'show'])->whereNumber('quote')->name('quotes.show');
            Route::get('/quotes/{quote}/preview', [\App\Http\Controllers\CrmQuoteController::class, 'preview'])->whereNumber('quote')->name('quotes.preview');
            Route::get('/quotes/{quote}/email-preview', [\App\Http\Controllers\CrmQuoteController::class, 'emailPreview'])->whereNumber('quote')->name('quotes.email-preview');
            Route::get('/quotes/{quote}/pdf', [\App\Http\Controllers\CrmQuoteController::class, 'pdf'])->whereNumber('quote')->name('quotes.pdf');
            Route::get('/quotes/{quote}/receipt', [\App\Http\Controllers\CrmQuoteController::class, 'receipt'])->whereNumber('quote')->name('quotes.receipt');
            Route::post('/quotes/{quote}/external-payment', [\App\Http\Controllers\CrmQuoteController::class, 'externalPayment'])->whereNumber('quote')->name('quotes.external-payment');
            Route::post('/quotes/{quote}/stop-balance-followups', [\App\Http\Controllers\CrmQuoteController::class, 'stopBalanceFollowups'])->whereNumber('quote')->name('quotes.stop-balance-followups');
            Route::post('/quotes/{quote}/send', [\App\Http\Controllers\CrmQuoteController::class, 'send'])->whereNumber('quote')->middleware('throttle:5,1')->name('quotes.send');
            Route::post('/quotes/{quote}/response', [\App\Http\Controllers\CrmQuoteController::class, 'response'])->whereNumber('quote')->name('quotes.response');
            Route::post('/quotes/{quote}/stop', [\App\Http\Controllers\CrmQuoteController::class, 'stop'])->whereNumber('quote')->name('quotes.stop');
        });

    Route::middleware(['auth', 'can:superadmin'])
        ->prefix('admin/crm/internal-users')
        ->name('crm.internal-users.')
        ->group(function () {
            Route::get('/', [UserController::class, 'internalIndex'])->name('index');
            Route::get('/create', [\App\Http\Controllers\CrmInternalUserController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\CrmInternalUserController::class, 'store'])->name('store');
            Route::delete('/{user}', [\App\Http\Controllers\CrmInternalUserController::class, 'destroy'])->name('destroy');
        });

    Route::middleware(['auth', 'can:administrador'])
        ->prefix('admin/unification-map')
        ->name('unification-map.')
        ->group(function () {
            Route::get('/', [UnificationMapController::class, 'map'])->name('index');
            Route::post('/catalogues/refresh', [UnificationMapController::class, 'refreshCatalogues'])->name('catalogues.refresh');
            Route::get('/catalogues/status', [UnificationMapController::class, 'catalogueStatus'])->name('catalogues.status');
            Route::get('/fields', [UnificationMapController::class, 'fields'])->name('fields');
            Route::get('/monday/boards', [UnificationMapController::class, 'mondayBoards'])->name('monday.boards');
            Route::get('/monday/fields', [UnificationMapController::class, 'mondayFields'])->name('monday.fields');
            Route::get('/diagram', [UnificationMapController::class, 'diagram'])->name('diagram');
            Route::get('/relations/automatic', [UnificationMapController::class, 'automaticRelations'])->name('relations.automatic');
            Route::post('/suggest', [UnificationMapController::class, 'suggest'])->name('suggest');
            Route::post('/relations', [UnificationMapController::class, 'storeRelation'])->name('relations.store');
            Route::post('/relations/bulk', [UnificationMapController::class, 'storeRelationsBulk'])->name('relations.bulk');
            Route::post('/', [UnificationMapController::class, 'store'])->name('store');
            Route::patch('/relations/{auditRelation}', [UnificationMapController::class, 'reviewRelation'])->name('relations.review');
            Route::patch('/{auditLink}', [UnificationMapController::class, 'review'])->name('review');
        });

    Route::middleware(['auth'])->group(function () {
        Route::get('/contrato-coordinador', [ContratoCoordinadorController::class, 'form'])
            ->name('contrato.coordinador.form');

        Route::get('/contrato-coordinador/confirmar', [ContratoCoordinadorController::class, 'confirm'])
            ->name('contrato.coordinador.confirm');
    });

    // ─── TAREAS ───────────────────────────────────────────────
    Route::middleware(['can:administrador', 'can:notCliente'])->prefix('organigrama')->name('organization.')->group(function () {
        Route::get('/', [\App\Http\Controllers\OrganizationController::class, 'index'])->name('index');
        Route::get('/{position}', [\App\Http\Controllers\OrganizationController::class, 'show'])->whereNumber('position')->name('show');
        Route::patch('/{position}', [\App\Http\Controllers\OrganizationController::class, 'update'])->whereNumber('position')->name('update');
    });

    Route::middleware(['auth', 'can:tasks.view'])->prefix('tableros')->name('kanban.')->group(function () {
        Route::get('/', [KanbanBoardController::class, 'index'])->name('index');
        Route::post('/', [KanbanBoardController::class, 'store'])->name('store');
        Route::middleware('can:administrador')->group(function () {
            Route::get('/organigrama', [KanbanBoardController::class, 'orgChart'])->name('org-chart');
            Route::post('/organigrama', [KanbanBoardController::class, 'storeReportingLine'])->name('org-chart.store');
            Route::delete('/organigrama/{line}', [KanbanBoardController::class, 'destroyReportingLine'])->name('org-chart.destroy');
        });
        Route::get('/{board}', [KanbanBoardController::class, 'show'])->name('show');
        Route::patch('/{board}', [KanbanBoardController::class, 'update'])->name('update');
        Route::delete('/{board}', [KanbanBoardController::class, 'destroy'])->name('destroy');
        Route::post('/{board}/columns', [KanbanBoardController::class, 'storeColumn'])->name('columns.store');
        Route::patch('/{board}/columns/order', [KanbanBoardController::class, 'reorderColumns'])->name('columns.reorder');
        Route::patch('/{board}/columns/{column}', [KanbanBoardController::class, 'updateColumn'])->name('columns.update');
        Route::delete('/{board}/columns/{column}', [KanbanBoardController::class, 'destroyColumn'])->name('columns.destroy');
        Route::post('/{board}/columns/{column}/cards', [KanbanBoardController::class, 'storeCard'])->name('cards.store');
        Route::patch('/{board}/cards/{card}', [KanbanBoardController::class, 'updateCard'])->name('cards.update');
        Route::delete('/{board}/cards/{card}', [KanbanBoardController::class, 'destroyCard'])->name('cards.destroy');
        Route::patch('/{board}/cards/{card}/move', [KanbanBoardController::class, 'moveCard'])->name('cards.move');
    });

    Route::middleware(['auth'])->prefix('tasks')->name('tasks.')->group(function () {

        Route::middleware('can:administrador')
         ->prefix('admin')
         ->name('admin.')
         ->group(function () {

             Route::get('/',                [AdminTaskController::class, 'table'])->name('index');
             Route::get('/create',          [AdminTaskController::class, 'create'])->name('create');
             Route::get('/summary',         [AdminTaskController::class, 'summary'])->name('summary');
             Route::get('/reports',         [AdminTaskController::class, 'reports'])->name('reports');
             Route::get('/reports/export',  [AdminTaskController::class, 'exportReport'])->name('reports.export');
             Route::post('/generate-daily', [AdminTaskController::class, 'generateDaily'])->name('generate-daily');
             Route::post('/daily-workflow/force', [AdminTaskController::class, 'forceDailyWorkflow'])->name('daily-workflow.force');
             Route::post('/bulk-reassign-contacts', [AdminTaskController::class, 'bulkReassignContacts'])->name('bulk-reassign-contacts');
             Route::post('/',               [AdminTaskController::class, 'store'])->name('store');
             Route::delete('/bulk',          [AdminTaskController::class, 'bulkDestroy'])->name('bulk-destroy');
             Route::delete('/bulk-filtered', [AdminTaskController::class, 'bulkDestroyFiltered'])->name('bulk-destroy-filtered');

             Route::get('/{task}/edit',     [AdminTaskController::class, 'edit'])->name('edit');
             Route::put('/{task}',          [AdminTaskController::class, 'update'])->name('update');
             Route::delete('/{task}',       [AdminTaskController::class, 'destroy'])->name('destroy');
         });

        // ── Asesor DESPUÉS ────────────────────────────
        Route::get('/',             [TaskController::class, 'table'])->name('index');
        Route::get('/{task}',       [TaskController::class, 'show'])->name('show');
        Route::put('/{task}/complete-internal', [TaskController::class, 'completeInternal'])->name('completeInternal');
        Route::put('/{task}/sales-tracking', [TaskController::class, 'updateSalesTracking'])->name('updateSalesTracking');
        Route::post('/{task}/flow', [TaskController::class, 'submitFlow'])->name('submitFlow');
        Route::post('/{task}/sync-contact', [TaskController::class, 'syncContact'])->name('syncContact');
    });

    // ── Facturas propias (auth + admin) ──────────────────────────────────
    Route::middleware(['auth', 'can:administrador'])->group(function () {

        Route::resource('invoices', InvoiceController::class);

        Route::get('invoices/{invoice}/pdf', InvoicePdfController::class)
            ->name('invoices.pdf');

        // AJAX
        Route::get('invoices-user-data/{user}', [InvoiceController::class, 'getUserData'])
            ->name('invoices.user-data');
        Route::get('invoices-user-search', [InvoiceController::class, 'searchUsers'])
            ->name('invoices.user-search');

    });

    Route::resource('admin/consultation-calendars', AdminConsultationCalendarController::class)
        ->names('admin.consultation-calendars')
        ->except(['show'])
        ->middleware(['auth', 'can:administrador']);

    Route::post('kalendia/timezone', function (\Illuminate\Http\Request $request) {
        $data = $request->validate(['timezone'=>['bail','required','string','timezone:all']]);
        $request->session()->put('kalendia_timezone', $data['timezone']);
        return response()->noContent();
    })->middleware(['auth','throttle:60,1'])->name('kalendia.timezone');

    Route::get('admin/plataformas/importaciones', [\App\Http\Controllers\AdminPlatformImportController::class, 'overview'])
        ->name('admin.platforms.imports.index');
    Route::post('admin/plataformas/importaciones', [\App\Http\Controllers\AdminPlatformImportController::class, 'queue'])
        ->middleware('throttle:6,1')->name('admin.platforms.imports.store');

    Route::get('admin/stripe', [\App\Http\Controllers\StripeAdminWorkspaceController::class, 'workspace'])
        ->middleware(['can:stripe.manage', 'throttle:20,1'])->name('admin.stripe.workspace');
    Route::get('admin/stripe/{account}/{id}', [\App\Http\Controllers\StripeAdminWorkspaceController::class, 'detail'])
        ->where(['account' => 'main|spain_legacy', 'id' => '(?:evt|ch|pi|in|re|du|dp)_[A-Za-z0-9_-]{1,180}'])
        ->middleware(['can:stripe.manage', 'throttle:30,1'])->name('admin.stripe.detail');

    Route::get('admin/plataformas/stripe/{account}/auditoria-pagos', [\App\Http\Controllers\StripeAdminWorkspaceController::class, 'legacyAudit'])
        ->where('account', 'main|spain_legacy')
        ->middleware(['auth', 'can:stripe.manage', 'throttle:12,1'])
        ->name('admin.platforms.audit');

    Route::get('admin/finance/paypal-history', [\App\Http\Controllers\AdminPaypalHistoryController::class, 'listing'])
        ->middleware(['auth','can:paypal.history','throttle:30,1'])->name('admin.paypal.history');

    Route::middleware(['auth'])->prefix('admin/plataformas/{provider}/{account}')->name('admin.platforms.')
        ->where(['provider'=>'stripe|kalendia','account'=>'main|spain_legacy'])->group(function () {
        $controller=\App\Http\Controllers\AdminPlatformController::class;
        Route::get('/',[$controller,'dashboard'])->name('index');
        Route::get('webhooks',[$controller,'monitor'])->name('monitor');
        Route::post('comprobar',[$controller,'check'])->middleware('throttle:6,1')->name('check');
        Route::post('clientes',[$controller,'createCustomer'])->middleware('throttle:10,1')->name('customers.store');
        Route::post('webhooks/{event}/reintentar',[$controller,'retry'])->middleware('throttle:10,1')->name('retry');
        Route::get('registros/{record}',[$controller,'show'])->name('show');
        Route::post('registros/{record}/actualizar',[$controller,'refresh'])->middleware('throttle:10,1')->name('refresh');
        Route::post('registros/{record}/operar',[$controller,'operate'])->middleware('throttle:10,1')->name('operate');
        Route::get('registros/{record}/notas',[$controller,'notes'])->middleware('throttle:20,1')->name('notes');
        Route::get('registros/{record}/horarios',[$controller,'bookingOptions'])->middleware('throttle:20,1')->name('booking');
        Route::post('operaciones/{operation}/reintentar',[$controller,'retryOperation'])->middleware('throttle:10,1')->name('operation.retry');
        Route::get('datos/{resource}',[$controller,'records'])->name('records');
        Route::post('datos/{resource}/sincronizar',[$controller,'sync'])->middleware('throttle:10,1')->name('sync');
        Route::post('datos/{resource}/buscar',[$controller,'lookup'])->middleware('throttle:20,1')->name('lookup');
    });

    Route::middleware(['auth', 'can:kalendia.manage'])->prefix('admin/kalendia')->name('admin.kalendia.')->group(function () {
        Route::get('consultas', [\App\Http\Controllers\AdminKalendiaController::class, 'offers'])->name('offers');
        Route::post('consultas/sincronizar', [\App\Http\Controllers\AdminKalendiaController::class, 'syncOffers'])->middleware('throttle:6,1')->name('offers.sync');
        Route::post('consultas', [\App\Http\Controllers\AdminKalendiaController::class, 'saveOffer'])->name('offers.store');
        Route::put('consultas/{offer}', [\App\Http\Controllers\AdminKalendiaController::class, 'saveOffer'])->name('offers.update');
        Route::get('citas', [\App\Http\Controllers\AdminKalendiaController::class, 'appointments'])->name('appointments');
        Route::get('eventos', [\App\Http\Controllers\AdminKalendiaController::class, 'events'])->name('events');
        Route::post('sincronizar', [\App\Http\Controllers\AdminKalendiaController::class, 'refresh'])->middleware('throttle:6,1')->name('refresh');
        Route::get('citas/{appointment}', [\App\Http\Controllers\AdminKalendiaController::class, 'show'])->name('appointment');
        Route::post('citas/{appointment}', [\App\Http\Controllers\AdminKalendiaController::class, 'change'])->middleware('throttle:10,1')->name('change');
    });

    Route::get('referral-codes/validate', [CoordinatorReferralCodeController::class, 'validateCode'])
        ->name('referral-codes.validate')
        ->middleware(['auth']);

    Route::middleware(['auth', 'can:administrador'])
        ->prefix('admin/referral-codes')
        ->name('admin.referral-codes.')
        ->group(function () {
            Route::get('/', [CoordinatorReferralCodeController::class, 'index'])->name('index');
            Route::post('/sync', [CoordinatorReferralCodeController::class, 'sync'])->name('sync');
            Route::post('/send-all', [CoordinatorReferralCodeController::class, 'sendAll'])->name('send-all');
        });

    // ── Teamleader (auth + admin) ─────────────────────────────────────────
    Route::middleware(['auth', 'can:administrador'])
        ->prefix('teamleader/jobs')
        ->name('teamleader.jobs.')
        ->group(function () {
            Route::get('/', [TeamleaderJobController::class, 'index'])->name('index');
            Route::post('/work', [TeamleaderJobController::class, 'work'])->name('work');
            Route::post('/failed/retry', [TeamleaderJobController::class, 'retryFailed'])->name('failed.retry');
            Route::post('/failed/{failedJob}/retry', [TeamleaderJobController::class, 'retryFailedJob'])->name('failed.retry-one');
            Route::delete('/failed', [TeamleaderJobController::class, 'clearFailed'])->name('failed.clear');
            Route::delete('/failed/{failedJob}', [TeamleaderJobController::class, 'clearFailedJob'])->name('failed.clear-one');
        });

    Route::middleware(['auth', 'can:tl.view'])
        ->prefix('teamleader')
        ->name('teamleader.')
        ->group(function () {

            Route::get('contacts',        [TlContactController::class, 'table'])->name('contacts.index');
            Route::get('contacts/{id}',   [TlContactController::class, 'show'])->name('contacts.show');
            Route::post('contacts/{id}/refresh', [TlContactController::class, 'refresh'])
                ->middleware('can:administrador')
                ->name('contacts.refresh');
            Route::post('contacts/{id}/documents/import', [TlContactController::class, 'importDocuments'])
                ->middleware('can:administrador')
                ->name('contacts.documents.import');

            Route::get('projects',        [TlProjectController::class, 'table'])->name('projects.index');
            Route::get('projects/{id}',   [TlProjectController::class, 'show'])->name('projects.show');

            Route::get('deals/{id}',      [TlDealController::class, 'show'])->name('deals.show');

            Route::get('invoices',        [TlInvoiceController::class, 'table'])->name('invoices.index');
            Route::get('invoices/{id}',   [TlInvoiceController::class, 'show'])->name('invoices.show');

            Route::get('invoices/{id}/pdf', TlInvoicePdfController::class)->name('invoices.pdf');
            Route::get('documents', [TlDocumentController::class, 'table'])->name('documents.index');
            Route::get('documents/{id}/download', TlDocumentDownloadController::class)->name('documents.download');

        });

    Route::middleware(['auth'])->group(function () {
        Route::get('/strategic-suggestions', [StrategicSuggestionController::class, 'main'])
            ->name('strategic-suggestions.index');

        Route::get('/strategic-suggestions/create', [StrategicSuggestionController::class, 'create'])
            ->name('strategic-suggestions.create');

        Route::post('/strategic-suggestions', [StrategicSuggestionController::class, 'store'])
            ->name('strategic-suggestions.store');

        Route::get('/strategic-suggestions/{strategic_suggestion}', [StrategicSuggestionController::class, 'show'])
            ->name('strategic-suggestions.show');

        Route::put('/strategic-suggestions/{strategic_suggestion}', [StrategicSuggestionController::class, 'update'])
            ->name('strategic-suggestions.update');

        Route::delete('/strategic-suggestions/{strategic_suggestion}', [StrategicSuggestionController::class, 'destroy'])
            ->name('strategic-suggestions.destroy');

        Route::post('/strategic-suggestions/{suggestion}/reply', [StrategicSuggestionController::class, 'reply'])
            ->name('strategic-suggestions.reply');

        Route::get('/strategic-suggestion-attachments/{attachment}/download', [StrategicSuggestionAttachmentController::class, 'download'])
            ->name('strategic-suggestions.attachments.download');
    });

    Route::middleware(['auth'])->group(function () {
        Route::resource('hubspot-owners', HubspotOwnerController::class)
            ->except(['show']);

        Route::get('/ajax/users', [HubspotOwnerController::class, 'searchUsers'])
            ->name('ajax.users.search');

        Route::post('/hubspot-owners/{owner}/assign-user', [HubspotOwnerController::class, 'assign'])
            ->name('hubspot_owners.assign_user');

        Route::post('/hubspot-owners/users/{user}/task-assignment', [HubspotOwnerController::class, 'toggleTaskAssignment'])
            ->name('hubspot_owners.task_assignment');
    });

    Route::prefix('crud/lists')->name('crud.lists.')->group(function () {
        Route::get('/', [ListController::class, 'get'])->name('index')->middleware('can:lists.view');
        Route::get('/create', [ListController::class, 'create'])->name('create')->middleware('can:lists.create');
        Route::post('/', [ListController::class, 'store'])->name('store')->middleware('can:lists.create');

        Route::get('/{lista}', [ListController::class, 'show'])->name('show')->middleware('can:lists.view');
        Route::get('/{lista}/edit', [ListController::class, 'edit'])->name('edit')->middleware('can:lists.edit');
        Route::put('/{lista}', [ListController::class, 'update'])->name('update')->middleware('can:lists.edit');
        Route::delete('/{lista}', [ListController::class, 'destroy'])->name('destroy')->middleware('can:lists.delete');

        // miembros
        Route::post('/{lista}/members/add', [ListController::class, 'addMembers'])
            ->name('members.add')->middleware('can:administrador');

        Route::post('/{lista}/members/import/preview', [ListController::class, 'previewMembersImport'])
            ->name('members.import.preview')->middleware('can:administrador');

        Route::post('/{lista}/members/import/process', [ListController::class, 'processMembersImport'])
            ->name('members.import.process')->middleware('can:administrador');

        Route::delete('/{lista}/members/{user}', [ListController::class, 'removeMember'])
            ->name('members.remove')->middleware('can:administrador');

        // marcar contactado
        Route::patch('/{lista}/members/{user}/contacted', [ListController::class, 'setContacted'])
            ->name('members.contacted')->middleware('can:lists.manage_members');
    });

    Route::get('/crud/users/{user}/edit-basic', [UserController::class, 'editBasic'])
        ->name('crud.users.editBasic')->middleware('auth');

    Route::get('/crud/users/{user}/information', [UserController::class, 'information'])
        ->middleware(['auth', 'can:crud.users.index'])
        ->name('crud.users.information');

    Route::put('/crud/users/{user}/update-basic', [UserController::class, 'updateBasic'])
        ->name('crud.users.updateBasic')->middleware('auth');

    Route::middleware(['auth', 'estado.vendedor'])->group(function () {
        Route::get('/dashboard', fn () => view('dashboard'))->name('dashboard');
    });

    Route::middleware(['auth', 'can:news.admin'])->group(function () {
        Route::get('news/admin', [NewsController::class, 'admin'])->name('news.admin');
        Route::post('news', [NewsController::class, 'store'])->name('news.store');
        Route::put('news/{news}', [NewsController::class, 'update'])->name('news.update');
        Route::delete('news/{news}', [NewsController::class, 'destroy'])->name('news.destroy');
    });

    Route::middleware(['auth', 'can:docs.view'])
        ->get('/docs', [DocumentController::class, 'library'])
        ->name('docs.index');

    Route::middleware(['auth', 'can:docs.view'])
        ->get('/docs/{id}/download', [DocumentController::class, 'download'])
        ->name('docs.download');

    // Admin (opcional)
    Route::middleware(['auth', 'can:docs.upload'])
        ->get('/admin/docs', [DocumentController::class, 'admin'])
        ->name('docs.admin');

    Route::middleware(['auth', 'can:docs.upload'])
        ->post('/admin/docs', [DocumentController::class, 'store'])
        ->name('docs.store');

    Route::middleware(['auth', 'can:docs.upload'])
        ->put('/admin/docs/{id}', [DocumentController::class, 'update'])
        ->name('docs.update');

    Route::middleware(['auth', 'can:docs.delete'])
        ->delete('/admin/docs/{id}', [DocumentController::class, 'destroy'])
        ->name('docs.destroy');

    Route::get('/acceso-restringido', function () {
        $user = auth()->user();
        abort_unless($user?->hasRole('Cliente'), 403);
        abort_unless($user->isClientAppAccessBlocked(), 404);

        return view('client-access-blocked');
    })
        ->middleware('auth')
        ->name('client-access-blocked');

    // Vista inicio
    Route::get('/', [Controller::class, 'index'])->name('inicio')->middleware(['auth', 'verified']);

    Route::get('listProjectsWithProductoField', [ClienteController::class, 'listProjectsWithProductoField'])->name('listProjectsWithProductoField')->middleware('can:administrador');

    Route::prefix('admin/procesos')->middleware('can:administrador')->group(function () {
        Route::get('/', [CosPasoEditorController::class, 'index'])->name('admin.procesos.index');
        Route::get('/{cos}', [CosPasoEditorController::class, 'show'])->name('admin.procesos.show');
        Route::put('/pasos/{paso}', [CosPasoEditorController::class, 'updatePasoFull'])->name('admin.procesos.pasos.updateFull');
    });

    Route::middleware(['auth', 'can:clients.export'])->prefix('admin/client-exports')->name('admin.client-exports.')->group(function () {
        Route::get('/', [AdminClientExportController::class, 'listing'])->name('index');
        Route::get('/download', [AdminClientExportController::class, 'download'])->name('download');
    });

    // Grupo de rutas CRUD
    Route::middleware(['auth', 'can:superadmin'])->group(function () {
        Route::get('admin/superadmins', [\App\Http\Controllers\SuperadminController::class, 'listing'])->name('admin.superadmins.index');
        Route::patch('admin/superadmins/{user}', [\App\Http\Controllers\SuperadminController::class, 'update'])->name('admin.superadmins.update');
    });
    Route::group(['middleware' => ['auth'], 'as' => 'crud.'], function(){
        Route::get('cos/cartera', [\App\Http\Controllers\CosPortfolioController::class, 'listing'])
            ->name('cos.portfolio')->middleware('can:crud.users.index');
        Route::get('admin/finance/payment-reviews', [\App\Http\Controllers\CosOverpaymentController::class, 'listing'])
            ->name('finance.payment-reviews')->middleware('can:crud.users.index');
        Route::get('admin/finance/payment-reviews/{user}', \App\Http\Controllers\CosOverpaymentController::class)
            ->name('users.overpayments')->middleware('can:crud.users.index');
        Route::post('cos/cartera/asociaciones', [\App\Http\Controllers\CosPortfolioController::class, 'associate'])
            ->name('cos.portfolio.associate')->middleware('can:crud.users.index');
        Route::post('users/{user}/process-associations', [\App\Http\Controllers\CosProcessAssociationController::class, 'associate'])
            ->name('users.process-associations')->middleware('can:crud.users.index');
        Route::resource('permissions', PermissionController::class)->names('permissions')
                ->middleware('can:crud.permissions.index');
        Route::resource('roles', RoleController::class)->names('roles')
                ->middleware('can:crud.roles.index');
        Route::resource('users', UserController::class)->names('users')
                ->middleware('can:crud.users.index');
        Route::get('users/{user}/cos-refresh-status', [UserSyncController::class, 'refreshStatus'])
                ->name('users.cos-refresh-status')
                ->middleware('can:crud.users.index');
        Route::post('users/{user}/support-ticket', [SupportTicketController::class, 'storeForUser'])
                ->name('users.support-ticket')
                ->middleware('can:crud.users.index');
        Route::patch('users/{user}/owner', [UserController::class, 'updateOwner'])
                ->name('users.update-owner')
                ->middleware('can:crud.users.index');
        Route::patch('users/{user}/phase-payment-visibility', [UserController::class, 'updatePhasePaymentVisibility'])
                ->name('users.update-phase-payment-visibility')
                ->middleware('can:crud.users.index');
        Route::get('users/{user}/internal-chat', [ClientChatController::class, 'messages'])
                ->name('users.internal-chat.index')
                ->middleware('can:crud.users.index');
        Route::get('users/{user}/notes', [ClientNoteController::class, 'listing'])
                ->name('users.notes.index')
                ->middleware('can:crud.users.index');
        Route::post('users/{user}/notes', [ClientNoteController::class, 'store'])
                ->name('users.notes.store')
                ->middleware('can:crud.users.index');
        Route::delete('users/{user}/notes/{note}', [ClientNoteController::class, 'destroy'])
                ->name('users.notes.destroy')->middleware('can:client-notes.delete');
        Route::get('users/{user}/internal-chat/mentions', [ClientChatController::class, 'mentionableUsers'])
                ->name('users.internal-chat.mentions')
                ->middleware('can:crud.users.index');
        Route::post('users/{user}/internal-chat', [ClientChatController::class, 'storeMessage'])
                ->name('users.internal-chat.store')
                ->middleware('can:crud.users.index');
        Route::get('users/{user}/internal-chat/attachments/{attachment}', [ClientChatController::class, 'downloadChatAttachment'])
                ->name('users.internal-chat.attachments.download')
                ->middleware('can:crud.users.index');
        Route::resource('countries', CountryController::class)->names('countries')
                ->middleware('can:crud.countries.index');
        Route::resource('agclientes', AgclienteController::class)
                ->names([
                    'index' => 'agclientes.index',
                    'store' => 'agclientes.store',
                    'create' => 'agclientes.create',
                    'show' => 'agclientes.show',
                    'edit' => 'agclientes.edit',
                    'update' => 'agclientes.update',
                    'destroy' => 'agclientes.destroy',
                ])
                ->middleware('can:crud.agclientes.index');
        Route::resource('parentescos', ParentescoController::class)->names('parentescos')
                ->middleware('can:crud.parentescos.index');
        Route::resource('lados', LadoController::class)->names('lados')
                ->middleware('can:crud.lados.index');
        Route::resource('connections', ConnectionController::class)->names('connections')
                ->middleware('can:crud.connections.index');
        Route::resource('families', FamilyController::class)->names('families')
                ->middleware('can:crud.families.index');
        Route::resource('t_files', TFileController::class)->names('t_files')
                ->middleware('can:crud.t_files.index');
        Route::resource('files', FileController::class)->names('files')
                ->middleware('can:crud.files.index');
        Route::resource('libraries', LibraryController::class)->names('libraries')
                ->middleware('can:crud.libraries.index');
        Route::resource('formats', FormatController::class)->names('formats')
                ->middleware('can:crud.formats.index');
        Route::resource('books', BookController::class)->names('books')
                ->middleware('can:crud.books.index');
        Route::resource('miscelaneos', MiscelaneoController::class)->names('miscelaneos')
                ->middleware('can:crud.miscelaneos.index');
        Route::resource('coupons', CouponController::class)->names('coupons')
                ->middleware('can:crud.coupons.index');
        Route::get('servicios/monday/boards', [ServicioController::class, 'mondayBoards'])
                ->name('servicios.monday.boards')
                ->middleware('can:crud.servicios.index');
        Route::get('servicios/monday/groups', [ServicioController::class, 'mondayGroups'])
                ->name('servicios.monday.groups')
                ->middleware('can:crud.servicios.index');
        Route::get('servicios/promociones', [\App\Http\Controllers\ServicioPromotionController::class, 'index'])
                ->name('servicios.promotions.index')->middleware(['can:crud.servicios.index', 'can:crud.servicios.edit']);
        Route::post('servicios/promociones', [\App\Http\Controllers\ServicioPromotionController::class, 'store'])
                ->name('servicios.promotions.store')->middleware(['can:crud.servicios.index', 'can:crud.servicios.edit']);
        Route::resource('servicios', ServicioController::class)->names('servicios')
                ->middleware('can:crud.servicios.index');
        Route::resource('reports', ReportController::class)->names('reports')
                ->middleware('can:crud.reports.index');
        Route::resource('hsreferidos', HsReferidoController::class)->names('hsreferidos')
                ->middleware('can:crud.hsreferidos.index');
        Route::resource('comprobantes', FacturaController::class)->names('comprobantes')
                ->middleware('can:crud.comprobantes.index');
        Route::resource('solicitudcupones', SolicitudCuponController::class)->names('solicitudcupones')
                ->middleware('can:crud.solicitudcupones.index');
    });

    Route::get('alerts', [AlertController::class, 'index'])->name('alerts.index')->middleware('can:alertasapp.index');
    Route::get('alerts/create', [AlertController::class, 'create'])->name('alerts.create')->middleware('can:alertasapp.create');
    Route::post('alerts', [AlertController::class, 'store'])->name('alerts.store')->middleware('can:alertasapp.create');
    Route::delete('alerts/{alert}', [AlertController::class, 'destroy'])->name('alerts.destroy')->middleware('can:alertasapp.delete');

    Route::get('generalcoupons', [GeneralCouponController::class, 'index'])->name('generalcoupons.index')->middleware('can:generalcoupons.index');
    Route::get('generalcoupons/create', [GeneralCouponController::class, 'create'])->name('generalcoupons.create')->middleware('can:generalcoupons.create');
    Route::post('generalcoupons', [GeneralCouponController::class, 'store'])->name('generalcoupons.store')->middleware('can:generalcoupons.create');
    Route::delete('generalcoupons/{generalCoupon}', [GeneralCouponController::class, 'destroy'])->name('generalcoupons.destroy')->middleware('can:generalcoupons.delete');

    Route::post('agclientesnew', [AgClienteNewController::class, 'storeNotCliente'])
        ->name('agclientesnew.store')
        ->middleware('auth');
    Route::post('agclientesupdate', [AgClienteNewController::class, 'updateNotCliente'])
        ->name('agclientesnew.update')
        ->middleware('auth');
    Route::post('getclientfiles', [AgClienteNewController::class, 'getClientFiles'])->name('getclientfiles')->middleware('can:tree-files.view');
    Route::post('updatefiletype', [AgClienteNewController::class, 'updatefiletype'])->name('updatefiletype')->middleware('can:tree-files.edit');
    Route::post('storefile', [AgClienteNewController::class, 'storefile'])->name('storefile')->middleware('can:tree-files.create');
    Route::post('openfile', [AgClienteNewController::class, 'openfile'])->name('openfile')->middleware('can:tree-files.view');
    Route::post('deletefile', [AgClienteNewController::class, 'deletefile'])
        ->name('deletefile')
        ->middleware(['auth', 'can:crud.files.destroy']);
    Route::post('getfileedit', [AgClienteNewController::class, 'getfileedit'])->name('getfileedit')->middleware(['can:genealogista', 'can:crud.files.edit']);
    Route::post('getfileupdate', [AgClienteNewController::class, 'getfileupdate'])->name('getfileupdate')->middleware(['can:genealogista', 'can:crud.files.edit']);

    Route::post('/sincronizarhsytl', [NegocioController::class, 'sincronizarhsytl'])
        ->name('sincronizarhsytl')
        ->middleware(['auth', 'can:crud.users.index']);
    Route::middleware(['can:notCliente', 'can:crud.users.index'])->group(function () {
        Route::post('/guardarfase1', [NegocioController::class, 'guardarfase1'])->name('guardarfase1');
        Route::post('/guardarfase2', [NegocioController::class, 'guardarfase2'])->name('guardarfase2');
        Route::post('/guardarfase3', [NegocioController::class, 'guardarfase3'])->name('guardarfase3');
        Route::post('/guardarcartanat', [NegocioController::class, 'guardarcartanat'])->name('guardarcartanat');
        Route::post('/guardarfcjecil', [NegocioController::class, 'guardarfcjecil'])->name('guardarfcjecil');
        Route::post('/deals/{id}/update', [NegocioController::class, 'update'])
            ->name('deals.update')
            ->middleware(['auth', 'can:notCliente', 'can:crud.users.index']);

        Route::post('/exonerarfase1', [NegocioController::class, 'exonerarfase1'])->name('exonerarfase1');
        Route::post('/exonerarfase2', [NegocioController::class, 'exonerarfase2'])->name('exonerarfase2');
        Route::post('/exonerarfase3', [NegocioController::class, 'exonerarfase3'])->name('exonerarfase3');
        Route::post('/exonerarcartanat', [NegocioController::class, 'exonerarcartanat'])->name('exonerarcartanat');
        Route::post('/exonerarfcjecil', [NegocioController::class, 'exonerarcilfcje'])->name('exonerarcilfcje');
        Route::post('/incluidofase1cilfcje', [NegocioController::class, 'incluidofase1cilfcje'])->name('incluidofase1cilfcje');

        Route::post('etiquetasgenealogiamonday', [EtiquetaGenealogiaController::class, 'update'])->name('etiquetasgenealogiamonday');
    });

    Route::get('diarioindex',[ReportController::class, 'diarioindex'])->name('diarioindex')->middleware('can:reportes.index');
    Route::get('reportes/dashboard',[ReportController::class, 'dashboard'])->name('reportes.dashboard')->middleware('can:reportes.index');
    Route::get('mensualindex',[ReportController::class, 'mensualindex'])->name('mensualindex')->middleware('can:reportes.index');
    Route::get('anualindex',[ReportController::class, 'anualindex'])->name('anualindex')->middleware('can:reportes.index');
    Route::get('semanalindex',[ReportController::class, 'semanalindex'])->name('semanalindex')->middleware('can:reportes.index');
    Route::post('getreportediario',[ReportController::class, 'getreportediario'])->name('getreportediario')->middleware('can:reportes.index');
    Route::post('getreportemensual',[ReportController::class, 'getreportemensual'])->name('getreportemensual')->middleware('can:reportes.index');
    Route::post('getreportesemanal',[ReportController::class, 'getreportesemanal'])->name('getreportesemanal')->middleware('can:reportes.index');
    Route::post('getreporteanual',[ReportController::class, 'getreporteanual'])->name('getreporteanual')->middleware('can:reportes.index');

    Route::post('changepassword',[UserController::class, 'mypassword'])->name('changepassword');
    Route::post('adminchangepassword',[UserController::class, 'adminchangepassword'])->name('adminchangepassword')->middleware('can:admin.user-password');

    //TeamleaderTest

    Route::middleware(['auth', 'can:administrador'])->group(function () {
        Route::get('/teamleader/redirect', [TeamleaderController::class, 'redirectToProvider'])->name('teamleader.redirect');
        Route::get('/teamleader/callback', [TeamleaderController::class, 'handleProviderCallback'])->name('teamleader.callback');
    });
    Route::get('/teamleader/success', [TeamleaderController::class, 'success'])->name('teamleader.success');
    //Route::get('/teamleader/contacts', [TeamleaderController::class, 'getContacts'])->name('teamleader.contacts');

    //checkRegMondayTest
    Route::get('/checkMondayTest', [ClienteController::class, 'checkMondayTest'])->name('checkMondayTest')->middleware('can:administrador');

    Route::get('/deal/{id}/edit', [NegocioController::class, 'edit'])
        ->name('deals.edit')
        ->middleware(['auth', 'can:notCliente', 'can:crud.users.index']);
    Route::post('/deals/{id}/teamleader-suggestions', [NegocioController::class, 'sugerirAsociacionesTeamleader'])
        ->name('deals.teamleader.suggestions')
        ->middleware(['auth', 'can:notCliente', 'can:crud.users.index']);

    Route::get('/prompttreena', [TreenaController::class, 'index'])->name('treena.index')->middleware('can:administrador');

    Route::post('/updatetreena', [TreenaController::class, 'update'])->name('treena.update')->middleware('can:administrador');

    //Ruta GEDCOM por cliente
    Route::get('/downloadTree/{id}', [GedcomController::class, 'getGedcomCliente'])
        ->name('getGedcomCliente')
        ->middleware(['auth', 'can:administrador']);

    //Ruta Comprobantes de Pago
    Route::get('/downloadExcel/{id}', [GedcomController::class, 'getExcelCliente'])->name('getExcelCliente')->middleware('can:genealogista');

    //Ruta api GetEmail
    Route::get('/api/getemail/{id}', [UserController::class, 'getemail'])->name('getemail');

    Route::get('/viewfile/{id}', [FileController::class, 'viewFile'])->name('viewfile')->middleware('can:crud.files.index');
    Route::get('/client-files/{file}/content', [\App\Http\Controllers\ClientDocumentController::class, 'file'])
        ->middleware('auth')->name('client-files.content');
    Route::get('/client-document-requests/{documentRequest}/content', [\App\Http\Controllers\ClientDocumentController::class, 'requested'])
        ->middleware('auth')->name('client-document-requests.content');
    Route::get('/teamleader/invoices/{id}/stored-pdf', [\App\Http\Controllers\ClientDocumentController::class, 'invoice'])
        ->middleware(['auth', 'can:tl.view'])->name('teamleader.invoices.stored-pdf');
    Route::get('/teamleader/credit-notes/{id}/stored-pdf', [\App\Http\Controllers\ClientDocumentController::class, 'creditNote'])
        ->middleware(['auth', 'can:tl.view'])->name('teamleader.credit-notes.stored-pdf');

    //Ruta Comprobantes de Pago
    Route::get('/viewcomprobante/{id}', [FacturaController::class, 'viewcomprobante'])->name('viewcomprobante')->middleware('can:crud.comprobantes.index');
    Route::get('/viewcomprobantecliente/{id}', [FacturaController::class, 'viewcomprobantecliente'])->name('viewcomprobantecliente')->whereNumber('id');

    //panel administrativo status
    Route::get('/users/status/{id}', [UserController::class, 'getuserstatus'])->name('getuserstatus')->middleware('can:crud.users.index');

    Route::prefix('admin/client-restrictions')->name('admin.client-restrictions.')->middleware(['auth', 'can:clients.blocks.review'])->group(function () {
        Route::get('/', [\App\Http\Controllers\ClientRestrictionController::class, 'listing'])->name('index');
        Route::post('/scan', [\App\Http\Controllers\ClientRestrictionController::class, 'scan'])->name('scan');
        Route::post('/scans/{scan}/apply', [\App\Http\Controllers\ClientRestrictionController::class, 'apply'])->name('apply');
        Route::post('/users/{user}/unblock', [\App\Http\Controllers\ClientRestrictionController::class, 'unblock'])->name('unblock');
        Route::post('/users/{user}/refresh', [\App\Http\Controllers\ClientRestrictionController::class, 'refresh'])->name('refresh');
    });

    Route::post('/guardar-datos-personales', [UserController::class, 'savePersonalData'])
        ->middleware('auth')
        ->name('saveuserdata');

    Route::get('/admin/banca-online-2026', fn () => redirect()->route('quick-payments.admin.index'))->middleware(['can:admin.payments', 'can:notCliente'])->name('quick-payments.admin.entry');

    Route::middleware(['auth', 'can:administrador'])
        ->prefix('admin/banca-online-2026-anterior')
        ->name('admin.banca-online.')
        ->group(function () {
            Route::get('/', [AdminBancaOnlineController::class, 'index'])->defaults('navigation_title', 'Banca Online 2026 · Archivo')->name('index');
            Route::post('/sync', [AdminBancaOnlineController::class, 'sync'])->name('sync');
            Route::post('/items', [AdminBancaOnlineController::class, 'store'])->name('items.store');
            Route::put('/items/{servicio}', [AdminBancaOnlineController::class, 'update'])->name('items.update');
            Route::put('/packages/{servicio}', [AdminBancaOnlineController::class, 'updatePackage'])->name('packages.update');
        });

    //panel produccion y ventas status
    Route::get('/clientes/status/{agcliente}', [UserController::class, 'getuserstatus_ventas'])->name('getuserstatus_ventas')->middleware('can:crud.users.index');

    //panel CLIENTE status
    Route::get('/my_status', [UserController::class, 'my_status'])->name('my_status');

    Route::get('/cosvisitas', [CosVisitController::class, 'listado'])->name('cosvisitas')->middleware('can:cosvisitas.index');

    Route::middleware(['auth', 'can:administrador'])->group(function () {
        Route::get('/fixpassport', [UserController::class, 'fixpassport'])->name('fixpassport');
        Route::post('/fixpassport', [UserController::class, 'fixpassportprocess'])->name('fixpassportprocess');
    });

    //AJAX para activar y desactivar cupones

    Route::post('cuponaceptar/{id}',[SolicitudCuponController::class, 'aprobarcupon'])->name('cuponaceptar')->middleware('can:crud.solicitudcupones.index');
    Route::post('cuponrechazar/{id}',[SolicitudCuponController::class, 'rechazarcupon'])->name('rechazarcupon')->middleware('can:crud.solicitudcupones.index');

    Route::post('cuponenable',[CouponController::class, 'enable'])->name('cuponenable')->middleware('can:crud.coupons.edit');

    //Eliminar datos de factura en pay
    Route::post('/destroypayelement', [ClienteController::class, 'destroypayelement'])->name('destroypayelement');

    //GEDCOM EXPORT
    Route::get('/gedcomexport', [GedcomController::class, 'gedcomexport'])->name('gedcomexport')->middleware(['auth', 'can:administrador']);
    Route::get('/getGedcomGlobal', [GedcomController::class, 'getGedcomGlobal'])->name('getGedcomGlobal')->middleware(['auth', 'can:administrador']);
    Route::post('/gedcom/import', [GedcomController::class, 'import'])->name('gedcom.import')->middleware(['auth', 'can:administrador']);

    //Rutas para Stripe:
    Route::get('stripeverify', [StripeController::class, 'stripeverify'])->name('stripeverify')
            ->middleware('can:crud.stripeverify.index');
    Route::middleware('can:crud.stripeverify.index')->group(function () {
        Route::post('stripefind', [StripeController::class, 'stripefind'])->name('stripefind');
        Route::post('stripegetidpago', [StripeController::class, 'stripegetidpago'])->name('stripegetidpago');
        Route::post('stripeupdatedata',[StripeController::class, 'stripeupdatedata'])->name('stripeupdatedata');
        Route::get('listLatestStripeData', [StripeController::class, 'listLatestStripeData'])->name('listLatestStripeData');
        Route::post('/listLatestStripeData/export', [StripeController::class, 'exportdatastripeexcel'])->name('exportdatastripeexcel');
        Route::post('/listLatestStripeData/getStripeAJAX', [StripeController::class, 'getStripeAJAX'])->name('getStripeAJAX');
    });

    //Rutas para Monday:
    Route::get('/mondayreportes', [MondayController::class, 'mondayreportes'])->name('mondayreportes')
            ->middleware('can:crud.mondayreportes.index');

    Route::middleware('can:crud.mondayreportes.index')
        ->prefix('admin/monday')
        ->name('admin.monday.')
        ->group(function () {
            Route::get('/', [MondayMirrorController::class, 'dashboard'])->name('index');
            Route::get('/actividad', [MondayMirrorController::class, 'activity'])->name('activity');
            Route::get('/tableros/{board}', [MondayMirrorController::class, 'showBoard'])->name('boards.show');
            Route::get('/elementos/{item}', [MondayMirrorController::class, 'showItem'])->name('items.show');
        });

    Route::get('/mondayregistrar', [MondayController::class, 'mondayregistrar'])->name('mondayregistrar')
            ->middleware('can:crud.mondayreportes.index');

    Route::post('/registrarMD', [MondayController::class, 'registrarMD'])->name('registrarMD')->middleware('can:crud.mondayreportes.index');

    //Rutas para servicios de vinculaciones
    Route::get('/vinculaciones', [ClienteController::class, 'vinculaciones'])->name('cliente.vinculaciones')->middleware('can:cliente');
    Route::get('/vinculaciones/{id}', [ClienteController::class, 'regvinculaciones'])->name('cliente.regvinculaciones');

    //rutas para firma de contrato
    Route::get('/contrato', [ClienteController::class, 'contrato'])->name('cliente.contrato')->middleware('can:cliente');
    Route::get('/checkContrato', [ClienteController::class, 'checkContrato'])->name('checkContrato');

    //
    Route::get('/hermanoscliente', [ClienteController::class, 'hermanoscliente'])->name('cliente.hermanos')->middleware('can:cliente');

    Route::post('/registrarhermanoscliente', [HermanoController::class, 'registrarhermanoscliente'])->name('registrarhermanoscliente');

    //Verificarcupon

    Route::get('/cuponaplicado', function(){
        return redirect()->route('clientes.getinfo')->with("status","exito");
    })->name('cuponaplicado');

    Route::post('/fixCouponHubspot', [CouponController::class, 'fixCouponHubspot'])->name('fixCouponHubspot')->middleware('can:administrador');

    Route::post('/fixPayDataHubspot', [ClienteController::class, 'fixPayDataHubspot'])->name('fixPayDataHubspot')->middleware('can:administrador');

    // Grupo de rutas para Consultas a base de datos
    Route::group(['middleware' => ['auth'], 'as' => 'consultas.'], function(){
        Route::get('consultaodx', [OnidexController::class, 'index'])->name('onidex.index')
            ->middleware('can:consultas.onidex.index');
        Route::post('consultaodx', [OnidexController::class, 'show'])->name('onidex.show')
            ->middleware('can:consultas.onidex.show');
    });

    Route::middleware(['auth:sanctum', 'verified'])->get('/dashboard', function () {
        return view('dashboard');
    })->name('dashboard');

    Route::group(['middleware' => ['auth', 'can:genealogista']], function(){
        Route::resource('family-groups', FamilyGroupController::class)
            ->only(['index', 'create', 'store', 'show', 'destroy']);
        Route::post('family-groups/{familyGroup}/recalculate', [FamilyGroupController::class, 'recalculate'])
            ->name('family-groups.recalculate');
        Route::post('family-groups/{familyGroup}/members', [FamilyGroupController::class, 'addMember'])
            ->name('family-groups.members.store');
        Route::delete('family-groups/{familyGroup}/members/{member}', [FamilyGroupController::class, 'removeMember'])
            ->name('family-groups.members.destroy');
    });

    // Grupo de rutas para vistas de árboles genealógicos
    Route::group(['middleware' => ['auth'], 'as' => 'arboles.'], function(){
        Route::get('albero/{IDCliente}', [AlberoController::class, 'arbelo'])->name('albero.index')
            ->middleware('can:genealogista');
        Route::get('tree/user/{user}', [TreeController::class, 'treeForUser'])->name('tree.user')
            ->middleware('can:genealogista');
        Route::get('tree/{IDCliente}', [TreeController::class, 'tree'])->name('tree.index')
            ->middleware('can:genealogista');
        Route::get('tree/{IDCliente}/branch/{id}/{gen}/{parent}', [TreeController::class, 'branch'])->name('tree.branch')
            ->middleware('can:genealogista');
        Route::post('tree/{IDCliente}/line-color/{id}', [TreeController::class, 'updateLineColor'])->name('tree.line-color')
            ->middleware('can:genealogista');
        Route::get('tree/{IDCliente}/person/{id}/detail', [TreeController::class, 'personDetail'])->name('tree.person-detail')
            ->middleware('can:genealogista');
        Route::get('tree/{IDCliente}/{id}/{gen}/{parent}', [TreeController::class, 'treepart'])->name('tree.treepart')
            ->middleware('can:genealogista');
        Route::get('olivo/{IDCliente}', [OlivoController::class, 'olivo'])->name('olivo.index')
            ->middleware('can:genealogista');
    });

    // Grupo de rutas para vistas de clientes
    Route::group(['middleware' => ['auth'], 'as' => 'clientes.'], function(){
        Route::get('mis-reuniones', [\App\Http\Controllers\ClientConsultationController::class, 'meetings'])->middleware('can:cliente')->name('meetings');
        Route::get('consultas', [\App\Http\Controllers\ClientConsultationController::class, 'catalog'])->middleware('can:cliente')->name('consultations');
        Route::post('consultas/{offer}', [\App\Http\Controllers\ClientConsultationController::class, 'purchase'])->middleware(['can:cliente','throttle:6,1'])->name('consultations.purchase');
        Route::get('consultas/pago/{order}', [\App\Http\Controllers\ClientConsultationController::class, 'checkout'])->middleware('can:cliente')->name('consultations.checkout');
        Route::post('consultas/pago/{order}/intent', [\App\Http\Controllers\ClientConsultationController::class, 'intent'])->middleware(['can:cliente','throttle:6,1'])->name('consultations.intent');
        Route::get('consultas/pago/{order}/confirmar', [\App\Http\Controllers\ClientConsultationController::class, 'complete'])->middleware(['can:cliente','throttle:20,1'])->name('consultations.complete');
        Route::get('consultas/reservar/{purchase}', [\App\Http\Controllers\ClientConsultationController::class, 'reserve'])->whereNumber('purchase')->middleware('can:cliente')->name('consultations.reserve');
        Route::get('mi-reunion', [\App\Http\Controllers\ClientMeetingController::class, 'listing'])->name('meeting')->middleware('can:cliente');
        Route::get('mi-reunion/disponibilidad', [\App\Http\Controllers\ClientMeetingController::class, 'availability'])
            ->name('meeting.availability')->middleware(['can:cliente', 'throttle:60,1,kalendia-availability']);
        Route::post('mi-reunion/{purchase}', [\App\Http\Controllers\ClientMeetingController::class, 'book'])
            ->whereNumber('purchase')->name('meeting.book')->middleware('can:cliente');
        Route::get('tree', [ClienteController::class, 'tree'])->name('tree')
            ->middleware('can:cliente');
        Route::post('google-review', [GoogleReviewInvitationController::class, 'write'])->name('google-review')
            ->middleware('can:cliente');
        Route::get('salir', [ClienteController::class, 'salir'])->name('salir')
            ->middleware('can:cliente');
        Route::post('procesar', [ClienteController::class, 'procesar'])->name('procesar');
        Route::get('getinfo', [ClienteController::class, 'getinfo'])->name('getinfo')
            ->middleware('can:cliente');
        Route::get('formulario-001', [\App\Http\Controllers\NativeForm001Controller::class, 'show'])
            ->name('form001-native')->middleware('can:cliente');
        Route::post('formulario-001', [\App\Http\Controllers\NativeForm001Controller::class, 'store'])
            ->name('form001-native.store')->middleware(['can:cliente','throttle:6,1']);
        Route::get('formulario-001/archivos/{submission}/{field}', [\App\Http\Controllers\NativeForm001Controller::class, 'download'])
            ->whereNumber('submission')->where('field','[a-zA-Z0-9_]+')->name('form001-native.file');
        Route::get('pay', [ClienteController::class, 'pay'])->name('pay')
            ->middleware('can:cliente');
        Route::get('pagospendientes', [ClienteController::class, 'pagospendientes'])->name('pagospendientes')
            ->middleware('can:cliente');
        Route::get('status', [ClienteController::class, 'status'])->name('status')
        ->middleware('can:cliente');
        Route::get('support-ticket', [SupportTicketController::class, 'clientCreate'])->name('support-ticket.create')
            ->middleware('can:cliente');
        Route::post('support-ticket', [SupportTicketController::class, 'clientStore'])->name('support-ticket.store')
            ->middleware('can:cliente');
    });

    Route::middleware(['auth', 'can:cliente'])
        ->prefix('servicios-disponibles')
        ->name('service-store.')
        ->group(function () {
            Route::get('/', [ServiceStoreController::class, 'index'])->name('index');
            Route::get('/{servicio}', [ServiceStoreController::class, 'show'])->name('show');
            Route::post('/{servicio}', [ServiceStoreController::class, 'purchase'])->name('purchase');
        });

    Route::get('testcorreos', [CorreoController::class, 'testcorreos'])->name('testcorreos')->middleware('can:administrador');
    Route::post('testcorreos', [CorreoController::class, 'sendcorreo'])->name('sendcorreo')->middleware('can:administrador');

    Route::middleware(['auth', 'can:administrador'])->group(function () {
        Route::get('admin/clientes/{user}/formulario-001', [\App\Http\Controllers\NativeForm001Controller::class, 'review'])
            ->whereNumber('user')->middleware('can:notCliente')->name('admin.form001-native.review');
        Route::get('admin/support-ticket-test', [SupportTicketController::class, 'adminTestCreate'])
            ->name('admin.support-ticket-test.create');
        Route::post('admin/support-ticket-test', [SupportTicketController::class, 'adminTestStore'])
            ->name('admin.support-ticket-test.store');
    });


    Route::post('getinfo', [ClienteController::class, 'procesargetinfo'])->name('procesargetinfo')
            ->middleware('can:cliente');

    Route::get('checkRegAlzada', [ClienteController::class, 'checkRegAlzada'])->name('checkRegAlzada');

    Route::post('gotopayfases', [ClienteController::class, 'gotopayfases'])->name('gotopayfases')
            ->middleware('can:cliente');

    Route::post('pay', [ClienteController::class, 'procesarpay'])->name('procesarpay')
            ->middleware('can:cliente');
    Route::post('payfases', [ClienteController::class, 'procesarpayfases'])->name('procesarpayfases')
            ->middleware('can:cliente');

    Route::post('/procesarpaypalfases', [ClienteController::class, 'procesarpaypalfases'])->name('procesarpaypalfases');

    Route::post('/procesarpaypal', [ClienteController::class, 'procesarPaypal'])->name('procesarpaypal');

    // 1. Ruta GET para mostrar el formulario (C, R)
    Route::get('/whatsapp/url', [WhatsappBotURLController::class, 'index'])->name('whatsapp.url.form')->middleware('can:administrador');

    Route::resource('/whatsapp/numbers', ReportPhoneNumbersController::class)
        ->middleware('can:administrador')
        ->names('whatsapp.numbers') // Define el prefijo de nombre de ruta
        ->except(['create', 'show', 'edit']);

    // 2. Ruta POST para manejar el envío y la lógica de upsert (C, U)
    Route::post('/whatsapp/url', [WhatsappBotURLController::class, 'storeOrUpdate'])->name('whatsapp.url.store')->middleware('can:administrador');

    Route::get('/revisarcupon', [ClienteController::class, 'revisarcupon'])->name('revisarcupon')
            ->middleware('can:cliente');

    Route::post('/procesar-pago-stripe', [ClienteController::class, 'procesarPagoStripe'])->name('procesar-pago-stripe');

    // Grupo de rutas para realizar pruebas
    Route::group(['middleware' => ['auth'], 'as' => 'test.'], function(){
        // Pruebas con Flex de Tailwind
        Route::get('flex', function (){
            return view('pruebas.flex');
        })->name('flex')->middleware('can:administrador');

        // Pruebas MVC Agcliente
        Route::get('agclientesp', function (){
            $agclientes = App\Models\Agcliente::all();
            return view('pruebas.agclientes', compact('agclientes'));
        })->name('agclientesp')->middleware('can:administrador');

        // Pruebas con ventanas modal
        Route::get('vmodal', function (){
            return view('pruebas.vmodal');
        })->name('vmodal')->middleware('can:administrador');

        // Generar enlaces para registrar clientes
        Route::get('registro', [App\Http\Controllers\GetController::class, 'registro'])->name('registro')->middleware('can:administrador');

        // Capturar parámetros get
        Route::get('capturar_parametros_get', [App\Http\Controllers\GetController::class, 'capturar_parametros_get'])->name('capturar_parametros_get')->middleware('can:administrador');
    });


    // Browser maintenance requires an administrator session and CSRF-protected POST.
    // APP_KEY rotation is intentionally available only through the CLI.
    Route::middleware(['can:administrador', 'throttle:6,1,web-maintenance'])->group(function () {
        Route::post('storage-link', function () {
            Artisan::call('storage:link');
        });
        Route::post('config-cache', function () {
            Artisan::call('config:cache');
        });
        Route::post('cache-clear', function () {
            Artisan::call('cache:clear');
        });
        Route::post('route-clear', function () {
            Artisan::call('route:clear');
        });
        Route::post('config-clear', function () {
            Artisan::call('config:clear');
        });
        Route::post('view-clear', function () {
            Artisan::call('view:clear');
        });
        Route::post('/admin/process-queue', function () {
            Artisan::call('queue:work', ['--stop-when-empty' => true, '--max-time' => 60, '--tries' => 3]);

            return back()->with('success', 'Jobs procesados');
        });
        Route::post('/deploy', [DeployController::class, 'deploy'])->name('deploy.run');
        Route::post('/hubspot/sync-client-owners', function () {
            Artisan::call('hubspot:sync-client-owners', ['--match' => 'hs_id']);

            return response()->json(['status' => 'ok', 'output' => Artisan::output()]);
        })->name('hubspot.sync-client-owners');
    });

    // Rutas para administradores
    Route::prefix('admin/requests')->middleware(['can:notCliente', 'can:administrar.documentos'])->group(function () {
        Route::post('/{user}', [DocumentRequestController::class, 'store'])->name('admin.requests.store');
        // routes/web.php o routes/api.php
        Route::put('/{documentRequest}', [DocumentRequestController::class, 'update'])->name('admin.requests.update');
        Route::delete('/{request}', [DocumentRequestController::class, 'destroy'])->name('admin.requests.destroy');
        Route::post('/{documentRequest}/approve', [DocumentRequestController::class, 'approve'])
             ->name('admin.requests.approve');              // →

        Route::post('/{documentRequest}/reject', [DocumentRequestController::class, 'reject'])
             ->name('admin.requests.reject');               // →
    });

    // Rutas para clientes
    Route::prefix('client/requests')->group(function () {
        Route::post('/{documentRequest}/upload', [DocumentRequestController::class, 'upload'])->name('upload');
        Route::post('/{requestModel}/no-doc', [DocumentRequestController::class, 'noDocument'])->name('no_doc');
    });


    Route::middleware(['auth', 'can:administrador'])->group(function () {
        Route::get('/integraciones/trello/oauth/iniciar', [\App\Http\Controllers\TrelloOAuthController::class, 'start'])
            ->name('trello.oauth.start');
        Route::get('/integraciones/trello/oauth/callback', [\App\Http\Controllers\TrelloOAuthController::class, 'callback'])
            ->name('trello.oauth.callback');
        Route::get('/informes/actividad/trello', [\App\Http\Controllers\ManualTrelloActivityReportController::class, 'create'])
            ->name('systems-activity.manual-trello.index');
        Route::post('/informes/actividad/trello', [\App\Http\Controllers\ManualTrelloActivityReportController::class, 'generate'])
            ->name('systems-activity.manual-trello.generate');
        Route::get('/actualizaciones', [DeploymentHistoryController::class, 'history'])
            ->name('deployment-histories.index');
        Route::get('/actualizaciones/{deploymentHistory}', [DeploymentHistoryController::class, 'show'])
            ->name('deployment-histories.show');
    });
});
