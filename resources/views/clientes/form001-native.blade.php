@extends('adminlte::page')

@section('title', 'Formulario 001')
@section('content_header')<h1>Formulario 001</h1>@stop
@section('content')
<div data-role-ai-private><div class="container-fluid py-4">
    <div class="row justify-content-center"><div class="col-lg-10 col-xl-9">
        <div class="card card-outline card-primary shadow-sm">
            <div class="card-header"><h1 class="h4 mb-0">{{ $form['title'] }}</h1></div>
            <div class="card-body">
                <p class="text-muted">Completa la información del servicio {{ $form['service'] }}. El correo se toma de tu perfil: <strong>{{ auth()->user()->email }}</strong>.</p>
                @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
                @if($existing)<div class="alert alert-info">Ya hay un envío recibido y pendiente de validación. Puedes enviar una nueva entrega si necesitas actualizar la información.</div>@endif
                @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                @if(count($forms) > 1)
                    <div class="form-group"><label for="form-choice">Servicio</label><select id="form-choice" class="form-control" onchange="window.location=this.value"><option value="">Selecciona un formulario</option>@foreach($forms as $available)<option value="{{ route('clientes.form001-native', ['form_id' => $available['form_id']]) }}" @selected($available['form_id'] === $form['form_id'])>{{ $available['service'] }}</option>@endforeach</select></div>
                @endif
                <form method="POST" action="{{ route('clientes.form001-native.store') }}" enctype="multipart/form-data" id="native-form001">
                    @csrf
                    @php
                        $previousKey=old('idempotency_key');
                        $submissionKey=is_string($previousKey) && \Illuminate\Support\Str::isUuid($previousKey)?$previousKey:(string)\Illuminate\Support\Str::uuid();
                        $previousHash=old('schema_hash');
                        $submissionHash=is_string($previousHash) && preg_match('/^[a-f0-9]{64}$/D',$previousHash)?$previousHash:$form['schema_hash'];
                    @endphp
                    <input type="hidden" name="form_id" value="{{ $form['form_id'] }}">
                    <input type="hidden" name="idempotency_key" value="{{ $submissionKey }}">
                    <input type="hidden" name="schema_hash" value="{{ $submissionHash }}">
                    @php
                        $dependencyMap = [];
                        foreach ($form['fields'] as $parentName => $parentField) {
                            foreach ($parentField['dependentFieldFilters'] ?? [] as $dep) {
                                $childName = $dep['dependentFormField']['name'] ?? null;
                                if ($childName) {
                                    $dependencyMap[$childName][] = ['parent' => $parentName, 'values' => collect($dep['filters'] ?? [])->flatMap(fn($filter) => $filter['strValues'] ?? [])->values()->all()];
                                }
                            }
                        }
                    @endphp
                    @foreach($form['fields'] as $name => $field)
                        @continue(!empty($field['hidden']) || in_array($name, ['email']))
                        @php
                            $label = trim(strip_tags(html_entity_decode($field['label'] ?? $name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                            $description = trim(strip_tags(html_entity_decode($field['description'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                            $type = $field['fieldType'] ?? 'text';
                            $deps = $dependencyMap[$name] ?? [];
                            $depJson = json_encode($deps, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
                            $required = !empty($field['required']);
                            $previousValue=old('responses.'.$name,$field['defaultValue']??'');
                            $scalarValue=is_scalar($previousValue)?(string)$previousValue:'';
                            $selectedValues=is_array($previousValue)?array_filter($previousValue,'is_string'):[$scalarValue];
                        @endphp
                        <div class="form-group native-form001-field" data-field="{{ $name }}" data-deps="{{ $depJson }}" @if($deps) hidden @endif>
                            <label for="field-{{ $name }}">{{ $label }} @if($required)<span class="text-danger">*</span>@endif</label>
                            @if($description)<small class="form-text text-muted mb-2">{{ $description }}</small>@endif
                            @if($type === 'file')
                                <input id="field-{{ $name }}" class="form-control-file" type="file" name="uploads[{{ $name }}]" accept=".pdf,.jpg,.jpeg,.png" @required($required)>
                                <small class="form-text text-muted">PDF, JPG o PNG. Máximo 10 MB.</small>
                            @elseif(in_array($type, ['select', 'radio', 'checkbox', 'booleancheckbox'], true))
                                @if($type === 'select')<select id="field-{{ $name }}" class="form-control" name="responses[{{ $name }}]" @required($required)><option value="">Selecciona</option>@foreach($field['options'] ?? [] as $option)<option value="{{ $option['value'] ?? '' }}" @selected(old('responses.'.$name, $field['defaultValue'] ?? '') === ($option['value'] ?? null))>{{ $option['label'] ?? $option['value'] ?? '' }}</option>@endforeach</select>
                                @else
                                    @foreach($field['options'] ?? [] as $i => $option)
                                        @php $inputType = $type === 'checkbox' ? 'checkbox' : 'radio'; $inputName = $inputType === 'checkbox' ? "responses[$name][]" : "responses[$name]"; @endphp
                                        <div class="form-check"><input class="form-check-input" id="field-{{ $name }}-{{ $i }}" type="{{ $inputType }}" name="{{ $inputName }}" value="{{ $option['value'] ?? '' }}" @checked(in_array((string)($option['value']??''),$selectedValues,true)) @required($required && $inputType === 'radio')><label class="form-check-label" for="field-{{ $name }}-{{ $i }}">{{ $option['label'] ?? $option['value'] ?? '' }}</label></div>
                                    @endforeach
                                @endif
                            @else
                                @php $inputType = $type === 'date' ? 'date' : (($type === 'number' || $type === 'phonenumber') ? 'text' : 'text'); @endphp
                                <input id="field-{{ $name }}" class="form-control" type="{{ $inputType }}" name="responses[{{ $name }}]" value="{{ $scalarValue }}" maxlength="5000" @required($required)>
                            @endif
                        </div>
                    @endforeach
                    <button type="submit" class="btn btn-primary">Enviar formulario</button>
                </form>
                <script>
                (() => {
                    const fields = [...document.querySelectorAll('.native-form001-field')];
                    const fixedValues = @json($form['fixed_values']??[]);
                    const update = () => fields.forEach((container) => {
                        const deps = JSON.parse(container.dataset.deps || '[]');
                        if (!deps.length) return;
                        const shown = deps.some((dep) => {
                            if(Object.prototype.hasOwnProperty.call(fixedValues,dep.parent)) return dep.values.includes(String(fixedValues[dep.parent]));
                            const parent = document.querySelector(`[name="responses[${CSS.escape(dep.parent)}]"]`) || document.querySelector(`[name="responses[${CSS.escape(dep.parent)}][]"]`);
                            if (!parent || parent.disabled || parent.closest('.native-form001-field')?.hidden) return false;
                            const selected = [...document.querySelectorAll(`[name="responses[${CSS.escape(dep.parent)}]"], [name="responses[${CSS.escape(dep.parent)}][]"]`)].filter((el) => el.checked || el.tagName === 'SELECT').flatMap((el) => el.tagName === 'SELECT' ? [el.value] : [el.value]);
                            return selected.some((value) => dep.values.includes(value));
                        });
                        container.hidden = !shown;
                        container.querySelectorAll('input, select, textarea').forEach((input) => { input.disabled = !shown; });
                    });
                    document.getElementById('native-form001')?.addEventListener('change', update);
                    update();
                })();
                </script>
            </div>
        </div>
    </div></div>
</div></div>
@stop
