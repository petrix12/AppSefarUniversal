@extends('adminlte::page')

@section('title', $position->title.' · Indicadores')

@section('content_header')
    <a href="{{ route('organization.index') }}" class="text-muted small"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>Organigrama</a>
    <h1 class="organization-profile-title mt-2">{{ $position->title }}</h1>
    <p class="organization-profile-name mb-1">{{ $position->occupant_name }}</p>
    <p class="text-muted mb-0">{{ $position->department }}
        @if($position->manager) · Reporta a {{ $position->manager->occupant_name }}@endif
        @if($position->secondaryManager) y {{ $position->secondaryManager->occupant_name }}@endif
    </p>
@stop

@section('content')
    @foreach(['success', 'warning'] as $messageType)
        @if(session($messageType))<div class="alert alert-{{ $messageType }}" role="status">{{ session($messageType) }}</div>@endif
    @endforeach
    @if($errors->any())
        <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    @if(!$account)
        <div class="card card-outline card-warning"><div class="card-body">
            <h2 class="h5">{{ $position->is_vacant ? 'Este cargo está vacante' : 'Esta persona necesita una cuenta interna' }}</h2>
            <p class="mb-0">Vincula su cuenta existente en el formulario de abajo. Si todavía no tiene una, un superadmin debe crearla con su correo corporativo y los permisos correspondientes.</p>
            @can('superadmin')
                <a href="{{ route('crm.internal-users.create', ['organization_position' => $position->id]) }}" class="btn btn-primary mt-3">{{ $position->is_vacant ? 'Crear perfil para cubrir la vacante' : 'Crear perfil para '.$position->occupant_name }}</a>
            @endcan
        </div></div>
    @else
        <div class="d-flex align-items-center justify-content-between flex-wrap mb-3">
            <p class="mb-2">Cuenta vinculada: <strong>{{ $account->name }}</strong> <span class="text-muted">{{ $account->email }}</span></p>
            <form method="GET" action="{{ route('organization.show', $position) }}" class="form-inline mb-2">
                <label for="indicatorDays" class="mr-2">Período de actividad en la app</label>
                <select id="indicatorDays" name="days" class="form-control mr-2">
                    @foreach([7, 30, 90] as $option)<option value="{{ $option }}" @selected($days === $option)>Últimos {{ $option }} días</option>@endforeach
                </select>
                <button class="btn btn-outline-primary">Aplicar</button>
            </form>
        </div>
        <p class="small text-muted">{{ $indicators['start']->format('d/m/Y H:i') }} – {{ $indicators['end']->format('d/m/Y H:i') }} · Hora de Caracas. Los estados de tareas y las fuentes externas muestran su situación actual, sin filtro de período.</p>
        <div class="row">
            <div class="col-lg-6 mb-3"><section class="card organization-source"><div class="card-body">
                <h2 class="h5">Ingresos a la app</h2>
                <p class="organization-metric mb-1">{{ $indicators['logins'] ?? 'No disponible' }}</p>
                <p>Inicios de sesión en el período</p>
                <p class="small text-muted mb-1">Último ingreso registrado:
                    {{ $indicators['last_login'] ? \Carbon\Carbon::parse($indicators['last_login'], config('app.timezone'))->timezone('America/Caracas')->format('d/m/Y H:i') : 'Sin registros' }}
                </p>
                <p class="small text-muted mb-0">El registro comienza al activar esta función. No mide tiempo conectado ni recupera ingresos anteriores.</p>
            </div></section></div>
            <div class="col-lg-6 mb-3"><section class="card organization-source"><div class="card-body">
                <h2 class="h5">Tareas asignadas en la app</h2>
                @if($indicators['tasks'] === null)<p>No disponible: fuente de tareas sin instalar.</p>@else
                    <dl class="row mb-1">
                        @foreach(['pending' => 'Pendientes', 'in_progress' => 'En curso', 'completed' => 'Completadas', 'canceled' => 'Canceladas'] as $status => $label)
                            <dt class="col-8">{{ $label }}</dt><dd class="col-4 text-right">{{ $indicators['tasks'][$status] ?? 0 }}</dd>
                        @endforeach
                    </dl>
                @endif
                <p class="mb-1">Completadas en el período: <strong>{{ $indicators['tasks_completed_in_period'] ?? 'No disponible' }}</strong></p>
                <p class="small text-muted">Este conteo comienza al activar el registro de finalizaciones; no reconstruye fechas históricas.</p>
                <p class="small text-muted">Estado actual de todas sus tareas; no representa cuántas se completaron en el período.</p>
                <p class="mb-1">Tarjetas Kanban asignadas: <strong>{{ $indicators['kanban_assigned'] ?? 'No disponible' }}</strong></p>
                <p class="small text-muted mb-0">Kanban todavía no registra una finalización explícita.</p>
            </div></section></div>
            <div class="col-lg-6 mb-3"><section class="card organization-source"><div class="card-body">
                <h2 class="h5">Comunicaciones registradas en la app</h2>
                @if($indicators['activities'] === null)<p>No disponible: fuente de actividades sin instalar.</p>@else
                    <dl class="row mb-1">
                        @foreach(['call' => 'Llamadas', 'email' => 'Correos', 'whatsapp' => 'WhatsApp', 'meeting' => 'Reuniones'] as $type => $label)
                            <dt class="col-8">{{ $label }}</dt><dd class="col-4 text-right">{{ $indicators['activities'][$type] ?? 0 }}</dd>
                        @endforeach
                    </dl>
                @endif
                <p>Mensajes enviados desde Comunicaciones en el período: <strong>{{ $indicators['messages_sent'] ?? 'No disponible' }}</strong></p>
                <p class="small text-muted mb-0">Los mensajes enviados requieren estado de envío confirmado por la App; no confirman lectura o entrega al destinatario. Las actividades CRM son registros separados y pueden referirse al mismo mensaje. Actividades CRM registradas por esta cuenta, según la fecha de la actividad. No confirma entrega de mensajes ni mide redes sociales.</p>
            </div></section></div>
            <div class="col-lg-6 mb-3"><section class="card organization-source"><div class="card-body">
                <h2 class="h5">Ventas y cobros en la app</h2>
                <p>Presupuestos creados en el período: <strong>{{ $indicators['quotes'] === null ? 'No disponible' : array_sum($indicators['quotes']) }}</strong></p>
                <h3 class="h6">Cobros confirmados en el período</h3>
                @if($indicators['payments'] === null)<p>No disponible: fuente de pagos sin instalar.</p>@else
                    @forelse($indicators['payments'] as $payment)
                        <p class="organization-metric">{{ number_format((float) $payment->total, 2, ',', '.') }} {{ $payment->currency }}</p>
                    @empty<p>Sin cobros confirmados registrados.</p>@endforelse
                @endif
                <p class="small text-muted mb-0">Cobros de presupuestos creados por esta cuenta, por fecha de pago y moneda. No se suman con los negocios de HubSpot o Teamleader.</p>
            </div></section></div>
        </div>
        <h2 class="h4 mb-1">Fuentes externas</h2>
        <p class="text-muted">Datos sincronizados disponibles en Sefar, separados por origen. Pueden representar el mismo negocio: no se suman entre sí.</p>
        <div class="row">
            @foreach($externalSources as $source)
                <div class="col-lg-4 mb-3"><section class="card organization-source"><div class="card-body">
                    <h3 class="h5">{{ $source['title'] }}</h3>
                    <p class="small text-muted">{{ $source['status'] }}</p>
                    <dl class="row">
                        @foreach($source['metrics'] as $metric)
                            <dt class="col-8">{{ $metric['label'] }}</dt><dd class="col-4 text-right">{{ $metric['value'] }}</dd>
                        @endforeach
                    </dl>
                    @if($source['updated_at'])<p class="small text-muted">Fecha de referencia del dato: {{ \Carbon\Carbon::parse($source['updated_at'], config('app.timezone'))->timezone('America/Caracas')->format('d/m/Y H:i') }}</p>@endif
                    <p class="small text-muted mb-0">{{ $source['note'] }}</p>
                </div></section></div>
            @endforeach
        </div>
    @endif

    <section class="card mt-3"><div class="card-body">
        <h2 class="h5">Cargo y cuenta del empleado</h2>
        <form method="POST" action="{{ route('organization.update', $position) }}">
            @csrf @method('PATCH')
            <div class="form-row">
                <div class="form-group col-md-4"><label for="positionTitle">Cargo</label><input id="positionTitle" name="title" class="form-control" value="{{ old('title', $position->title) }}" required maxlength="255"></div>
                <div class="form-group col-md-4"><label for="employeeName">Nombre provisional (sin cuenta)</label><input id="employeeName" name="employee_name" class="form-control" value="{{ old('employee_name', $position->employee_name) }}" maxlength="255"><small class="form-text text-muted">Se usa mientras no haya un perfil asociado. Con un perfil, se muestra siempre su nombre actualizado.</small></div>
                <div class="form-group col-md-4"><label for="department">Área</label><input id="department" name="department" class="form-control" value="{{ old('department', $position->department) }}" required maxlength="255"></div>
            </div>
            <div class="form-group">
                <label for="employeeAccount">Cuenta interna</label>
                <select id="employeeAccount" name="user_id" class="form-control">
                    <option value="">Sin perfil asociado</option>
                    @foreach($users as $user)<option value="{{ $user->id }}" @selected((string) old('user_id', $position->user_id) === (string) $user->id)>{{ $user->name }} · {{ $user->email }}</option>@endforeach
                </select>
                <small class="form-text text-muted">Al seleccionar un perfil, su nombre tiene prioridad. Para dejar el cargo vacante, retira el perfil y borra el nombre provisional. La cuenta y su historial se conservan. Cada perfil solo puede ocupar un cargo.</small>
            </div>
            <h3 class="h6">Identidades de empleado en las otras fuentes</h3>
            <p class="small text-muted">Usa los identificadores del usuario o responsable en cada plataforma. Los identificadores de contacto o cliente no corresponden al empleado. Al cambiar la cuenta interna se borran estas asociaciones; guárdala primero y después vincula sus fuentes.</p>
            @if($account?->hubspot_owner_id)
                <p class="small text-muted">La cuenta tiene el propietario HubSpot {{ $account->hubspot_owner_id }} registrado. Confírmalo y guárdalo aquí para atribuirle sus indicadores.</p>
            @endif
            <div class="form-row">
                <div class="form-group col-md-4"><label for="hubspotEmployee">ID de propietario en HubSpot</label><input id="hubspotEmployee" name="hubspot_employee_id" class="form-control" value="{{ old('hubspot_employee_id', $position->hubspot_employee_id) }}" maxlength="64" inputmode="numeric"></div>
                <div class="form-group col-md-4"><label for="mondayEmployee">ID de usuario en Monday</label><input id="mondayEmployee" name="monday_employee_id" class="form-control" value="{{ old('monday_employee_id', $position->monday_employee_id) }}" maxlength="64" inputmode="numeric"></div>
                <div class="form-group col-md-4"><label for="teamleaderEmployee">ID de usuario en Teamleader</label><input id="teamleaderEmployee" name="teamleader_employee_id" class="form-control" value="{{ old('teamleader_employee_id', $position->teamleader_employee_id) }}" maxlength="64"></div>
            </div>
            <button class="btn btn-primary">Guardar cargo y cuenta</button>
            @if(!$position->is_vacant)
                <button class="btn btn-outline-secondary ml-2" name="clear_occupant" value="1">Dejar cargo vacante</button>
                <small class="form-text text-muted">Retira el perfil, el nombre provisional y sus asociaciones externas. La cuenta y su historial se conservan.</small>
            @endif
        </form>
    </div></section>
@stop

@section('css')
    @include('organization.partials.styles')
@stop
