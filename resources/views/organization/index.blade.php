@extends('adminlte::page')

@section('title', 'Organigrama e indicadores')

@section('content_header')
    <h1 class="organization-heading">Organigrama de Sefar Universal</h1>
    <p class="text-muted mb-0">Cargos, equipos e indicadores de cada empleado.</p>
@stop

@section('content')
    <div class="organization-summary d-flex justify-content-between align-items-center flex-wrap mb-3">
        <div><strong>{{ $linkedCount }} de {{ $occupiedCount }}</strong> empleados con perfil asociado · {{ $vacancyCount }} {{ $vacancyCount === 1 ? 'cargo vacante' : 'cargos vacantes' }}
            <span class="d-block text-muted small">{{ $occupiedCount - $linkedCount }} pendientes de vincular. Selecciona un cargo para ver sus indicadores, vincular un perfil o cubrir una vacante.</span>
        </div>
        @can('superadmin')
            <a href="{{ route('crm.internal-users.index') }}" class="btn btn-outline-secondary mt-2">Usuarios internos</a>
        @endcan
    </div>
    <p class="small text-muted">Azul: liderazgo · Dorado: equipo · Violeta: vacante · Ventas y ATC reportan a Administración y Comunicaciones.</p>
    <div class="organization-zoom d-none d-md-flex align-items-center flex-wrap mb-2">
        <button type="button" id="organizationFit" class="btn btn-sm btn-outline-secondary mr-3">Vista completa</button>
        <label for="organizationZoom" class="small mb-0 mr-2">Ampliación</label>
        <input id="organizationZoom" type="range" min="30" max="125" step="1" value="100" class="mr-2" aria-label="Ampliación del organigrama">
        <output id="organizationZoomValue" for="organizationZoom" class="small mr-3">100%</output>
        <button type="button" id="organizationActual" class="btn btn-sm btn-outline-secondary">Tamaño legible</button>
    </div>
    <div class="organization-scroll" tabindex="0" role="region" aria-label="Organigrama. En pantallas grandes puedes desplazarte horizontalmente para recorrer las áreas.">
        <div class="organization-stage">
        <div class="organization-canvas">
            @foreach($children->get('root', collect()) as $root)
                <div class="organization-root">
                    @include('organization.partials.person', ['position' => $root, 'leadership' => true])
                </div>
                <div class="organization-branches" aria-label="Reportes directos a {{ $root->occupant_name }}">
                    @foreach($children->get($root->id, collect()) as $leader)
                        <section class="organization-branch" aria-label="{{ $leader->department }}">
                            <h2 class="organization-department">{{ $leader->department }}</h2>
                            @include('organization.partials.person', ['position' => $leader, 'leadership' => true])
                            @include('organization.partials.team', ['parent' => $leader, 'children' => $children])
                        </section>
                    @endforeach
                </div>
            @endforeach
        </div>
        </div>
    </div>
    <p class="small text-muted mt-3">Contraloría reporta directamente a Presidencia, al mismo nivel que los demás líderes de área.</p>
    @can('tasks.view')
        <a href="{{ route('kanban.org-chart') }}" class="small">Administrar supervisión y acceso a tableros</a>
    @endcan
@stop

@section('css')
    @include('organization.partials.styles')
@stop

@section('js')
    <script>
        (() => {
            const viewport = document.querySelector('.organization-scroll');
            const stage = document.querySelector('.organization-stage');
            const canvas = document.querySelector('.organization-canvas');
            const slider = document.getElementById('organizationZoom');
            const value = document.getElementById('organizationZoomValue');
            const mobile = window.matchMedia('(max-width: 767px)');
            let fit = true;
            const apply = (percent) => {
                if (mobile.matches) {
                    canvas.style.transform = '';
                    stage.style.width = stage.style.height = '';
                    return;
                }
                const scale = percent / 100;
                canvas.style.transform = `scale(${scale})`;
                stage.style.width = `${canvas.offsetWidth * scale}px`;
                stage.style.height = `${canvas.offsetHeight * scale}px`;
                slider.value = percent;
                value.textContent = `${percent}%`;
            };
            const fitChart = () => {
                const style = getComputedStyle(viewport);
                const available = viewport.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
                apply(Math.max(30, Math.min(100, Math.floor(available / canvas.offsetWidth * 100))));
            };
            slider.addEventListener('input', () => { fit = false; apply(Number(slider.value)); });
            document.getElementById('organizationFit').addEventListener('click', () => { fit = true; fitChart(); viewport.scrollLeft = 0; });
            document.getElementById('organizationActual').addEventListener('click', () => { fit = false; apply(100); });
            new ResizeObserver(() => { if (mobile.matches || fit) fitChart(); else apply(Number(slider.value)); }).observe(viewport);
            document.fonts.ready.then(fitChart);
        })();
    </script>
@stop
