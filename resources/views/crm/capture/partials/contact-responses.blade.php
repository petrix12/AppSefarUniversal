@once
<style>
    .capture-response{border:1px solid var(--sefar-border,#dce6ea);border-radius:12px;margin-bottom:14px;background:var(--sefar-card-bg,#fff);color:var(--sefar-text,#093143);overflow:hidden}
    .capture-response summary{cursor:pointer;padding:18px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;list-style:none}
    .capture-response summary:focus-visible{outline:2px solid #a17f48;outline-offset:-3px}.capture-response summary::-webkit-details-marker{display:none}
    .capture-response-heading{display:block;font-size:16px}.capture-response-hint{display:block;font-size:12px;color:var(--sefar-muted,#657983);margin-top:4px}
    .capture-response time{font-size:13px}.capture-response dl{margin:0;padding:0 18px 18px;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:16px}
    .capture-response dt{font-size:12px;color:var(--sefar-muted,#657983);margin-bottom:5px}.capture-response dd{margin:0;white-space:pre-wrap;overflow-wrap:anywhere;font-size:15px}
    .dark-mode .capture-response{background:#071522;border-color:#294352;color:#e6f0f3}.dark-mode .capture-response dt,.dark-mode .capture-response-hint{color:#a7bdc8}
</style>
@endonce
@forelse($events as $event)
    <details class="capture-response" id="capture-response-{{ $event->id }}" @if($loop->first)open @endif>
        <summary><span><strong class="capture-response-heading">{{ $event->asset?->name ?: 'Formulario recibido' }}</strong><span class="capture-response-hint">Respuesta #{{ $event->id }} · Ver respuestas <span aria-hidden="true">⌄</span></span></span><time datetime="{{ $event->created_at->toIso8601String() }}">{{ $event->created_at->timezone('America/Caracas')->format('d/m/Y H:i') }}</time></summary>
        <dl>
            @foreach($event->data as $key=>$value)
                @php $field=collect($event->field_snapshot??[])->firstWhere('key',$key); @endphp
                <div><dt>{{ $field['label']??$key }}</dt><dd>{{ ($field['type']??null)==='checkbox' ? ($value?'Sí':'No') : (is_scalar($value)?$value:json_encode($value,JSON_UNESCAPED_UNICODE)) }}</dd></div>
            @endforeach
        </dl>
    </details>
@empty
    <p class="text-muted mb-0">Todavía no hay formularios recibidos de este contacto.</p>
@endforelse
