<div class="qw-service-picker">
    <label for="quote-service-search" class="sr-only">Buscar servicio</label>
    <div class="qw-search"><i class="fas fa-search" aria-hidden="true"></i><input id="quote-service-search" type="search" class="form-control" placeholder="Buscar un servicio…" autocomplete="off"></div>
    <fieldset class="qw-service-fieldset"><legend class="sr-only">Servicio presupuestado</legend><div class="qw-service-grid" id="quote-service-grid">
        @foreach($services as $service)
        @php($choice=$presets->get($service->id))
        <label class="qw-service-card {{ (string)$selectedService===(string)$service->id?'is-selected':'' }}" data-service-name="{{ $choice['name']??$service->nombre }} {{ $service->nombre }}">
            <input type="radio" class="sr-only" name="servicio_id" value="{{ $service->id }}" @checked((string)$selectedService===(string)$service->id) required>
            <span class="qw-service-icon"><i class="fas {{ ($choice['content']['layout']??'')==='audit_portugal'?'fa-search-plus':'fa-landmark' }}" aria-hidden="true"></i></span>
            <span class="qw-service-name">{{ $choice['name']??$service->nombre }}</span>
            <span class="qw-service-price">{{ number_format((float)($choice['content']['unit_price']??$service->currentPrice()),2,',','.') }} {{ $choice['currency']??'EUR' }}</span>
            <span class="qw-service-tag"><i class="fas fa-check-circle" aria-hidden="true"></i> {{ $choice['template_id']?'Plantilla del servicio':'Plantilla base' }}</span>
        </label>
        @endforeach
    </div></fieldset>
    <p class="qw-empty" id="quote-service-empty" hidden>No hay servicios que coincidan con la búsqueda.</p>
    <input type="hidden" id="quote-template-id" name="template_id" value="{{ old('template_id',$templateId??null) }}">
</div>
