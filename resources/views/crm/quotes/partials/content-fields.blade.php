<div class="row">
@foreach($contentFields as $key=>$label)
    <div class="form-group {{ in_array($key,['headline','subtitle','email_subject','scope','unit_price','item_description']) ? 'col-md-6' : 'col-12' }}">
        <label for="quote-content-{{ $key }}">{{ $label }}</label>
        @if($key==='layout')
            <select id="quote-content-layout" name="content[layout]" class="form-control"><option value="strategy_spain" @selected(old('content.layout',$content['layout']??'strategy_spain')==='strategy_spain')>Estrategia España</option><option value="audit_portugal" @selected(old('content.layout',$content['layout']??'')==='audit_portugal')>Auditoría Portugal</option><option value="sefardi_2026" @selected(old('content.layout',$content['layout']??'')==='sefardi_2026')>Carta de Naturaleza sefardí · oferta 2026</option><option value="sefardi_general" @selected(old('content.layout',$content['layout']??'')==='sefardi_general')>Carta de Naturaleza sefardí · sin oferta</option></select>
        @elseif(in_array($key,['service_name','validity_days','headline','subtitle','email_subject','scope','unit_price','item_description','intro_title','benefits_title']))
            <input id="quote-content-{{ $key }}" name="content[{{ $key }}]" class="form-control" value="{{ old('content.'.$key,$content[$key]??'') }}" {{ $key==='unit_price'?'type=number min=0 step=0.01':'' }}>
        @else
            <textarea id="quote-content-{{ $key }}" name="content[{{ $key }}]" class="form-control" rows="{{ $key==='email_body'?12:(in_array($key,['benefits','introduction','conditions'])?5:3) }}">{{ old('content.'.$key,$content[$key]??'') }}</textarea>
            @if($key==='email_body')<small class="form-text text-muted">Puede usar **negrita**, *cursiva*, títulos con ## y listas con «- ». Las fases y las preguntas se destacan automáticamente. La fotografía y el diseño se aplican según el servicio.</small>@endif
            @if($key==='email_body')@include('components.email-capture-picker',['target'=>'#quote-content-email_body'])@endif
        @endif
        @error('content.'.$key)<small class="text-danger">{{ $message }}</small>@enderror
    </div>
@endforeach
</div>
<p class="small text-muted">En el correo puedes usar @{{nombre}}, @{{servicio}}, @{{numero}} y @{{total}}. El botón Pagar ahora se añade automáticamente con el importe del presupuesto.</p>
