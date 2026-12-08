@extends('adminlte::page')

@section('title', 'Identidad de los correos')

@section('content_header')
    <div class="d-flex justify-content-between align-items-end flex-wrap">
        <div>
            <h1 class="mb-1">Identidad de los correos</h1>
            <p class="text-muted mb-0">Actualiza los elementos compartidos sin cambiar el contenido ni sus llamadas a la acción.</p>
        </div>
        <span class="text-muted small">Se aplica a los próximos envíos</span>
    </div>
@stop

@section('content')
    @if ($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if (session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif

    <form method="POST" action="{{ route('admin.email-branding.update') }}" id="email-branding-form">
        @csrf
        @method('PUT')
        <div class="row">
            <div class="col-xl-7">
                <div class="card card-outline card-primary">
                    <div class="card-header"><h2 class="card-title">Marca y color</h2></div>
                    <div class="card-body">
                        <div class="form-row">
                            <div class="form-group col-md-4">
                                <label for="primary">Azul principal</label>
                                <input class="form-control" type="color" id="primary" name="primary" value="{{ old('primary', $branding['primary']) }}" required>
                            </div>
                            <div class="form-group col-md-4">
                                <label for="accent">Dorado de acento</label>
                                <input class="form-control" type="color" id="accent" name="accent" value="{{ old('accent', $branding['accent']) }}" required>
                            </div>
                            <div class="form-group col-md-4">
                                <label for="page">Fondo exterior</label>
                                <input class="form-control" type="color" id="page" name="page" value="{{ old('page', $branding['page']) }}" required>
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group col-md-6"><label for="brand_name">Nombre de marca</label><input class="form-control" id="brand_name" name="brand_name" maxlength="80" value="{{ old('brand_name', $branding['brand_name']) }}" required></div>
                            <div class="form-group col-md-6"><label for="logo_width">Ancho del logo (px)</label><input class="form-control" type="number" id="logo_width" name="logo_width" min="80" max="240" value="{{ old('logo_width', $branding['logo_width']) }}" required></div>
                        </div>
                        <div class="form-group mb-0"><label for="logo_url">Logo en URL segura</label><input class="form-control" type="url" id="logo_url" name="logo_url" maxlength="2048" value="{{ old('logo_url', $branding['logo_url']) }}" placeholder="Vacío para usar el logo de la app"><small class="form-text text-muted">Usa una URL HTTPS pública sin parámetros. No pegues enlaces firmados o secretos.</small></div>
                    </div>
                </div>

                <div class="card card-outline card-secondary">
                    <div class="card-header"><h2 class="card-title">Datos de contacto</h2></div>
                    <div class="card-body">
                        <div class="form-group"><label for="support_name">Nombre de atención</label><input class="form-control" id="support_name" name="support_name" maxlength="80" value="{{ old('support_name', $branding['support_name']) }}" required></div>
                        <div class="form-row">
                            <div class="form-group col-md-6"><label for="support_email">Correo de contacto</label><input class="form-control" type="email" id="support_email" name="support_email" maxlength="254" value="{{ old('support_email', $branding['support_email']) }}" required></div>
                            <div class="form-group col-md-6"><label for="support_phone">Teléfono</label><input class="form-control" id="support_phone" name="support_phone" maxlength="32" value="{{ old('support_phone', $branding['support_phone']) }}" required></div>
                        </div>
                        <div class="form-group mb-0"><label for="footer_text">Texto del pie</label><input class="form-control" id="footer_text" name="footer_text" maxlength="160" value="{{ old('footer_text', $branding['footer_text']) }}" required></div>
                    </div>
                </div>
                <div class="d-flex flex-wrap align-items-center mb-3">
                    <button type="submit" class="btn btn-primary mr-2">Guardar identidad</button>
                    <button type="button" class="btn btn-outline-secondary" id="email-branding-preview">Vista previa</button>
                    <span class="small text-muted ml-3" id="email-branding-status" role="status" aria-live="polite"></span>
                </div>
            </div>

            <div class="col-xl-5">
                <div class="card card-outline card-info">
                    <div class="card-header"><h2 class="card-title">Vista previa</h2></div>
                    <div class="card-body bg-light p-2">
                        <iframe title="Vista previa del correo" id="email-branding-frame" class="w-100 border-0 bg-white" style="min-height:620px" sandbox></iframe>
                    </div>
                    <div class="card-footer small text-muted">El ejemplo se genera en esta pantalla. No se guarda ni se envía.</div>
                </div>
            </div>
        </div>
    </form>
@stop

@section('js')
<script>
(() => {
    const form = document.getElementById('email-branding-form');
    const button = document.getElementById('email-branding-preview');
    const frame = document.getElementById('email-branding-frame');
    const status = document.getElementById('email-branding-status');
    button.addEventListener('click', async () => {
        button.disabled = true;
        status.textContent = 'Generando vista previa…';
        try {
            const previewData = new FormData(form);
            previewData.delete('_method');
            const response = await fetch(@json(route('admin.email-branding.preview')), {
                method: 'POST', headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': form.querySelector('[name="_token"]').value},
                body: previewData
            });
            const payload = await response.json();
            if (!response.ok) {
                const validationMessage = Object.values(payload.errors || {}).flat()[0];
                throw new Error(validationMessage || 'No se pudo generar la vista previa. Inténtalo de nuevo.');
            }
            frame.srcdoc = payload.html;
            status.textContent = 'Vista previa actualizada.';
        } catch (error) {
            status.textContent = error.message || 'No se pudo generar la vista previa.';
        } finally {
            button.disabled = false;
        }
    });
})();
</script>
@stop
