<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Title
    |--------------------------------------------------------------------------
    |
    | Here you can change the default title of your admin panel.
    |
    | For detailed instructions you can look the title section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/6.-Basic-Configuration
    |
    */

    'title' => '',
    'title_prefix' => '',
    'title_postfix' => '| Sefar Universal',

    /*
    |--------------------------------------------------------------------------
    | Favicon
    |--------------------------------------------------------------------------
    |
    | Here you can activate the favicon.
    |
    | For detailed instructions you can look the favicon section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/6.-Basic-Configuration
    |
    */

    'use_ico_only' => false,
    'use_full_favicon' => false,

    /*
    |--------------------------------------------------------------------------
    | Logo
    |--------------------------------------------------------------------------
    |
    | Here you can change the logo of your admin panel.
    |
    | For detailed instructions you can look the logo section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/6.-Basic-Configuration
    |
    */

    'logo' => '<b>App Sefar - COS</b>',
    'logo_img' => 'vendor/adminlte/dist/img/LogoSefar.png',
    'logo_img_class' => 'brand-image img-circle elevation-3',
    'logo_img_xl' => null,
    'logo_img_xl_class' => 'brand-image-xs',
    'logo_img_alt' => 'Sefar Universal',

    /*
    |--------------------------------------------------------------------------
    | User Menu
    |--------------------------------------------------------------------------
    |
    | Here you can activate and change the user menu.
    |
    | For detailed instructions you can look the user menu section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/6.-Basic-Configuration
    |
    */

    'usermenu_enabled' => true,
    'usermenu_header' => true,
    /* 'usermenu_header_class' => 'bg-info', */
    'usermenu_header_class' => 'cbgSefar',
    'usermenu_image' => false,
    'usermenu_desc' => true,
    'usermenu_profile_url' => true,

    /*
    |--------------------------------------------------------------------------
    | Layout
    |--------------------------------------------------------------------------
    |
    | Here we change the layout of your admin panel.
    |
    | For detailed instructions you can look the layout section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/7.-Layout-and-Styling-Configuration
    |
    */

    'layout_topnav' => null,
    'layout_boxed' => null,
    'layout_fixed_sidebar' => true,
    'layout_fixed_navbar' => true,
    'layout_fixed_footer' => null,

    /*
    |--------------------------------------------------------------------------
    | Authentication Views Classes
    |--------------------------------------------------------------------------
    |
    | Here you can change the look and behavior of the authentication views.
    |
    | For detailed instructions you can look the auth classes section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/7.-Layout-and-Styling-Configuration
    |
    */

    'classes_auth_card' => 'card-outline card-primary',
    'classes_auth_header' => '',
    'classes_auth_body' => '',
    'classes_auth_footer' => '',
    'classes_auth_icon' => '',
    'classes_auth_btn' => 'btn-flat btn-primary',

    /*
    |--------------------------------------------------------------------------
    | Admin Panel Classes
    |--------------------------------------------------------------------------
    |
    | Here you can change the look and behavior of the admin panel.
    |
    | For detailed instructions you can look the admin panel classes here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/7.-Layout-and-Styling-Configuration
    |
    */

    'classes_body' => '',
    'classes_brand' => 'cbgSefar sefar-brand',
    'classes_brand_text' => 'ct_blanco',
    'classes_content_wrapper' => '',
    'classes_content_header' => '',
    'classes_content' => '',
    'classes_sidebar' => 'sidebar-dark-primary elevation-4 sefar-sidebar',
    'classes_sidebar_nav' => 'sefar-sidebar-nav',
    'classes_topnav' => 'navbar-dark sefar-topbar',
    'classes_topnav_nav' => 'navbar-expand',
    'classes_topnav_container' => 'container',

    /*
    |--------------------------------------------------------------------------
    | Sidebar
    |--------------------------------------------------------------------------
    |
    | Here we can modify the sidebar of the admin panel.
    |
    | For detailed instructions you can look the sidebar section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/7.-Layout-and-Styling-Configuration
    |
    */

    'sidebar_mini' => 'lg',
    'sidebar_collapse' => false,
    'sidebar_collapse_auto_size' => false,
    'sidebar_collapse_remember' => false,
    'sidebar_collapse_remember_no_transition' => true,
    'sidebar_scrollbar_theme' => 'os-theme-light',
    'sidebar_scrollbar_auto_hide' => 'l',
    'sidebar_nav_accordion' => true,
    'sidebar_nav_animation_speed' => 300,

    /*
    |--------------------------------------------------------------------------
    | Control Sidebar (Right Sidebar)
    |--------------------------------------------------------------------------
    |
    | Here we can modify the right sidebar aka control sidebar of the admin panel.
    |
    | For detailed instructions you can look the right sidebar section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/7.-Layout-and-Styling-Configuration
    |
    */

    'right_sidebar' => false,
    'right_sidebar_icon' => 'fas fa-bars',
    'right_sidebar_theme' => 'dark',
    'right_sidebar_slide' => true,
    'right_sidebar_push' => true,
    'right_sidebar_scrollbar_theme' => 'os-theme-light',
    'right_sidebar_scrollbar_auto_hide' => 'l',

    /*
    |--------------------------------------------------------------------------
    | URLs
    |--------------------------------------------------------------------------
    |
    | Here we can modify the url settings of the admin panel.
    |
    | For detailed instructions you can look the urls section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/6.-Basic-Configuration
    |
    */

    'use_route_url' => false,
    'dashboard_url' => '/',
    'logout_url' => 'logout',
    'login_url' => 'login',
    'register_url' => 'register',
    'password_reset_url' => 'reset-password',
    'password_email_url' => '' /* 'password/email' */,
    'profile_url' => false,

    /*
    |--------------------------------------------------------------------------
    | Laravel Mix
    |--------------------------------------------------------------------------
    |
    | Here we can enable the Laravel Mix option for the admin panel.
    |
    | For detailed instructions you can look the laravel mix section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/9.-Other-Configuration
    |
    */

    // La aplicación registra esta ruta con auth en routes/web.php.
    'disable_darkmode_routes' => true,
    'enabled_laravel_mix' => false,
    'laravel_mix_css_path' => 'css/app.css',
    'laravel_mix_js_path' => 'js/app.js',

    /*
    |--------------------------------------------------------------------------
    | Menu Items
    |--------------------------------------------------------------------------
    |
    | Here we can modify the sidebar/top navigation of the admin panel.
    |
    | For detailed instructions you can look here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/8.-Menu-Configuration
    |
    */

    'menu' => [
        ['type' => 'darkmode-widget', 'topnav_right' => true],
        ['type' => 'sidebar-menu-search', 'text' => 'Buscar en el menú...'],
        ['text'=>'Comunicaciones','icon'=>'fas fa-fw fa-comments','route'=>'communications.index','can'=>'communications.use'],
        [
            'key' => 'clients',
            'id' => 'menu-clients',
            'text' => 'Contactos y representados',
            'icon' => 'fas fa-fw fa-users',
            'submenu' => [
                ['text' => 'Contactos y expedientes', 'icon' => 'fa-fw fas fa-users-cog', 'icon_color' => 'white', 'url' => 'users', 'can' => 'menu.clients', 'data' => ['search' => 'usuarios representados representados cos']],
                ['text' => 'Exportar representados', 'icon' => 'fa-fw fas fa-file-export', 'icon_color' => 'white', 'route' => 'admin.client-exports.index', 'can' => 'clients.export'],
                ['text' => 'Bloqueos de representados', 'icon' => 'fa-fw fas fa-user-lock', 'route' => 'admin.client-restrictions.index', 'can' => 'clients.blocks.review'],
                ['text' => 'Alertas', 'icon' => 'fa-fw fa fa-exclamation-triangle', 'icon_color' => 'white', 'can' => 'alertasapp.index', 'url' => 'alerts'],
            ],
        ],
        [
            'key' => 'crm',
            'id' => 'menu-crm',
            'text' => 'CRM',
            'icon' => 'fas fa-fw fa-address-book',
            'submenu' => [
                ['text' => 'Leads CRM', 'icon' => 'fa-fw fas fa-user-plus', 'icon_color' => 'white', 'route' => 'crm.leads.index', 'can' => 'administrador', 'data' => ['search' => 'crm leads prospectos contactos']],
                ['text' => 'Actividades CRM', 'icon' => 'fa-fw fas fa-history', 'icon_color' => 'white', 'route' => 'crm.activities.index', 'can' => 'administrador', 'data' => ['search' => 'crm actividades llamadas correos whatsapp reuniones']],
                [
                    'text' => 'Material de apoyo para ventas',
                    'icon' => 'fas fa-fw fa-book-open',
                    'can' => ['docs.view', 'docs.upload'],
                    'submenu' => [
                        ['text' => 'Consultar biblioteca', 'route' => 'docs.index', 'icon' => 'fas fa-fw fa-book', 'can' => 'docs.view'],
                        ['text' => 'Administrar material', 'route' => 'docs.admin', 'icon' => 'fas fa-fw fa-file-upload', 'can' => 'docs.upload'],
                    ],
                ],
                [
                    'text' => 'Email marketing',
                    'icon' => 'fa-fw fas fa-paper-plane',
                    'icon_color' => 'white',
                    'can' => 'administrador',
                    'submenu' => [
                        ['text' => 'Panel de campañas', 'route' => 'marketing.dashboard', 'icon' => 'fas fa-fw fa-chart-line'],
                        ['text' => 'Nueva campaña', 'route' => 'marketing.campaigns.create', 'icon' => 'fas fa-fw fa-plus'],
                        ['text' => 'Listas y segmentos', 'route' => 'marketing.lists.index', 'icon' => 'fas fa-fw fa-users'],
                        ['text' => 'Plantillas de campañas', 'route' => 'marketing.templates.index', 'icon' => 'fas fa-fw fa-palette'],
                        ['text' => 'Correos por estatus del COS', 'route' => 'cos-notifications.templates.index', 'icon' => 'fas fa-fw fa-envelope-open-text'],
                        ['text' => 'Historial de avisos del COS', 'route' => 'cos-notifications.history', 'icon' => 'fas fa-fw fa-history'],
                        ['text' => 'Diseño de correos de la App', 'route' => 'admin.email-branding.edit', 'icon' => 'fas fa-fw fa-paint-brush'],
                        ['text' => 'Configurar Amazon SES', 'route' => 'marketing.setup', 'icon' => 'fas fa-fw fa-cog'],
                    ],
                ],
                ['text' => 'Ventas pendientes', 'icon' => 'fa-fw fas fa-list', 'icon_color' => 'white', 'url' => 'crud/lists', 'can' => 'notCliente'],
                [
                    'text' => 'Presupuestos',
                    'icon' => 'fa-fw fas fa-file-invoice-dollar',
                    'icon_color' => 'white',
                    'can' => 'administrador',
                    'submenu' => [
                        ['text' => 'Seguimiento de presupuestos', 'icon' => 'fa-fw fas fa-chart-line', 'icon_color' => 'white', 'route' => 'crm.quotes.dashboard', 'can' => 'administrador', 'data' => ['search' => 'crm presupuestos seguimiento dashboard pagos recordatorios']],
                        ['text' => 'Presupuestos CRM', 'icon' => 'fa-fw fas fa-file-invoice-dollar', 'icon_color' => 'white', 'route' => 'crm.quotes.index', 'can' => 'administrador', 'data' => ['search' => 'crm presupuestos cotizaciones propuestas']],
                        ['text' => 'Envíos de presupuestos', 'icon' => 'fa-fw fas fa-mail-bulk', 'icon_color' => 'white', 'route' => 'crm.quote-batches.index', 'can' => 'administrador'],
                    ],
                ],
                [
                    'text' => 'Propuestas y estrategia',
                    'icon' => 'fa-fw fas fa-lightbulb',
                    'icon_color' => 'white',
                    'url' => 'strategic-suggestions',
                    'can' => ['administrador', 'coordventas'],
                ],
                ['text' => 'Referidos', 'icon' => 'fa-fw fas fa-handshake', 'icon_color' => 'white', 'can' => 'administrador', 'url' => 'admin/referral-codes'],
            ],
        ],
        [
            'key' => 'work',
            'id' => 'menu-work',
            'text' => 'Trabajo interno',
            'icon' => 'fas fa-fw fa-briefcase',
            'submenu' => [
                ['text' => 'Organigrama e indicadores', 'route' => 'organization.index', 'icon' => 'fas fa-fw fa-sitemap', 'can' => 'administrador'],
                ['text' => 'Tableros Kanban', 'url' => 'tableros', 'icon' => 'fas fa-fw fa-columns', 'can' => 'tasks.view'],
                [
                    'text' => 'Tareas',
                    'icon' => 'fas fa-fw fa-tasks',
                    'can' => 'tasks.view',
                    'submenu' => [
                        ['text' => 'Mis tareas', 'url' => 'tasks', 'icon' => 'fas fa-fw fa-clipboard-list', 'can' => 'tasks.view'],
                        ['text' => 'Administrar tareas', 'url' => 'tasks/admin', 'icon' => 'fas fa-fw fa-cogs', 'can' => 'administrador'],
                        ['text' => 'Automatizaciones', 'route' => 'automations.index', 'icon' => 'fas fa-fw fa-bolt', 'can' => 'administrador'],
                        ['text'=>'Formularios y CTAs','route'=>'crm.capture.index','icon'=>'fas fa-fw fa-mouse-pointer','can'=>'administrador'],
                        ['text' => 'Fuentes webhook', 'route' => 'admin.automation-webhooks.index', 'icon' => 'fas fa-fw fa-plug', 'can' => 'administrador'],
                        ['text' => 'Mapa de unificación', 'route' => 'unification-map.index', 'icon' => 'fas fa-fw fa-project-diagram', 'can' => 'administrador'],
                        ['text' => 'Resumen de tareas', 'url' => 'tasks/admin/summary', 'icon' => 'fas fa-fw fa-chart-bar', 'can' => 'administrador'],
                        ['text' => 'Reportes de tareas', 'url' => 'tasks/admin/reports', 'icon' => 'fas fa-fw fa-file-excel', 'can' => 'administrador'],
                    ],
                ],
            ],
        ],
        [
            'key' => 'agenda',
            'id' => 'menu-agenda',
            'text' => 'Agenda y consultas',
            'icon' => 'fas fa-fw fa-calendar-alt',
            'submenu' => [
                ['text' => 'Calendario de Kalendia', 'route' => 'admin.kalendia.appointments', 'icon' => 'fa-fw fas fa-calendar-alt', 'can' => 'kalendia.manage'],
                ['text' => 'Consultas y precios', 'route' => 'admin.kalendia.offers', 'icon' => 'fa-fw fas fa-tags', 'can' => 'kalendia.manage', 'data' => ['search' => 'kalendia consultas precios']],
                ['text' => 'Administrar Kalendia', 'url' => 'admin/plataformas/kalendia/main', 'icon' => 'fas fa-fw fa-calendar-check', 'can' => 'kalendia.manage', 'data' => ['search' => 'kalendia representados servicios profesionales webhooks']],
                ['text' => 'Calendarios anteriores', 'icon' => 'fa-fw fas fa-calendar-alt', 'icon_color' => 'white', 'can' => 'administrador', 'url' => 'admin/consultation-calendars'],
            ],
        ],
        [
            'key' => 'finance',
            'id' => 'menu-finance',
            'text' => 'Finanzas',
            'icon' => 'fas fa-fw fa-file-invoice-dollar',
            'submenu' => [
                ['text' => 'Cartera y certificados', 'icon' => 'fa-fw fas fa-file-invoice-dollar', 'url' => 'cos/cartera', 'can' => 'crud.users.index'],
                ['text' => 'Revisión de pagos', 'icon' => 'fa-fw fas fa-receipt', 'route' => 'crud.finance.payment-reviews', 'target' => '_blank', 'can' => 'crud.users.index'],
                ['text' => 'Conciliar pagos rápidos', 'icon' => 'fa-fw fas fa-link', 'route' => 'quick-payments.admin.index', 'can' => 'admin.payments', 'data' => ['search' => 'pagos rápidos conciliar presupuestos stripe']],
                ['text' => 'Facturas', 'icon' => 'fa-fw fas fa-file-invoice-dollar', 'icon_color' => 'white', 'url' => 'invoices', 'can' => 'administrador'],
                ['text' => 'Comprobantes', 'icon' => 'fa-fw fas fa-file-invoice', 'icon_color' => 'white', 'url' => 'comprobantes', 'can' => 'menu.payment-receipts'],
                [
                    'key' => 'stripe',
                    'id' => 'menu-stripe',
                    'text' => 'Stripe',
                    'icon' => 'fas fa-fw fa-credit-card',
                    'route' => 'admin.stripe.workspace',
                    'can' => 'stripe.manage',
                    'data' => ['search' => 'stripe pagos auditoria fallos reembolsos contracargos españa'],
                ],
                ['text' => 'Verificar pagos', 'icon' => 'fab fa-fw fa-cc-stripe', 'url' => 'stripeverify', 'can' => 'menu.stripe-legacy-only'],
                ['text' => 'Historial de pagos', 'icon' => 'fab fa-fw fa-cc-stripe', 'url' => 'listLatestStripeData', 'can' => 'menu.stripe-legacy-only'],
                ['text' => 'PayPal España · Histórico', 'route' => 'admin.paypal.history', 'icon' => 'fab fa-fw fa-paypal', 'can' => 'paypal.history'],
            ],
        ],
        [
            'key' => 'services',
            'id' => 'menu-services',
            'text' => 'Servicios y difusión',
            'icon' => 'fas fa-fw fa-store',
            'submenu' => [
                ['text' => 'Catálogo de servicios', 'icon' => 'fa-fw fa fa-server', 'icon_color' => 'white', 'can' => 'crud.servicios.index', 'url' => 'servicios'],
                [
                    'text' => 'Cupones',
                    'icon' => 'fa-fw fa fa-gift',
                    'icon_color' => 'white',
                    'can' => 'crud.coupons.index',
                    'submenu' => [
                        ['text' => 'Cupones Generales', 'icon' => 'fa-fw fas fa-tags', 'icon_color' => 'white', 'url' => 'generalcoupons', 'can' => 'generalcoupons.index'],
                        ['text' => 'Solicitudes de Cupones', 'icon' => 'fa-fw fas fa-inbox', 'icon_color' => 'white', 'url' => 'solicitudcupones', 'can' => 'crud.solicitudcupones.index'],
                        ['text' => 'Cupones Generados', 'icon' => 'fa-fw fas fa-ticket-alt', 'icon_color' => 'white', 'url' => 'coupons', 'can' => 'crud.coupons.index'],
                    ],
                ],
                ['text' => 'Banca Online 2026', 'icon' => 'fa-fw fas fa-university', 'icon_color' => 'white', 'can' => 'administrador', 'url' => 'admin/banca-online-2026'],
                ['text' => 'Noticias', 'icon' => 'fa-fw fas fa-newspaper', 'icon_color' => 'white', 'url' => 'news/admin', 'can' => 'news.admin'],
            ],
        ],
        [
            'key' => 'genealogy-documents',
            'id' => 'menu-genealogy-documents',
            'text' => 'Genealogía y documentos',
            'icon' => 'fas fa-fw fa-folder-open',
            'submenu' => [
                [
                    'text' => 'Expedientes y familias',
                    'icon' => 'fa-fw fab fa-pagelines',
                    'icon_color' => 'white',
                    'can' => ['genealogista', 'produccion'],
                    'submenu' => [
                        ['text' => 'Representados y ancestros', 'icon' => 'fa-fw fas fa-user-plus', 'icon_color' => 'white', 'route' => 'crud.agclientes.index', 'can' => 'crud.agclientes.index'],
                        ['text' => 'Representados y familiares', 'icon' => 'fa-fw fas fa-user-shield', 'icon_color' => 'white', 'route' => 'crud.families.index', 'can' => 'crud.families.index'],
                        ['text' => 'Grupos familiares', 'icon' => 'fa-fw fas fa-people-arrows', 'icon_color' => 'white', 'route' => 'family-groups.index', 'can' => 'genealogista'],
                        ['text' => 'Archivos de expedientes', 'icon' => 'fa-fw fas fa-passport', 'icon_color' => 'white', 'route' => 'crud.files.index', 'can' => 'crud.files.index'],
                    ],
                ],
                ['text' => 'Importar y exportar GEDCOM', 'icon' => 'fa-fw fas fa-file-import', 'icon_color' => 'white', 'route' => 'gedcomexport', 'can' => ['administrador']],
                ['text' => 'Registros Onidex', 'icon' => 'fa-fw fas fa-id-card', 'icon_color' => 'white', 'route' => 'consultas.onidex.index', 'can' => 'consultas.onidex.index'],
                ['text' => 'Documentos de consulta', 'icon' => 'fa-fw fas fa-file', 'icon_color' => 'white', 'url' => 'docs', 'can' => 'verdocs.index'],
                [
                    'text' => 'Archivo documental',
                    'icon' => 'fa-fw fas fa-file-import',
                    'icon_color' => 'white',
                    'can' => 'documentalista',
                    'submenu' => [
                        ['text' => 'Libros', 'icon' => 'fa-fw fas fa-book-reader', 'icon_color' => 'white', 'route' => 'crud.books.index', 'can' => 'crud.books.index'],
                        ['text' => 'Misceláneos', 'icon' => 'fa-fw fas fa-file-alt', 'icon_color' => 'white', 'route' => 'crud.miscelaneos.index', 'can' => 'crud.miscelaneos.index'],
                    ],
                ],
            ],
        ],
        [
            'key' => 'integrations',
            'id' => 'menu-integrations',
            'text' => 'Integraciones',
            'icon' => 'fas fa-fw fa-plug',
            'submenu' => [
                ['text' => 'Copias de plataformas', 'route' => 'admin.platforms.imports.index', 'icon' => 'fas fa-fw fa-database', 'can' => 'platforms.manage'],
                ['text' => 'Sincronización CRM', 'route' => 'admin.integrations.crm-sync', 'icon' => 'fas fa-sync-alt', 'can' => 'integrations.manage'],
                ['text' => 'Correo de la app', 'route' => 'admin.integrations.app-mail.index', 'icon' => 'fas fa-fw fa-envelope', 'can' => 'integrations.manage', 'data' => ['search' => 'correo smtp amazon ses entrega spam']],
                [
                    'text' => 'Teamleader',
                    'icon' => 'fa-fw fas fa-database',
                    'icon_color' => 'white',
                    'can' => ['tl.view', 'administrador'],
                    'submenu' => [
                        ['text' => 'Procesos de sincronización', 'icon' => 'fa-fw fas fa-tasks', 'icon_color' => 'white', 'url' => 'teamleader/jobs', 'can' => 'administrador'],
                        ['text' => 'Contactos', 'icon' => 'fa-fw fas fa-users', 'icon_color' => 'white', 'url' => 'teamleader/contacts', 'can' => 'tl.view'],
                        ['text' => 'Proyectos', 'icon' => 'fa-fw fas fa-project-diagram', 'icon_color' => 'white', 'url' => 'teamleader/projects', 'can' => 'tl.view'],
                        ['text' => 'Archivos', 'icon' => 'fa-fw fas fa-paperclip', 'icon_color' => 'white', 'url' => 'teamleader/documents', 'can' => 'tl.view'],
                        ['text' => 'Facturas', 'icon' => 'fa-fw fas fa-file-invoice', 'icon_color' => 'white', 'url' => 'teamleader/invoices', 'can' => 'tl.view'],
                    ],
                ],
                ['text' => 'Responsables de HubSpot', 'icon' => 'fa-fw fas fa-id-badge', 'icon_color' => 'white', 'url' => 'hubspot-owners', 'can' => 'administrador'],
                [
                    'text' => 'Monday',
                    'icon' => 'fa-fw fas fa-calendar-check',
                    'icon_color' => 'white',
                    'can' => 'administrador',
                    'submenu' => [
                        ['text' => 'Tableros', 'icon' => 'fa-fw fas fa-table', 'icon_color' => 'white', 'route' => 'admin.monday.index', 'can' => 'crud.mondayreportes.index'],
                        [
                            'text' => 'Actividad y sincronización',
                            'icon' => 'fa-fw fas fa-exchange-alt',
                            'icon_color' => 'white',
                            'route' => 'admin.monday.activity',
                            'can' => 'crud.mondayreportes.index',
                        ],
                        ['text' => 'Reportes', 'icon' => 'fa-fw fas fa-chart-pie', 'icon_color' => 'white', 'route' => 'mondayreportes', 'can' => 'crud.mondayreportes.index'],
                        ['text' => 'Registrar en Monday', 'icon' => 'fa-fw fas fa-calendar-check', 'icon_color' => 'white', 'url' => 'mondayregistrar', 'can' => 'crud.mondayreportes.index'],
                    ],
                ],
                [
                    'key' => 'api',
                    'id' => 'menu-api',
                    'text' => 'Conexiones y API',
                    'icon' => 'fas fa-fw fa-key',
                    'submenu' => [
                        [
                            'text' => 'Tokens de acceso API',
                            'icon' => 'fa-fw fas fa-key',
                            'icon_color' => 'white',
                            'route' => 'admin.integrations.api-tokens.index',
                            'can' => 'integrations.manage',
                        ],
                        ['text' => 'Mensajes BrightBean', 'icon' => 'fa-fw fas fa-comments', 'route' => 'admin.integrations.brightbean.index', 'can' => 'integrations.manage'],
                        ['text' => 'MCP privado', 'icon' => 'fa-fw fas fa-shield-alt', 'icon_color' => 'white', 'route' => 'admin.integrations.mcp.index', 'can' => 'integrations.manage'],
                        [
                            'text' => 'Auditoría de API',
                            'icon' => 'fa-fw fas fa-clipboard-list',
                            'icon_color' => 'white',
                            'route' => 'admin.integrations.audit.index',
                            'can' => 'integrations.manage',
                            'data' => ['search' => 'auditoria mcp api integraciones'],
                        ],
                    ],
                ],
            ],
        ],
        [
            'key' => 'settings',
            'id' => 'menu-settings',
            'text' => 'Configuración',
            'icon' => 'fas fa-fw fa-sliders-h',
            'submenu' => [
                ['text' => 'Organizar menú', 'route' => 'admin.navigation.index', 'icon' => 'fas fa-fw fa-sort', 'can' => 'administrador'],
                [
                    'key' => 'access',
                    'id' => 'menu-access',
                    'text' => 'Usuarios y permisos',
                    'icon' => 'fas fa-fw fa-users-cog',
                    'submenu' => [
                        ['text' => 'Usuarios internos', 'icon' => 'fa-fw fas fa-user-tie', 'icon_color' => 'white', 'route' => 'crm.internal-users.index', 'can' => 'superadmin', 'data' => ['search' => 'usuarios internos personal equipo colaboradores']],
                        ['text' => 'Superadmins', 'icon' => 'fa-fw fas fa-user-shield', 'route' => 'admin.superadmins.index', 'can' => 'superadmin'],
                        ['text' => 'Roles', 'icon' => 'fa-fw fas fa-user-tag', 'icon_color' => 'white', 'url' => 'roles', 'can' => 'crud.roles.index'],
                        ['text' => 'Permisos', 'icon' => 'fa-fw fas fa-universal-access', 'icon_color' => 'white', 'url' => 'permissions', 'can' => 'crud.permissions.index'],
                        ['text' => 'Auditoría de accesos', 'icon' => 'fa-fw fas fa-chart-line', 'icon_color' => 'white', 'url' => 'request-audits', 'can' => 'administrador'],
                        ['text' => 'Registros y seguridad', 'icon' => 'fa-fw fas fa-shield-alt', 'route' => 'registration-security.index', 'can' => 'registration-security.manage', 'data' => ['search' => 'ip origen registros ataques captcha turnstile bloqueo throttle']],
                    ],
                ],
                [
                    'key' => 'ai',
                    'id' => 'menu-ai',
                    'text' => 'Inteligencia artificial',
                    'icon' => 'fas fa-fw fa-brain',
                    'submenu' => [
                        ['text' => 'Modelos de IA', 'icon' => 'fa-fw fas fa-brain', 'icon_color' => 'white', 'route' => 'admin.integrations.ai-models.index', 'can' => 'integrations.manage', 'data' => ['search' => 'openrouter modelos ia']],
                        ['text' => 'Asistentes IA por rol', 'icon' => 'fa-fw fas fa-robot', 'icon_color' => 'white', 'route' => 'admin.role-ai-assistants.index', 'can' => 'administrador'],
                        ['text' => 'Prompt Treena', 'icon' => 'fa-fw fas fa-comment', 'icon_color' => 'white', 'url' => 'prompttreena', 'can' => 'administrador'],
                    ],
                ],
                [
                    'text' => 'Configuración del COS',
                    'icon' => 'fa-fw fas fa-cogs',
                    'icon_color' => 'white',
                    'can' => 'admin.payments',
                    'submenu' => [
                        ['text' => 'Banner del COS', 'icon' => 'fa-fw fas fa-image', 'route' => 'admin.cos-banner.edit', 'can' => 'administrador'],
                        ['text' => 'Visitas a COS', 'icon' => 'fa-fw fas fa-chart-line', 'icon_color' => 'white', 'url' => 'cosvisitas', 'can' => 'cosvisitas.index'],
                        ['text' => 'Textos del COS', 'icon' => 'fa-fw fas fa-edit', 'icon_color' => 'white', 'url' => 'admin/procesos', 'can' => 'cosvisitas.index'],
                    ],
                ],
                [
                    'text' => 'Informes y estadísticas',
                    'icon' => 'fa-fw fa fa-file',
                    'icon_color' => 'white',
                    'can' => 'menu.reports',
                    'submenu' => [
                        ['text' => 'Reportes y dashboards', 'icon' => 'fa-fw fas fa-chart-bar', 'icon_color' => 'white', 'route' => 'analytics.index', 'can' => 'reports.build'],
                        ['text' => 'Panel Estadístico', 'icon' => 'fa-fw fa fa-chart-line', 'icon_color' => 'white', 'url' => 'reportes/dashboard', 'can' => 'reportes.index'],
                        ['text' => 'Reportes Diarios', 'icon' => 'fa-fw fa fa-file', 'icon_color' => 'white', 'url' => 'diarioindex', 'can' => 'reportes.index'],
                        ['text' => 'Reportes Semanales', 'icon' => 'fa-fw fa fa-file', 'icon_color' => 'white', 'url' => 'semanalindex', 'can' => 'administrador'],
                        ['text' => 'Reportes Mensuales', 'icon' => 'fa-fw fa fa-file', 'icon_color' => 'white', 'url' => 'mensualindex', 'can' => 'administrador'],
                        ['text' => 'Reportes Anuales', 'icon' => 'fa-fw fa fa-file', 'icon_color' => 'white', 'url' => 'anualindex', 'can' => 'administrador'],
                    ],
                ],
                [
                    'text' => 'Catálogos generales',
                    'icon' => 'fa-fw fas fa-table',
                    'icon_color' => 'white',
                    'can' => 'administrador',
                    'submenu' => [
                        ['text' => 'Países', 'icon' => 'fa-fw fas fa-flag', 'icon_color' => 'white', 'route' => 'crud.countries.index', 'can' => 'administrador'],
                        ['text' => 'Parentescos', 'icon' => 'fa-fw fab fa-first-order', 'icon_color' => 'white', 'route' => 'crud.parentescos.index', 'can' => 'administrador'],
                        ['text' => 'Lado - Parentesco', 'icon' => 'fa-fw fas fa-fingerprint', 'icon_color' => 'white', 'route' => 'crud.lados.index', 'can' => 'administrador'],
                        ['text' => 'Conexión - Parentesco', 'icon' => 'fa-fw fas fa-sitemap', 'icon_color' => 'white', 'route' => 'crud.connections.index', 'can' => 'administrador'],
                        ['text' => 'Tipos de documentos', 'icon' => 'fa-fw fas fa-file-alt', 'icon_color' => 'white', 'route' => 'crud.t_files.index', 'can' => 'administrador'],
                        ['text' => 'Tipos de formatos', 'icon' => 'fa-fw fas fa-print', 'icon_color' => 'white', 'route' => 'crud.formats.index', 'can' => 'administrador'],
                    ],
                ],
                [
                    'key' => 'maintenance',
                    'id' => 'menu-maintenance',
                    'text' => 'Mantenimiento de la App',
                    'icon' => 'fas fa-fw fa-tools',
                    'submenu' => [
                        ['text' => 'Migrar representados', 'icon' => 'fa-fw fas fa-file-import', 'icon_color' => 'white', 'url' => 'client-import', 'can' => 'administrador'],
                        ['text' => 'Corregir pasaportes', 'icon' => 'fa-fw fas fa-passport', 'icon_color' => 'white', 'url' => 'fixpassport', 'can' => 'administrador'],
                        ['text' => 'Actualizaciones de la app', 'icon' => 'fa-fw fas fa-history', 'icon_color' => 'white', 'route' => 'deployment-histories.index', 'can' => 'administrador'],
                        [
                            'text' => 'Informe unificado de Sistemas',
                            'icon' => 'fa-fw fab fa-trello',
                            'icon_color' => 'white',
                            'route' => 'systems-activity.manual-trello.index',
                            'can' => 'administrador',
                        ],
                    ],
                    'can' => 'administrador',
                ],
                [
                    'text' => 'Pruebas y diagnóstico',
                    'icon' => 'fa-fw fas fa-flask',
                    'icon_color' => 'white',
                    'can' => 'administrador',
                    'submenu' => [
                        ['text' => 'Flex Tailwind', 'icon' => 'fa-fw fab fa-buromobelexperte', 'icon_color' => 'white', 'url' => 'flex', 'can' => 'administrador'],
                        ['text' => 'Pruebas de Correos', 'icon' => 'fa-fw fas fa-envelope', 'icon_color' => 'white', 'url' => 'testcorreos', 'can' => 'administrador'],
                        [
                            'text' => 'Prueba ticket soporte',
                            'icon' => 'fa-fw fas fa-ticket-alt',
                            'icon_color' => 'white',
                            'route' => 'admin.support-ticket-test.create',
                            'can' => 'administrador',
                        ],
                        ['text' => 'MVC Agclientes', 'icon' => 'fa-fw fab fa-intercom', 'icon_color' => 'white', 'url' => 'agclientesp', 'can' => 'administrador'],
                        ['text' => 'Ventana Modal', 'icon' => 'fa-fw fas fa-window-restore', 'icon_color' => 'white', 'url' => 'vmodal', 'can' => 'administrador'],
                        ['text' => 'Enlace para registro', 'icon' => 'fa-fw fas fa-user-circle', 'icon_color' => 'white', 'url' => 'registro', 'can' => 'administrador'],
                    ],
                ],
            ],
        ],
        [
            'text' => 'Menú de opciones',
            'icon' => 'fa-fw fas fa-caret-square-down',
            'icon_color' => 'blue',
            'can' => 'cliente',
            'submenu' => [
                [
                    'text' => 'Estatus de mi expediente',
                    'classes' => 'btn_status_loader',
                    'icon' => 'fa-fw fas fa-exclamation',
                    'icon_color' => 'rgba(255,255,255,0.8)',
                    'url' => '/status',
                    'can' => 'cliente',
                ],
                [
                    'text' => 'Mi árbol genealógico',
                    'classes' => 'btn_tree',
                    'icon' => 'fa-fw fas fa-sitemap',
                    'icon_color' => 'rgba(255,255,255,0.8)',
                    'route' => 'clientes.tree',
                    'can' => 'cliente',
                ],
                [
                    'text' => 'Pago del análisis',
                    'classes' => 'btn_pay',
                    'icon' => 'fa-fw fas fa-money-bill',
                    'icon_color' => 'rgba(255,255,255,0.8)',
                    'route' => 'clientes.pay',
                    'can' => 'pay.services',
                ],
                [
                    'text' => 'Servicios disponibles',
                    'classes' => 'btn_services',
                    'icon' => 'fa-fw fas fa-shopping-cart',
                    'icon_color' => 'rgba(255,255,255,0.8)',
                    'route' => 'service-store.index',
                    'can' => 'cliente',
                ],
                [
                    'text' => 'Pagos pendientes',
                    'classes' => 'btn_pending_payments',
                    'icon' => 'fa-fw fas fa-credit-card',
                    'icon_color' => 'rgba(255,255,255,0.8)',
                    'route' => 'clientes.pagospendientes',
                    'can' => 'cliente',
                ],
                [
                    'text' => 'Completar información',
                    'classes' => 'btn_getinfo',
                    'icon' => 'fa-fw fas fa-user-plus',
                    'icon_color' => 'rgba(255,255,255,0.8)',
                    'route' => 'clientes.getinfo',
                    'can' => 'finish.register',
                ],
                ['text' => 'Mis presupuestos', 'icon' => 'fa-fw fas fa-file-invoice', 'route' => 'quotes.client.index', 'can' => 'cliente'],
                ['text' => 'Agendar reunión inicial', 'route' => 'clientes.meeting', 'icon' => 'fa-fw fas fa-calendar-check', 'can' => 'registration.meeting'],
                ['text' => 'Mis reuniones', 'route' => 'clientes.meetings', 'icon' => 'fa-fw fas fa-calendar-alt', 'can' => 'cliente'],
                ['text' => 'Contratar consulta', 'route' => 'clientes.consultations', 'icon' => 'fa-fw fas fa-comments', 'can' => 'cliente'],
                [
                    'text' => 'Solicitar soporte',
                    'classes' => 'btn_support_ticket',
                    'icon' => 'fa-fw fas fa-ticket-alt',
                    'icon_color' => 'rgba(255,255,255,0.8)',
                    'route' => 'clientes.support-ticket.create',
                    'can' => 'cliente',
                ],
                ['text' => 'Perfil de usuario', 'icon' => 'fa-fw fas fa-user-cog', 'icon_color' => 'rgba(255,255,255,0.8)', 'url' => 'user/profile', 'can' => 'cliente'],
            ],
        ],
        ['text' => 'Finalizar carga', 'icon' => 'fa-fw fas fa-sign-out-alt', 'icon_color' => 'blue', 'route' => 'clientes.salir', 'can' => 'cliente'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Menu Filters
    |--------------------------------------------------------------------------
    |
    | Here we can modify the menu filters of the admin panel.
    |
    | For detailed instructions you can look the menu filters section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/8.-Menu-Configuration
    |
    */

    'filters' => [
        JeroenNoten\LaravelAdminLte\Menu\Filters\GateFilter::class,
        JeroenNoten\LaravelAdminLte\Menu\Filters\HrefFilter::class,
        JeroenNoten\LaravelAdminLte\Menu\Filters\SearchFilter::class,
        JeroenNoten\LaravelAdminLte\Menu\Filters\ActiveFilter::class,
        JeroenNoten\LaravelAdminLte\Menu\Filters\ClassesFilter::class,
        JeroenNoten\LaravelAdminLte\Menu\Filters\LangFilter::class,
        JeroenNoten\LaravelAdminLte\Menu\Filters\DataFilter::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Plugins Initialization
    |--------------------------------------------------------------------------
    |
    | Here we can modify the plugins used inside the admin panel.
    |
    | For detailed instructions you can look the plugins section here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/9.-Other-Configuration
    |
    */

    'plugins' => [
        'Datatables' => [
            'active' => false,
            'files' => [
                [
                    'type' => 'js',
                    'asset' => false,
                    'location' => '//cdn.datatables.net/1.10.19/js/jquery.dataTables.min.js',
                ],
                [
                    'type' => 'js',
                    'asset' => false,
                    'location' => '//cdn.datatables.net/1.10.19/js/dataTables.bootstrap4.min.js',
                ],
                [
                    'type' => 'css',
                    'asset' => false,
                    'location' => '//cdn.datatables.net/1.10.19/css/dataTables.bootstrap4.min.css',
                ],
            ],
        ],
        'Select2' => [
            'active' => false,
            'files' => [
                [
                    'type' => 'js',
                    'asset' => false,
                    'location' => '//cdnjs.cloudflare.com/ajax/libs/select2/4.0.3/js/select2.min.js',
                ],
                [
                    'type' => 'css',
                    'asset' => false,
                    'location' => '//cdnjs.cloudflare.com/ajax/libs/select2/4.0.3/css/select2.css',
                ],
            ],
        ],
        'Chartjs' => [
            'active' => false,
            'files' => [
                [
                    'type' => 'js',
                    'asset' => false,
                    'location' => '//cdnjs.cloudflare.com/ajax/libs/Chart.js/2.7.0/Chart.bundle.min.js',
                ],
            ],
        ],
        'Sweetalert2' => [
            'active' => true,   /* Activamos para todas las vistas de la plantilla Sweetalert2 */
            'files' => [
                [
                    'type' => 'js',
                    'asset' => true,
                    /* 'location' => '//cdn.jsdelivr.net/npm/sweetalert2@8', */
                    'location' => 'vendor/sweetalert2/sweetalert2.all.min.js',
                ],
            ],
        ],
        'Pace' => [
            'active' => false,
            'files' => [
                [
                    'type' => 'css',
                    'asset' => false,
                    'location' => '//cdnjs.cloudflare.com/ajax/libs/pace/1.0.2/themes/blue/pace-theme-center-radar.min.css',
                ],
                [
                    'type' => 'js',
                    'asset' => false,
                    'location' => '//cdnjs.cloudflare.com/ajax/libs/pace/1.0.2/pace.min.js',
                ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Livewire
    |--------------------------------------------------------------------------
    |
    | Here we can enable the Livewire support.
    |
    | For detailed instructions you can look the livewire here:
    | https://github.com/jeroennoten/Laravel-AdminLTE/wiki/9.-Other-Configuration
    */

    'livewire' => false,
];
