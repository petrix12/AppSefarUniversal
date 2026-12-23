<div>
    @if($blockModalOpen)
        <div class="modal-backdrop" wire:click="closeBlockModal"></div>
        <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="block-user-title">
            <div class="modal-content">
                <div style="padding:16px 24px; border-bottom:1px solid #e5e7eb; display:flex; align-items:center; justify-content:space-between;">
                    <h3 id="block-user-title" style="font-size:1.1rem; font-weight:600; color:#111827; margin:0;">
                        <i class="fas fa-user-lock mr-2 text-danger"></i> Bloquear representado
                    </h3>
                    <button type="button" wire:click="closeBlockModal" aria-label="Cerrar" style="background:none; border:0; font-size:1.25rem; color:#6b7280; cursor:pointer;">✕</button>
                </div>

                <form wire:submit="blockUser">
                    <div class="modal-body" style="padding:24px;">
                        <p style="margin-top:0; color:#4b5563;">Indica el motivo por el que se bloqueará a <strong>{{ $blockModalData['name'] ?? 'este representado' }}</strong>. El representado podrá iniciar sesión, pero no entrar a las ventanas de la aplicación.</p>

                        <label for="blockReason" style="display:block; font-weight:600; margin-bottom:6px;">Motivo del bloqueo</label>
                        <select id="blockReason" wire:model.live="blockReason" class="form-control">
                            <option value="">Selecciona un motivo</option>
                            @foreach($clientBlockReasons as $reasonKey => $reasonLabel)
                                <option value="{{ $reasonKey }}">{{ $reasonLabel }}</option>
                            @endforeach
                        </select>
                        @error('blockReason') <div class="text-danger mt-1" role="alert">{{ $message }}</div> @enderror

                        @if($blockReason === 'other')
                            <label for="blockReasonOther" style="display:block; font-weight:600; margin:16px 0 6px;">Explica el motivo</label>
                            <textarea id="blockReasonOther" wire:model="blockReasonOther" rows="4" maxlength="2000" class="form-control" placeholder="Describe por qué se bloquea el acceso"></textarea>
                            @error('blockReasonOther') <div class="text-danger mt-1" role="alert">{{ $message }}</div> @enderror
                        @endif
                    </div>

                    <div style="padding:12px 24px; border-top:1px solid #e5e7eb; display:flex; justify-content:flex-end; gap:8px;">
                        <button type="button" class="btn btn-secondary" wire:click="closeBlockModal">Cancelar</button>
                        <button type="submit" class="btn btn-danger" wire:loading.attr="disabled" wire:target="blockUser">
                            <i class="fas fa-lock mr-1"></i> Confirmar bloqueo
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- Estilos CSS puros para responsive --}}
    @if($proveedorModalOpen)
        {{-- Backdrop --}}
        <div class="modal-backdrop" wire:click="closeProveedorModal"></div>

        {{-- Caja centrada --}}
        <div class="modal-box">
            <div class="modal-content">

                {{-- Header --}}
                <div style="padding: 16px 24px; border-bottom: 1px solid #e5e7eb; display:flex; align-items:center; justify-content:space-between;">
                    <h3 style="font-size:1.1rem; font-weight:600; color:#111827; margin:0;">
                        <i class="fas fa-store mr-2 text-indigo-600"></i>
                        Información de registro (Proveedor)
                    </h3>
                    <button wire:click="closeProveedorModal"
                            style="background:none; border:none; font-size:1.25rem; color:#6b7280; cursor:pointer; line-height:1;"
                            aria-label="Cerrar">
                        ✕
                    </button>
                </div>

                {{-- Body --}}
                <div class="modal-body" style="padding: 24px;">
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px;">

                        <div>
                            <div style="font-size:0.7rem; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin-bottom:2px;">Nombre</div>
                            <div style="font-size:0.875rem; font-weight:500; color:#111827;">{{ $proveedorModalData['name'] ?? '-' }}</div>
                        </div>

                        <div>
                            <div style="font-size:0.7rem; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin-bottom:2px;">Email</div>
                            <div style="font-size:0.875rem; font-weight:500; color:#111827; word-break:break-all;">{{ $proveedorModalData['email'] ?? '-' }}</div>
                        </div>

                        <div>
                            <div style="font-size:0.7rem; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin-bottom:2px;">Email secundario</div>
                            <div style="font-size:0.875rem; font-weight:500; color:#111827; word-break:break-all;">{{ $proveedorModalData['email_2'] ?? '-' }}</div>
                        </div>

                        <div>
                            <div style="font-size:0.7rem; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin-bottom:2px;">Teléfono</div>
                            <div style="font-size:0.875rem; font-weight:500; color:#111827;">{{ $proveedorModalData['phone'] ?? '-' }}</div>
                        </div>

                        <div>
                            <div style="font-size:0.7rem; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin-bottom:2px;">País de residencia</div>
                            <div style="font-size:0.875rem; font-weight:500; color:#111827;">{{ $proveedorModalData['pais'] ?? '-' }}</div>
                        </div>

                        <div>
                            <div style="font-size:0.7rem; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin-bottom:2px;">Ciudad</div>
                            <div style="font-size:0.875rem; font-weight:500; color:#111827;">{{ $proveedorModalData['city'] ?? '-' }}</div>
                        </div>

                    </div>

                    <div style="margin-bottom:16px;">
                        <div style="font-size:0.7rem; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin-bottom:2px;">Dirección</div>
                        <div style="font-size:0.875rem; font-weight:500; color:#111827; white-space:pre-line;">{{ $proveedorModalData['address'] ?? '-' }}</div>
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px;">
                        <div>
                            <div style="font-size:0.7rem; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin-bottom:2px;">Método de pago preferido</div>
                            <div style="font-size:0.875rem; font-weight:500; color:#111827;">{{ $proveedorModalData['metodo_pago'] ?? '-' }}</div>
                        </div>

                        <div>
                            <div style="font-size:0.7rem; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin-bottom:2px;">Tiene contactos sociales</div>
                            <div style="font-size:0.875rem; font-weight:500; color:#111827;">
                                @php
                                    $rawSocial = $proveedorModalData['social'] ?? null;
                                    // Viene como int desde el controller: null BD → '' aquí
                                    $socialLabel = match(true) {
                                        $rawSocial === null || $rawSocial === '' => '-',
                                        (int)$rawSocial === 1                   => 'Sí',
                                        default                                 => 'No',
                                    };
                                @endphp
                                {{ $socialLabel }}
                            </div>
                        </div>
                    </div>

                    <div style="margin-bottom:16px;">
                        <div style="font-size:0.7rem; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin-bottom:2px;">Motivo (coordinador)</div>
                        <div style="font-size:0.875rem; font-weight:500; color:#111827; white-space:pre-line; background:#f9fafb; border-radius:6px; padding:10px;">
                            {{ $proveedorModalData['motivo'] ?? '-' }}
                        </div>
                    </div>

                    <div style="font-size:0.75rem; color:#9ca3af;">
                        Registrado: {{ $proveedorModalData['created_at'] ?? '-' }}
                    </div>
                </div>

                {{-- Footer --}}
                <div style="padding: 12px 24px; border-top: 1px solid #e5e7eb; display:flex; justify-content:flex-end;">
                    <button class="btn btn-secondary" wire:click="closeProveedorModal">
                        Cerrar
                    </button>
                </div>

            </div>
        </div>
    @endif
    <style>
        /* ========== MODAL ========== */
        .modal-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.5);
            z-index: 9998;
        }

        .modal-box {
            position: fixed;
            inset: 0;
            z-index: 9999;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
            pointer-events: none;
        }

        .modal-box > .modal-content {
            pointer-events: all;
            background: white;
            width: 100%;
            max-width: 640px;
            border-radius: 8px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            overflow: hidden;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
        }

        .modal-body {
            overflow-y: auto;
            flex: 1;
        }

        /* ========== FILTROS RESPONSIVE ========== */
        .filters-container {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .filters-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 12px;
            align-items: start; /* evita que se estiren verticalmente */
        }

        .filters-grid select,
        .filters-grid input {
            height: 38px; /* altura uniforme en todos los selects */
            padding: 0 8px;
        }

        /* Excepción: multi-select de roles */
        .filters-grid select[multiple] {
            height: auto;
            min-height: 42px;
            padding: 4px 8px;
        }

        .filters-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 10px;
        }

        /* Desktop: 3 columnas */
        @media (min-width: 1024px) {
            .filters-grid {
                grid-template-columns: repeat(3, 1fr);
                gap: 16px;
            }
        }

        /* Móvil: botón ancho completo */
        @media (max-width: 1023px) {
            .filters-actions {
                justify-content: stretch;
            }
            .filters-actions .btn-clear {
                width: 100%;
            }
        }

        /* ========== TABLA vs CARDS ========== */
        .table-view {
            display: block;
        }

        .cards-view {
            display: none;
        }

        @media (max-width: 1023px) {
            .table-view {
                display: none;
            }
            .cards-view {
                display: block;
            }
        }

        /* ========== TOOLTIPS ========== */
        .tooltip-container {
            position: relative;
            display: inline-block;
        }

        .tooltip-container .tooltip-text {
            visibility: hidden;
            opacity: 0;
            background-color: #1f2937;
            color: #fff;
            text-align: center;
            border-radius: 6px;
            padding: 5px 10px;
            position: absolute;
            z-index: 1000;
            bottom: 125%;
            left: 50%;
            transform: translateX(-50%);
            white-space: nowrap;
            font-size: 0.75rem;
            transition: opacity 0.3s, visibility 0.3s;
        }

        .tooltip-container .tooltip-text::after {
            content: "";
            position: absolute;
            top: 100%;
            left: 50%;
            margin-left: -5px;
            border-width: 5px;
            border-style: solid;
            border-color: #1f2937 transparent transparent transparent;
        }

        .tooltip-container:hover .tooltip-text {
            visibility: visible;
            opacity: 1;
        }

        /* ========== ESTILOS DE TABLA ========== */
        .users-table {
            width: 100%;
            border-collapse: collapse;
        }

        .users-table thead {
            background-color: #f9fafb;
        }

        .users-table th {
            padding: 12px 24px;
            text-align: left;
            font-size: 0.75rem;
            font-weight: 500;
            color: #6b7280;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            border-bottom: 1px solid #e5e7eb;
        }

        .users-table tbody tr {
            border-bottom: 1px solid #e5e7eb;
            transition: background-color 0.15s;
        }

        .users-table tbody tr:hover {
            background-color: #f9fafb;
        }

        .users-table td {
            padding: 16px 24px;
            vertical-align: top;
        }

        .user-name {
            font-weight: 600;
            color: #111827;
            margin-bottom: 4px;
        }

        .user-info {
            font-size: 0.875rem;
            color: #6b7280;
            margin-bottom: 2px;
        }

        .service-item {
            font-size: 0.875rem;
            margin-bottom: 4px;
        }

        .services-summary {
            display: grid;
            gap: 10px;
            min-width: 260px;
            max-width: 620px;
        }

        .service-row {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 5px 8px;
        }

        .service-name {
            color: #111827;
            font-size: 0.875rem;
            font-weight: 600;
            overflow-wrap: anywhere;
        }

        .bank-payment {
            padding: 10px 12px;
            border-left: 3px solid #0f766e;
            border-radius: 4px;
            background: #f0fdfa;
        }

        .bank-payment.is-pending {
            border-left-color: #b45309;
            background: #fffbeb;
        }

        .bank-payment-header {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 3px 10px;
        }

        .bank-payment-title {
            color: #115e59;
            font-size: 0.875rem;
            font-weight: 700;
        }

        .bank-payment.is-pending .bank-payment-title {
            color: #92400e;
        }

        .bank-payment-date {
            color: #4b5563;
            font-size: 0.75rem;
            white-space: nowrap;
        }

        .bank-payment-plan {
            margin-top: 2px;
            color: #4b5563;
            font-size: 0.75rem;
            font-weight: 600;
        }

        .bank-service-list {
            display: grid;
            gap: 5px;
            margin: 8px 0 0;
            padding: 0;
            list-style: none;
        }

        .bank-service-list li {
            position: relative;
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px;
            margin: 0;
            padding-left: 14px;
            color: #374151;
            font-size: 0.8125rem;
            line-height: 1.35;
        }

        .bank-service-list li strong {
            color: #115e59;
            font-size: 0.75rem;
            white-space: nowrap;
        }

        .bank-service-list li::before {
            content: "";
            position: absolute;
            top: 0.48em;
            left: 1px;
            width: 5px;
            height: 5px;
            border-radius: 50%;
            background: #0f766e;
        }

        .bank-payment.is-pending .bank-service-list li::before {
            background: #b45309;
        }

        .case-status {
            display: flex;
            flex-wrap: wrap;
            gap: 5px 14px;
            padding-top: 8px;
            border-top: 1px solid #e5e7eb;
            color: #4b5563;
            font-size: 0.75rem;
        }

        .case-status-item {
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .case-status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #b91c1c;
        }

        .case-status-item.is-complete {
            color: #065f46;
        }

        .case-status-item.is-complete .case-status-dot {
            background: #059669;
        }

        .badge-paid {
            display: inline-block;
            padding: 2px 8px;
            font-size: 0.75rem;
            border-radius: 4px;
            background-color: #d1fae5;
            color: #065f46;
        }

        .badge-unpaid {
            display: inline-block;
            padding: 2px 8px;
            font-size: 0.75rem;
            border-radius: 4px;
            background-color: #fee2e2;
            color: #991b1b;
        }

        .actions-cell {
            text-align: center;
        }

        .action-buttons {
            display: flex;
            gap: 8px;
            justify-content: center;
            align-items: center;
            flex-wrap: wrap;
        }

        /* Keep operational rows compact when the owner column is present. */
        .users-table {
            table-layout: fixed;
            min-width: 1010px;
        }
        .users-table .user-col-selection { width: 40px; }
        .users-table .user-col-avatar { width: 56px; }
        .users-table .user-col-identity { width: 250px; }
        .users-table .user-col-owner { width: 176px; }
        .users-table .user-col-registration { width: 112px; }
        .users-table .user-col-actions { width: 124px; }
        .users-table thead th {
            padding: 11px 12px;
            font-size: .74rem;
            font-weight: 650;
            text-transform: none;
            letter-spacing: 0;
            white-space: nowrap;
        }
        .users-table tbody td {
            padding: 12px;
            vertical-align: middle;
        }
        .users-table .user-avatar-cell { padding: 12px 4px; }
        .users-table .user-avatar { width: 36px; height: 36px; margin: auto; }
        .users-table .user-name {
            display: flex;
            align-items: flex-start;
            gap: 4px;
            font-size: .87rem;
            line-height: 1.4;
        }
        .users-table .user-name-text {
            display: -webkit-box;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 2;
            overflow: hidden;
            min-width: 0;
        }
        .users-table .user-name .sefar-superadmin-indicator { flex-shrink: 0; }
        .users-table .user-info { font-size: .79rem; line-height: 1.4; }
        .users-table .user-email { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .users-table .user-owner-pill {
            display: flex;
            align-items: flex-start;
            gap: 6px;
            padding: 6px 8px;
            border-radius: 6px;
            background: #edf6f5;
            color: #145b59;
            font-size: .8rem;
            font-weight: 600;
            line-height: 1.4;
        }
        .users-table .user-owner-pill > i { flex: none; margin-top: 3px; }
        .users-table .user-owner-name {
            display: -webkit-box;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 2;
            overflow: hidden;
            overflow-wrap: anywhere;
        }
        .users-table .user-owner-link { display: inline-block; margin-top: 4px; font-size: .74rem; }
        .users-table .user-registration-cell { white-space: nowrap; font-size: .79rem; }
        .users-table .user-registration-cell time { display: block; margin-bottom: 3px; }
        .users-table .services-summary { min-width: 0; max-width: none; gap: 6px; }
        .users-table .service-name { font-size: .82rem; line-height: 1.4; overflow-wrap: break-word; }
        .users-table .case-status { gap: 4px 10px; padding-top: 6px; font-size: .72rem; }
        .users-table .actions-cell { padding: 12px 8px; }
        .users-table .action-buttons {
            display: grid;
            grid-template-columns: repeat(3, 32px);
            justify-content: center;
            gap: 6px;
        }
        .users-table .action-buttons .tooltip-container { min-width: 0; }
        .users-table .action-buttons .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 32px;
            height: 32px;
            min-width: 0;
            min-height: 0;
            padding: 0 !important;
            border-radius: 6px;
            font-size: .8rem;
            line-height: 1;
        }
        .tooltip-container:focus-within .tooltip-text { visibility: visible; opacity: 1; }
    </style>

    <!-- Header -->
    <div class="flex flex-col">
        <div class="-my-2 overflow-x-auto sm:-mx-6 lg:-mx-8">
            <div class="py-2 align-middle inline-block min-w-full sm:px-6 lg:px-8">
                <div class="bg-gray-50">
                    <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:py-6 lg:px-8 lg:flex lg:items-center lg:justify-between">
                        <h2 class="text-3xl font-extrabold tracking-tight text-gray-900 sm:text-4xl">
                            <span class="ctvSefar block text-indigo-600">{{ $entityType === 'internal' ? 'Usuarios internos' : 'Contactos y representados' }}</span>
                        </h2>
                        @canany(['clients.export', 'crud.users.create', 'administrador', 'superadmin'])
                            <div class="mt-4 flex flex-wrap items-center gap-3 lg:mt-0 lg:flex-shrink-0">
                                @can('clients.export')
                                    <div class="inline-flex rounded-md shadow">
                                        <a href="{{ route('admin.client-exports.index') }}"
                                           class="cfrSefar inline-flex items-center justify-center px-5 py-3 border border-transparent text-base font-medium rounded-md text-white bg-indigo-600 hover:bg-indigo-700">
                                            Exportar representados
                                        </a>
                                    </div>
                                @endcan
                                @if($entityType === 'internal')
                                    @can('superadmin')
                                        <div class="inline-flex rounded-md shadow"><a href="{{ route('crm.internal-users.create') }}" class="cfrSefar inline-flex items-center justify-center px-5 py-3 border border-transparent text-base font-medium rounded-md text-white bg-indigo-600 hover:bg-indigo-700">Crear cuenta interna</a></div>
                                    @endcan
                                @else
                                    @can('crud.users.create')
                                        <div class="inline-flex rounded-md shadow"><a href="{{ route('crud.users.create') }}" class="cfrSefar inline-flex items-center justify-center px-5 py-3 border border-transparent text-base font-medium rounded-md text-white bg-indigo-600 hover:bg-indigo-700">{{ __('Create user') }}</a></div>
                                    @endcan
                                @endif
                            </div>
                        @endcanany
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filtros y búsqueda -->
    <div class="flex flex-col">
        <div class="-my-2 overflow-x-auto sm:-mx-6 lg:-mx-8">
            <div class="py-2 align-middle inline-block min-w-full sm:px-6 lg:px-8">
                <div class="shadow overflow-hidden border-b border-gray-200 sm:rounded-lg">

                    <!-- Barra de búsqueda -->
                    <div class="flex flex-col sm:flex-row bg-white px-4 py-3 sm:px-6 gap-2">
                        <input
                            wire:model.live="search"
                            type="text"
                            placeholder="Nombre, correo o pasaporte actual o anterior..."
                            class="flex-1 mt-1 focus:ring-indigo-500 focus:border-indigo-500 block w-full shadow-sm sm:text-sm border-gray-300 rounded-md"
                        />
                        <div class="w-full sm:w-auto">
                            <select
                                wire:model.live="perPage"
                                class="py-2 px-2 mt-1 block w-full border border-gray-300 bg-white rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm"
                            >
                                <option value="5">5 por pág.</option>
                                <option value="10">10 por pág.</option>
                                <option value="15">15 por pág.</option>
                                <option value="25">25 por pág.</option>
                                <option value="50">50 por pág.</option>
                                <option value="100">100 por pág.</option>
                            </select>
                        </div>

                        @if ($search !== '')
                            <button wire:click="clear"
                                    class="py-1 px-4 mt-1 border border-transparent rounded-md text-white bg-gray-600 hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500">
                                <i class="far fa-window-close"></i>
                            </button>
                        @endif
                    </div>

                    <div class="flex bg-white px-4 sm:px-6 pb-2">
                        <small>Para una búsqueda más exacta, busca por <b>correo</b> o <b>número de pasaporte</b></small>
                    </div>

                    <div class="bg-white px-4 sm:px-6 pb-3">
                        <p class="mb-0 text-xs text-gray-500">
                            @if($entityType === 'internal')
                                Gestión de cuentas internas. Esta sección está disponible únicamente para superadmins.
                            @else
                                Los contactos con rol Representado se muestran por separado de las cuentas internas.
                            @endif
                        </p>
                    </div>

                    <!-- Filtros -->
                    <div class="bg-white px-4 py-3 sm:px-6">
                        <div class="filters-container">

                            {{-- Grid de filtros --}}
                            <div class="filters-grid">

                                <!-- Filtro Servicio -->
                                <div>
                                    <label for="filterServicio" class="block text-xs font-medium text-gray-700 mb-1">Servicio</label>
                                    <select wire:model.live="filterServicio" id="filterServicio"
                                            class="block w-full border border-gray-300 bg-white rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm">
                                        <option value="">Todos los servicios</option>
                                        @foreach ($listaServicios as $categoria => $servicios)
                                            @if(count($servicios) > 0)
                                                <optgroup label="{{ $categoria }}">
                                                    @foreach ($servicios as $servicio)
                                                        <option value="{{ $servicio }}">{{ $servicio }}</option>
                                                    @endforeach
                                                </optgroup>
                                            @endif
                                        @endforeach
                                    </select>
                                </div>

                                {{-- Owner (solo si NO es rol 15/17) --}}
                                @if(!auth()->user()->roles->pluck('id')->intersect([15,17])->count())
                                    <div>
                                        <label class="block text-xs font-medium text-gray-700 mb-1">Coordinador</label>
                                        <select wire:model.live="filterOwner"
                                                class="block w-full border border-gray-300 rounded-md shadow-sm sm:text-sm">
                                            <option value="">Todos</option>
                                            @foreach($owners as $owner)
                                                <option value="{{ $owner->id }}">{{ $owner->name }} ({{ $owner->email }})</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endif

                                <!-- Contrato -->
                                <div>
                                    <label for="filterContrato" class="block text-xs font-medium text-gray-700 mb-1">Contrato</label>
                                    <select wire:model.live="filterContrato" id="filterContrato"
                                            class="block w-full border border-gray-300 bg-white rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm">
                                        <option value="">Todos</option>
                                        <option value="1">Firmado</option>
                                        <option value="0">No firmado</option>
                                    </select>
                                </div>

                                <!-- Pago -->
                                <div>
                                    <label for="filterPago" class="block text-xs font-medium text-gray-700 mb-1">Estado de Pago</label>
                                    <select wire:model.live="filterPago" id="filterPago"
                                            class="block w-full border border-gray-300 bg-white rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm">
                                        <option value="">Todos</option>
                                        <option value="2">Pagó Registro y completó información</option>
                                        <option value="1">Pagó Registro pero no completó información</option>
                                        <option value="0">No pagó Registro</option>
                                    </select>
                                </div>

                                <div>
                                    <label for="filterChatActivity" class="block text-xs font-medium text-gray-700 mb-1">Chat interno</label>
                                    <select wire:model.live="filterChatActivity" id="filterChatActivity"
                                            class="block w-full border border-gray-300 bg-white rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm">
                                        <option value="">Todos</option>
                                        <option value="recent">Con actividad reciente</option>
                                    </select>
                                </div>

                                @if ($entityType === 'clients')
                                    <div>
                                        <label for="filterCosStatus" class="block text-xs font-medium text-gray-700 mb-1">Estatus del COS</label>
                                        <select wire:model.live="filterCosStatus" id="filterCosStatus"
                                                class="block w-full border border-gray-300 bg-white rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm">
                                            <option value="">Todos</option>
                                            <option value="__without_status">Sin estatus disponible</option>
                                            @foreach ($cosStatusOptions as $status)
                                                <option value="{{ $status }}">{{ $status }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endif

                                <div>
                                    <label for="filterBlockStatus" class="block text-xs font-medium text-gray-700 mb-1">Estado de acceso</label>
                                    <select wire:model.live="filterBlockStatus" id="filterBlockStatus"
                                            class="block w-full border border-gray-300 bg-white rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm">
                                        <option value="all">Todos los usuarios</option>
                                        <option value="active">Con acceso permitido</option>
                                        <option value="blocked">Acceso restringido</option>
                                    </select>
                                </div>

                                <!-- Proveedores -->
                                <div>
                                    <label class="block text-xs font-medium text-gray-700 mb-1">Pendientes por aprobar</label>
                                    <select wire:model.live="filterProveedor"
                                            class="block w-full border border-gray-300 bg-white rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm">
                                        <option value="">Todos</option>
                                        <option value="pendiente">Pendientes</option>
                                    </select>
                                </div>

                                <!-- Roles (multi) -->
                                <div>
                                    <label class="block text-xs font-medium text-gray-700 mb-1">Roles</label>
                                    <select wire:model.live="filterRoles"
                                            multiple
                                            class="block w-full border border-gray-300 bg-white rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm"
                                            style="min-height: 42px;">
                                        @foreach($rolesList as $r)
                                            <option value="{{ $r['id'] }}">{{ \App\Support\RepresentedLanguage::label($r['name']) }}</option>
                                        @endforeach
                                    </select>
                                    <small class="text-gray-500">Puedes seleccionar varios con Ctrl/⌘</small>
                                </div>

                            </div>{{-- /filters-grid --}}

                            {{-- Botón limpiar filtros --}}
                            @php
                                $hasAnyFilter =
                                    ($filterServicio !== '')
                                    || ($filterContrato !== '')
                                    || ($filterPago !== '')
                                    || ($entityType === 'clients' && $filterCosStatus !== '')
                                    || ($filterChatActivity !== '')
                                    || ($filterBlockStatus !== 'all')
                                    || ($filterProveedor !== '')
                                    || ($filterOwner !== '')
                                    || (!empty($filterRoles));
                            @endphp

                            @if ($hasAnyFilter)
                                <div class="filters-actions">
                                    <button wire:click="clearFilters"
                                            class="btn-clear py-2 px-4 border border-transparent rounded-md text-white bg-gray-600 hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 text-sm">
                                        Limpiar filtros <i class="fas fa-times ml-1"></i>
                                    </button>
                                </div>
                            @endif

                        </div>{{-- /filters-container --}}
                    </div>

                    @include('livewire.crud.partials.user-bulk-actions')
                    @if ($users->count())

                        {{-- ========== VISTA CARDS (Móvil) ========== --}}
                        <div class="cards-view">
                            @foreach ($users as $user)
                                @php
                                    // ✅ Decide cliente SIN queries extra (ya viene with roles)
                                    $isCliente = $user->isCliente();
                                @endphp

                                <div class="bg-white border-b border-gray-200 p-4 {{ in_array($user->id,$selectedIds) ? 'user-bulk-row-selected' : '' }}" wire:key="user-card-{{ $user->id }}">
                                    <div class="mb-3 flex items-center gap-3">
                                        @if($bulkCanManage)<input type="checkbox" class="user-bulk-checkbox" wire:model.live="selectedIds" value="{{ $user->id }}" aria-label="Seleccionar {{ $user->name }}" @checked(in_array($user->id,$selectedIds)) @disabled(!in_array($user->id,$visiblePageIds)) title="{{ in_array($user->id,$visiblePageIds)?'Seleccionar registro':'Cuenta protegida' }}">@endif

                                        {{-- FOTO --}}
                                        <div>
                                            <img
                                                src="{{ $user->profile_photo_url ?? 'https://ui-avatars.com/api/?name='.urlencode($user->name) }}"
                                                class="h-12 w-12 rounded-full object-cover"
                                            >
                                        </div>

                                        {{-- INFO --}}
                                        <div class="flex-1">
                                            @if($user->estado_vendedor === 'Pendiente')
                                                <span class="badge badge-warning ml-2">
                                                    <i class="fas fa-clock mr-1"></i> Pendiente
                                                </span>
                                            @endif

                                            @if($user->isClientAppAccessBlocked())
                                                <span class="badge badge-danger ml-2">Acceso restringido</span>
                                            @endif

                                            <h3 class="text-lg font-semibold text-gray-900">
                                                {{ \Illuminate\Support\Str::limit($user->name, 30) }}
                                                <x-superadmin-indicator :user="$user" />
                                            </h3>

                                            <p class="text-sm text-gray-600 mt-1">
                                                <i class="fas fa-envelope mr-1"></i> {{ $user->email }}
                                            </p>
                                            @include('livewire.crud.partials.user-email-status')
                                            @include('livewire.crud.partials.user-unread-messages')

                                            @if($user->isClientAppAccessBlocked())
                                                <p class="text-sm text-danger mt-1"><strong>Motivo:</strong> {{ $user->clientBlockReasonDescription() }}</p>
                                            @endif

                                            @if($user->passport)
                                                <p class="text-sm text-gray-600">
                                                    <i class="fas fa-passport mr-1"></i> {{ $user->passport }}
                                                </p>
                                            @endif
                                            @include('livewire.crud.partials.user-passport-history')

                                            @if($user->latest_internal_chat_at)
                                                <a href="{{ route('crud.users.edit', $user) }}#client-chat"
                                                   class="inline-flex items-center mt-2 px-2 py-1 text-xs rounded bg-amber-100 text-amber-800 hover:text-amber-900">
                                                    <i class="fas fa-comments mr-1"></i>
                                                    Ultimo chat {{ \Illuminate\Support\Carbon::parse($user->latest_internal_chat_at)->diffForHumans() }}
                                                </a>
                                                @if($user->latest_internal_chat_message)
                                                    <p class="text-xs text-gray-500 mt-1">
                                                        {{ \Illuminate\Support\Str::limit($user->latest_internal_chat_message, 70) }}
                                                    </p>
                                                @endif
                                            @endif
                                        </div>

                                    </div>

                                    <div class="mb-3 p-3 bg-gray-50 rounded-md">
                                        <h4 class="text-xs font-semibold text-gray-700 uppercase mb-2">Servicio solicitado y registro</h4>

                                        @include('livewire.crud.partials.user-services-summary', ['user' => $user])
                                    </div>

                                    <div class="mb-3 flex justify-between text-sm text-gray-500">
                                        <span><i class="fas fa-calendar mr-1"></i> {{ optional($user->created_at)->format('Y-m-d') ?? '-' }}</span>
                                        @role('Administrador')
                                            <span><i class="fas fa-id-card mr-1"></i> ID: {{ $user->id }}</span>
                                        @endrole
                                    </div>
                                    <div class="mb-3 text-sm text-gray-600">
                                        <i class="fas fa-user-tag mr-1 text-gray-400"></i>
                                        <span class="font-medium">Propietario:</span> {{ $user->owner?->name ?? ($user->relationLoaded('hubspotOwnerRecord') ? $user->hubspotOwnerRecord?->name : null) ?? 'Sin asignar' }}
                                    </div>

                                    {{-- ✅ Acciones --}}
                                    <div class="flex flex-wrap gap-2 justify-center pt-3 border-t border-gray-200">

                                        {{-- NO cliente: solo editBasic --}}
                                        @if(!$isCliente)
                                            @can('superadmin')
                                                <div class="tooltip-container flex-1">
                                                    <a href="{{ route('crud.users.editBasic', $user) }}"
                                                       class="btn btn-info w-full text-center">
                                                        <i class="fas fa-user-cog fa-fw"></i>
                                                    </a>
                                                    <span class="tooltip-text">Edición básica (sin COS)</span>
                                                </div>
                                            @endcan

                                            <div class="tooltip-container flex-1">
                                                <button type="button"
                                                        class="btn btn-secondary w-full"
                                                        wire:click="showProveedorModal({{ $user->id }})">
                                                    <i class="fas fa-eye fa-fw"></i>
                                                </button>
                                                <span class="tooltip-text">Ver registro del proveedor</span>
                                            </div>
                                        @else
                                            {{-- Cliente: botones normales --}}
                                            @can('crud.users.edit')
                                                <div class="tooltip-container flex-1">
                                                    <a href="{{ route('crud.users.edit', $user) }}"
                                                       class="btn btn-primary edit-user-btn btn_status_loader w-full text-center"
                                                       data-href="{{ route('crud.users.edit', $user) }}">
                                                        <i class="fas fa-edit fa-fw"></i>
                                                    </a>
                                                    <span class="tooltip-text">Editar Usuario</span>
                                                </div>
                                            @endcan

                                            <div class="tooltip-container flex-1">
                                                <a href="{{ route('crud.users.information', $user) }}"
                                                   class="btn btn-secondary w-full text-center">
                                                    <i class="fas fa-user fa-fw"></i>
                                                </a>
                                                <span class="tooltip-text">Información del usuario</span>
                                            </div>

                                            @role('Administrador')
                                                <div class="tooltip-container flex-1">
                                                    <a href="{{ route('crud.users.editBasic', $user) }}"
                                                       class="btn btn-info w-full text-center">
                                                        <i class="fas fa-user-cog fa-fw"></i>
                                                    </a>
                                                    <span class="tooltip-text">Edición básica (sin COS)</span>
                                                </div>
                                            @endrole

                                            @if(auth()->user()->hasRole('Administrador'))
                                                <div class="tooltip-container flex-1">
                                                    @if($user->hasIndividualClientBlock())
                                                        <button type="button" class="btn btn-success w-full" wire:click="unblockUser({{ $user->id }})" wire:confirm="¿Quitar el bloqueo individual de este cliente?">
                                                            <i class="fas fa-unlock fa-fw"></i>
                                                        </button>
                                                        <span class="tooltip-text">Quitar bloqueo individual</span>
                                                    @else
                                                        <button type="button" class="btn btn-danger w-full" wire:click="openBlockModal({{ $user->id }})">
                                                            <i class="fas fa-lock fa-fw"></i>
                                                        </button>
                                                        <span class="tooltip-text">Bloquear representado</span>
                                                    @endif
                                                </div>
                                            @endif

                                            <div class="tooltip-container flex-1">
                                                <a style="color:white!important;"
                                                   href="{{ route('crud.users.edit', $user) }}"
                                                   class="btn btn-warning edit-user-btn btn_status_loader w-full text-center"
                                                   data-href="{{ route('crud.users.edit', $user) }}">
                                                    <i class="fas fa-exclamation fa-fw"></i>
                                                </a>
                                                <span class="tooltip-text">Estatus del Representado</span>
                                            </div>

                                            @if ($user->passport || $user->genealogy_tree_id)
                                                <div class="tooltip-container flex-1">
                                                    <a style="color:white!important;"
                                                       href="{{ route('arboles.tree.user', $user) }}"
                                                       class="btn btn-success w-full text-center">
                                                        <i class="fab fa-pagelines fa-fw"></i>
                                                    </a>
                                                    <span class="tooltip-text">Ver Árbol Genealógico</span>
                                                </div>
                                            @endif
                                        @endif

                                        @include('livewire.crud.partials.user-delete-button', ['user' => $user, 'mobile' => true])

                                        {{-- ✅ Pendiente proveedor: SweetAlert + Modal --}}
                                        @if((auth()->user()->isSuperadmin() || auth()->user()->hasRole('Administrador')) && $user->estado_vendedor === 'Pendiente')
                                            <div class="tooltip-container flex-1">
                                                <button type="button"
                                                        class="btn btn-success w-full"
                                                        wire:click="$dispatch('swal:confirm-approve', { id: {{ $user->id }} })">
                                                    <i class="fas fa-check fa-fw"></i>
                                                </button>
                                                <span class="tooltip-text">Aprobar proveedor</span>
                                            </div>

                                            <div class="tooltip-container flex-1">
                                                <button type="button"
                                                        class="btn btn-danger w-full"
                                                        wire:click="$dispatch('swal:confirm-reject', { id: {{ $user->id }} })">
                                                    <i class="fas fa-times fa-fw"></i>
                                                </button>
                                                <span class="tooltip-text">Rechazar y eliminar</span>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        {{-- ========== VISTA TABLA (Desktop) ========== --}}
                        <div class="table-view">
                            <div style="overflow-x: auto;">
                                <table class="users-table">
                                    <colgroup>
                                        @if($bulkCanManage)<col class="user-col-selection">@endif
                                        <col class="user-col-avatar">
                                        <col class="user-col-identity">
                                        @if($entityType === 'clients')<col class="user-col-owner">@endif
                                        <col>
                                        <col class="user-col-registration">
                                        <col class="user-col-actions">
                                    </colgroup>
                                    <thead>
                                    <tr>
                                        @if($bulkCanManage)<th class="user-bulk-check-cell"><input type="checkbox" class="user-bulk-checkbox" aria-label="Seleccionar esta página" x-data x-effect="$el.indeterminate = $wire.selectedIds.length > 0 && $wire.selectedIds.length < $wire.visiblePageIds.length" wire:click="{{ count($selectedIds) === count($visiblePageIds) ? 'clearBulkSelection' : 'selectCurrentPage' }}" @checked(count($selectedIds)>0 && count($selectedIds)===count($visiblePageIds)) @disabled(!$visiblePageIds)></th>@endif
                                        <th></th>
                                        <th>{{ $entityType === 'internal' ? 'Usuario' : 'Representado' }}</th>
                                        @if($entityType === 'clients')<th>Propietario</th>@endif
                                        <th>Servicio y registro</th>
                                        <th>
                                            Registro
                                            @role('Administrador')
                                                / ID
                                            @endrole
                                        </th>
                                        <th style="text-align:center;">Opciones</th>
                                    </tr>
                                    </thead>

                                    <tbody>
                                    @foreach ($users as $user)
                                        @php
                                            $isCliente = $user->isCliente();
                                        @endphp

                                        <tr class="{{ in_array($user->id,$selectedIds) ? 'user-bulk-row-selected' : '' }}" wire:key="user-row-{{ $user->id }}">
                                            @if($bulkCanManage)<td class="user-bulk-check-cell"><input type="checkbox" class="user-bulk-checkbox" wire:model.live="selectedIds" value="{{ $user->id }}" aria-label="Seleccionar {{ $user->name }}" @checked(in_array($user->id,$selectedIds)) @disabled(!in_array($user->id,$visiblePageIds)) title="{{ in_array($user->id,$visiblePageIds)?'Seleccionar registro':'Cuenta protegida' }}"></td>@endif
                                            <td class="user-avatar-cell">
                                                <img
                                                    src="{{ $user->profile_photo_url }}"
                                                    alt="Foto"
                                                    class="user-avatar rounded-full object-cover"
                                                >
                                            </td>
                                            <td style="vertical-align:middle;">
                                                @if($user->estado_vendedor === 'Pendiente')
                                                    <span class="badge badge-warning ml-2">
                                                        <i class="fas fa-clock mr-1"></i> Pendiente
                                                    </span>
                                                @endif
                                                @if($user->isClientAppAccessBlocked())
                                                    <span class="badge badge-danger ml-2">Acceso restringido</span>
                                                @endif

                                                <p class="user-name"><span class="user-name-text" title="{{ $user->name }}">{{ $user->name }}</span> <x-superadmin-indicator :user="$user" /></p>
                                                <p class="user-info user-email" title="{{ $user->email }}">{{ $user->email }}</p>
                                                @include('livewire.crud.partials.user-email-status')
                                                @include('livewire.crud.partials.user-unread-messages')
                                                <p class="user-info">{{ $user->passport }}</p>
                                                @include('livewire.crud.partials.user-passport-history')
                                                @if($user->isClientAppAccessBlocked())
                                                    <p class="user-info text-danger"><strong>Motivo del bloqueo:</strong> {{ $user->clientBlockReasonDescription() }}</p>
                                                @endif
                                                @if($user->latest_internal_chat_at)
                                                    <a href="{{ route('crud.users.edit', $user) }}#client-chat"
                                                       class="badge badge-warning mt-1"
                                                       style="font-size:.72rem; text-decoration:none;">
                                                        <i class="fas fa-comments mr-1"></i>
                                                        Ultimo chat {{ \Illuminate\Support\Carbon::parse($user->latest_internal_chat_at)->diffForHumans() }}
                                                    </a>
                                                    @if($user->latest_internal_chat_message)
                                                        <p class="user-info mt-1">
                                                            {{ \Illuminate\Support\Str::limit($user->latest_internal_chat_message, 80) }}
                                                        </p>
                                                    @endif
                                                @endif
                                            </td>

                                            @if($entityType === 'clients')
                                                <td>
                                                    <span class="user-owner-pill">
                                                        <i class="fas fa-user-tag" aria-hidden="true"></i>
                                                        <span class="user-owner-name" title="{{ $user->owner?->name ?? ($user->relationLoaded('hubspotOwnerRecord') ? $user->hubspotOwnerRecord?->name : null) ?? 'Sin asignar' }}">{{ $user->owner?->name ?? ($user->relationLoaded('hubspotOwnerRecord') ? $user->hubspotOwnerRecord?->name : null) ?? 'Sin asignar' }}</span>
                                                    </span>
                                                    <a class="user-owner-link" href="{{ route('crud.users.edit', $user) }}#client-ownership">Ver asignación</a>
                                                </td>
                                            @endif
                                            <td style="vertical-align:middle;">
                                                @include('livewire.crud.partials.user-services-summary', ['user' => $user])
                                            </td>

                                            <td class="user-registration-cell">
                                                <time datetime="{{ optional($user->created_at)->format('Y-m-d') }}">{{ optional($user->created_at)->format('Y-m-d') ?? '-' }}</time>
                                                @role('Administrador')
                                                    <p class="user-info">ID: {{ $user->id }}</p>
                                                @endrole
                                            </td>

                                            <td class="actions-cell" style="vertical-align:middle;">
                                                <div class="action-buttons">

                                                    {{-- NO cliente: solo editBasic --}}
                                                    @if(!$isCliente)
                                                        @can('superadmin')
                                                            <div class="tooltip-container">
                                                                <a href="{{ route('crud.users.editBasic', $user) }}"
                                                                   class="btn btn-info">
                                                                    <i class="fas fa-user-cog fa-fw"></i>
                                                                </a>
                                                                <span class="tooltip-text">Edición básica (sin COS)</span>
                                                            </div>
                                                        @endcan

                                                        <button type="button"
                                                                class="btn btn-secondary"
                                                                wire:click="showProveedorModal({{ $user->id }})">
                                                            <i class="fas fa-eye fa-fw"></i>
                                                        </button>
                                                    @else
                                                        {{-- Cliente: botones normales --}}
                                                        @can('crud.users.edit')
                                                            <div class="tooltip-container">
                                                                <a href="{{ route('crud.users.edit', $user) }}"
                                                                   class="btn btn-primary edit-user-btn btn_status_loader"
                                                                   data-href="{{ route('crud.users.edit', $user) }}">
                                                                    <i class="fas fa-edit fa-fw"></i>
                                                                </a>
                                                                <span class="tooltip-text">Editar Usuario</span>
                                                            </div>
                                                        @endcan

                                                        @role('Administrador')
                                                            <div class="tooltip-container">
                                                                <a href="{{ route('crud.users.editBasic', $user) }}"
                                                                   class="btn btn-info">
                                                                    <i class="fas fa-user-cog fa-fw"></i>
                                                                </a>
                                                                <span class="tooltip-text">Edición básica (sin COS)</span>
                                                            </div>
                                                        @endrole

                                                        @if(auth()->user()->hasRole('Administrador'))
                                                            <div class="tooltip-container">
                                                                @if($user->hasIndividualClientBlock())
                                                                    <button type="button" class="btn btn-success" wire:click="unblockUser({{ $user->id }})" wire:confirm="¿Quitar el bloqueo individual de este cliente?">
                                                                        <i class="fas fa-unlock fa-fw"></i>
                                                                    </button>
                                                                    <span class="tooltip-text">Quitar bloqueo individual</span>
                                                                @else
                                                                    <button type="button" class="btn btn-danger" wire:click="openBlockModal({{ $user->id }})">
                                                                        <i class="fas fa-lock fa-fw"></i>
                                                                    </button>
                                                                    <span class="tooltip-text">Bloquear representado</span>
                                                                @endif
                                                            </div>
                                                        @endif

                                                        <div class="tooltip-container">
                                                            <a style="color:white!important;"
                                                               href="{{ route('crud.users.edit', $user) }}"
                                                               class="btn btn-warning edit-user-btn btn_status_loader"
                                                               data-href="{{ route('crud.users.edit', $user) }}">
                                                                <i class="fas fa-exclamation fa-fw"></i>
                                                            </a>
                                                            <span class="tooltip-text">Estatus del Representado</span>
                                                        </div>

                                                        @if ($user->passport || $user->genealogy_tree_id)
                                                            <div class="tooltip-container">
                                                                <a style="color:white!important;"
                                                                   href="{{ route('arboles.tree.user', $user) }}"
                                                                   class="btn btn-success">
                                                                    <i class="fab fa-pagelines fa-fw"></i>
                                                                </a>
                                                                <span class="tooltip-text">Ver Árbol Genealógico</span>
                                                            </div>
                                                        @endif
                                                    @endif
                                                    @include('livewire.crud.partials.user-delete-button', ['user' => $user, 'mobile' => false])
                                                </div>

                                                <div class="action-buttons mt-1">
                                                    {{-- ✅ Pendiente proveedor: SweetAlert + Modal --}}
                                                    @if((auth()->user()->isSuperadmin() || auth()->user()->hasRole('Administrador')) && $user->estado_vendedor === 'Pendiente')
                                                        <button type="button"
                                                                class="btn btn-success"
                                                                wire:click="$dispatch('swal:confirm-approve', { id: {{ $user->id }} })">
                                                            <i class="fas fa-check fa-fw"></i>
                                                        </button>

                                                        <button type="button"
                                                                class="btn btn-danger"
                                                                wire:click="$dispatch('swal:confirm-reject', { id: {{ $user->id }} })">
                                                            <i class="fas fa-trash fa-fw"></i>
                                                        </button>
                                                    @endif
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="bg-white px-4 py-3 border-t border-gray-200 sm:px-6">
                            {{ $users->links() }}
                        </div>
                    @else
                        <div class="bg-white px-4 py-3 border-t border-gray-200 sm:px-6 text-gray-500">
                            No hay resultado para la búsqueda "{{ $search }}" en la página {{ $page ?? 1 }} al mostrar {{ $perPage }} por página
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- ✅ SweetAlert2 confirm + toast --}}
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        document.addEventListener('livewire:init', () => {

            window.addEventListener('swal:confirm-approve', async (e) => {
                const id = e.detail.id;

                const res = await Swal.fire({
                    title: '¿Aprobar proveedor?',
                    text: 'El estado_vendedor pasará a NULL y se guardará la fecha de activación.',
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: 'Sí, aprobar',
                    cancelButtonText: 'Cancelar',
                });

                if (res.isConfirmed) {
                    @this.call('approveProveedor', id);
                }
            });

            window.addEventListener('swal:confirm-reject', async (e) => {
                const id = e.detail.id;

                const res = await Swal.fire({
                    title: '¿Rechazar proveedor?',
                    text: 'Se eliminará de la base de datos.',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Sí, eliminar',
                    cancelButtonText: 'Cancelar',
                });

                if (res.isConfirmed) {
                    @this.call('rejectProveedor', id);
                }
            });

            Livewire.on('swal:toast', (payload) => {
                const data = payload?.[0] ?? {};
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    timer: 2500,
                    showConfirmButton: false,
                    icon: data.icon ?? 'success',
                    title: data.title ?? 'Listo',
                });
            });

        });
    </script>
</div>
