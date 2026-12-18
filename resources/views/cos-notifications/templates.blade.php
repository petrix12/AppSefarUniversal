@extends('adminlte::page')

@section('title', 'Plantillas de estatus COS')
@section('content_header')
    <div class="d-flex flex-wrap justify-content-between align-items-center">
        <div><h1 class="mb-0"><i class="fas fa-envelope-open-text text-primary mr-2"></i>Correos de estatus COS</h1><small class="text-muted">Diseña mensajes automáticos para los cambios de estatus del proceso.</small></div>
        <a class="btn btn-outline-secondary mt-2 mt-sm-0" href="{{ route('cos-notifications.history') }}"><i class="fas fa-history mr-1"></i>Historial</a>
    </div>
@stop

@section('content')
    @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif

    <div class="card card-outline card-primary">
        <div class="card-header"><h2 class="card-title"><i class="fas fa-wand-magic-sparkles mr-1"></i>Crear un borrador</h2></div>
        <div class="card-body">
            <div class="form-row align-items-end">
                <div class="form-group col-lg-7"><label for="cos-ai-brief">Qué debe comunicar</label><textarea id="cos-ai-brief" class="form-control" rows="2" maxlength="4000" placeholder="Describe el objetivo del correo para este alcance."></textarea></div>
                <div class="form-group col-lg-3"><label for="cos-ai-images">Imágenes opcionales</label><input type="file" id="cos-ai-images" class="form-control-file" accept="image/jpeg,image/png,image/gif" multiple><small class="form-text text-muted">Hasta cuatro imágenes cargadas por la biblioteca de Marketing.</small></div>
                <div class="form-group col-lg-2"><button type="button" id="cos-ai-generate" class="btn btn-primary btn-block"><i class="fas fa-magic mr-1"></i>Generar</button></div>
            </div>
            <div id="cos-ai-image-list" class="small" aria-live="polite"></div>
            <p class="small text-muted mb-0 mt-2" id="cos-ai-status" role="status">La generación usa el nombre del proceso y la fase seleccionados; revisa el contenido antes de guardarlo.</p>
        </div>
    </div>

    <form method="POST" action="{{ $editingTemplate ? route('cos-notifications.templates.update', $editingTemplate) : route('cos-notifications.templates.store') }}" id="template-builder-form">
        @csrf @if($editingTemplate) @method('PUT') @endif
        <input type="hidden" name="body_html" id="template-body-html" value="{{ old('body_html') }}">
        <div class="row">
            <div class="col-xl-3">
                <div class="card card-outline card-primary"><div class="card-header"><h3 class="card-title"><i class="fas fa-cubes mr-1"></i>Bloques</h3></div><div class="card-body">
                    <p class="text-muted small">Arrastra un bloque al lienzo o pulsa para añadirlo.</p>
                    <div class="template-builder-blocks">
                        <button type="button" class="template-builder-palette" draggable="true" data-block="hero"><i class="fas fa-star"></i><span>Portada</span></button>
                        <button type="button" class="template-builder-palette" draggable="true" data-block="heading"><i class="fas fa-heading"></i><span>Título</span></button>
                        <button type="button" class="template-builder-palette" draggable="true" data-block="text"><i class="fas fa-align-left"></i><span>Texto</span></button>
                        <button type="button" class="template-builder-palette" draggable="true" data-block="button"><i class="fas fa-mouse-pointer"></i><span>Botón</span></button>
                        <button type="button" class="template-builder-palette" draggable="true" data-block="image"><i class="far fa-image"></i><span>Imagen</span></button>
                        <button type="button" class="template-builder-palette" draggable="true" data-block="columns"><i class="fas fa-columns"></i><span>Dos columnas</span></button>
                        <button type="button" class="template-builder-palette" draggable="true" data-block="highlight"><i class="fas fa-quote-left"></i><span>Destacado</span></button>
                        <button type="button" class="template-builder-palette" draggable="true" data-block="divider"><i class="fas fa-minus"></i><span>Separador</span></button>
                        <button type="button" class="template-builder-palette" draggable="true" data-block="spacer"><i class="fas fa-arrows-alt-v"></i><span>Espacio</span></button>
                        <button type="button" class="template-builder-palette" draggable="true" data-block="footer"><i class="far fa-address-card"></i><span>Firma</span></button>
                    </div>
                    @include('components.email-capture-picker',['mode'=>'visual'])
                </div></div>
                <div class="card card-outline card-secondary"><div class="card-header"><h3 class="card-title"><i class="fas fa-magic mr-1"></i>Variables</h3></div><div class="card-body">
                    <p class="text-muted small">Selecciona un texto y añade una variable.</p><div class="template-builder-variables">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-variable="@{{first_name}}">Nombre</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-variable="@{{last_name}}">Apellido</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-variable="@{{full_name}}">Nombre completo</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-variable="@{{process_name}}">Proceso</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-variable="@{{phase_name}}">Fase</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-variable="@{{status_name}}">Estatus</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-variable="@{{previous_status}}">Estatus anterior</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-variable="@{{description}}">Descripción</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-variable="@{{cos_url}}">Enlace al proceso</button>
                    </div>
                </div></div>
            </div>

            <div class="col-xl-6">
                <div class="card card-outline card-primary">
                    <div class="card-header template-builder-toolbar"><h3 class="card-title"><i class="fas fa-pen-ruler mr-1"></i>Lienzo</h3><div class="card-tools">
                        <span class="text-muted small mr-2" id="template-builder-count">0 bloques</span>
                        <div class="btn-group btn-group-sm mr-1"><button type="button" class="btn btn-outline-secondary active" data-device="desktop" title="Vista de escritorio"><i class="fas fa-desktop"></i></button><button type="button" class="btn btn-outline-secondary" data-device="mobile" title="Vista móvil"><i class="fas fa-mobile-alt"></i></button></div>
                        <button type="button" class="btn btn-outline-secondary btn-sm mr-1" id="template-builder-preview"><i class="far fa-eye mr-1"></i>Vista previa</button>
                        <button type="button" class="btn btn-outline-danger btn-sm" id="template-builder-reset"><i class="fas fa-redo mr-1"></i>Reiniciar</button>
                    </div></div>
                    <div class="card-body template-builder-workspace"><div class="template-builder-dropzone" id="template-builder-canvas" aria-label="Lienzo de diseño de correo COS"></div></div>
                    <div class="card-footer text-muted small"><i class="fas fa-grip-vertical mr-1"></i>Haz clic para editar. Arrastra los bloques para cambiar su orden.</div>
                </div>
                <div class="card d-none" id="template-builder-preview-card"><div class="card-header"><h3 class="card-title"><i class="far fa-eye mr-1"></i>Vista previa del correo</h3><div class="card-tools"><button type="button" class="btn btn-tool" data-dismiss-preview title="Cerrar"><i class="fas fa-times"></i></button></div></div><div class="card-body bg-light p-3"><iframe title="Vista previa de plantilla" id="template-builder-preview-frame" class="template-builder-preview-frame" sandbox></iframe></div></div>
            </div>

            <div class="col-xl-3">
                <div class="card card-outline card-warning"><div class="card-header"><h3 class="card-title"><i class="fas fa-font mr-1"></i>Estilo</h3></div><div class="card-body">
                    <label for="template-builder-global-text-color" class="mb-1">Color de todos los textos</label><div class="input-group"><input type="color" class="form-control" id="template-builder-global-text-color" value="#093143" aria-label="Color global de textos"><div class="input-group-append"><button type="button" class="btn btn-warning" id="template-builder-apply-text-color">Aplicar</button></div></div>
                </div></div>
                <div class="card card-outline card-info"><div class="card-header"><h3 class="card-title"><i class="fas fa-sliders-h mr-1"></i>Bloque seleccionado</h3></div><div class="card-body" id="template-builder-inspector"><p class="text-muted mb-0">Selecciona un bloque para cambiar estilo, enlace o imagen.</p></div><div class="card-footer d-none" id="template-builder-block-actions"><button type="button" class="btn btn-outline-secondary btn-sm" id="template-builder-duplicate">Duplicar</button><button type="button" class="btn btn-outline-danger btn-sm float-right" id="template-builder-delete">Eliminar</button></div></div>
                <div class="card card-outline card-secondary"><div class="card-header"><h3 class="card-title"><i class="fas fa-file-import mr-1"></i>Importar HTML</h3></div><div class="card-body"><textarea id="template-builder-source" class="form-control font-monospace" rows="6" placeholder="Pega aquí el HTML del correo"></textarea><button type="button" class="btn btn-outline-secondary btn-sm mt-2" id="template-builder-load-source">Cargar HTML</button></div></div>
                <div class="card card-outline card-success"><div class="card-header"><h3 class="card-title"><i class="far fa-save mr-1"></i>Guardar plantilla</h3></div><div class="card-body">
                    <div class="form-group"><label for="scope_key">Alcance COS</label><select class="form-control" name="scope_key" id="scope_key" required>
                        @foreach($scopeLabels as $key => $label)<option value="{{ $key }}" @selected(old('scope_key', $editingTemplate?->scope_key) === $key)>{{ $label }}</option>@endforeach
                    </select>@if($editingTemplate)<small class="form-text text-muted">Cambiar el alcance mueve esta plantilla; el destino debe estar libre.</small>@endif</div>
                    <div class="form-group"><label for="template-subject">Asunto</label><input class="form-control" id="template-subject" name="subject" maxlength="255" required value="{{ old('subject',$editingTemplate?->subject) }}"></div>
                    <div class="form-group"><label for="body_text">Texto plano (opcional)</label><textarea class="form-control" id="body_text" name="body_text" rows="3">{{ old('body_text',$editingTemplate?->body_text) }}</textarea></div>
                    <div class="custom-control custom-checkbox"><input type="checkbox" class="custom-control-input" id="enabled" name="enabled" value="1" @checked(old('enabled',$editingTemplate?->enabled ?? true))><label class="custom-control-label" for="enabled">Plantilla activa</label></div>
                </div><div class="card-footer text-right"><button class="btn btn-success"><i class="fas fa-save mr-1"></i>Guardar</button></div></div>
            </div>
        </div>
    </form>

    <div class="card card-outline card-secondary"><div class="card-header"><h3 class="card-title"><i class="far fa-folder-open mr-1"></i>Plantillas guardadas</h3></div><div class="card-body p-0 table-responsive"><table class="table table-hover mb-0"><thead><tr><th>Alcance</th><th>Asunto</th><th>Estado</th><th></th></tr></thead><tbody>
        @forelse($templates as $template)<tr><td>{{ $scopeLabels[$template->scope_key] ?? 'Definición retirada del COS' }}</td><td>{{ $template->subject }}</td><td>{{ $template->enabled ? 'Activa' : 'Inactiva' }}</td><td><a class="btn btn-sm btn-outline-primary" href="{{ route('cos-notifications.templates.edit',$template) }}">Editar</a></td></tr>@empty<tr><td colspan="4" class="text-center text-muted py-4">Todavía no hay plantillas guardadas.</td></tr>@endforelse
    </tbody></table></div></div>
@stop

@section('css')<link rel="stylesheet" href="{{ asset('css/marketing-template-builder.css') }}?v={{ filemtime(public_path('css/marketing-template-builder.css')) }}">@stop
@section('js')
<script>window.sefarMarketingTemplateBuilder={cosTemplate:true,initialHtml:@json(old('body_html',$editingTemplate?->body_html)),logoUrl:@json(asset('img/logo2.png')),appUrl:@json(config('app.url')),imageUploadUrl:@json(route('marketing.templates.images.store')),generateUrl:@json(route('cos-notifications.templates.generate')),theme:@json(app(\App\Services\AppEmailTheme::class)->colors()),csrfToken:@json(csrf_token())};</script>
<script src="{{ asset('js/marketing-template-builder.js') }}?v={{ filemtime(public_path('js/marketing-template-builder.js')) }}"></script>
@stop
