<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="referrer" content="no-referrer"><meta name="robots" content="noindex,nofollow">
    <title>{{ $asset->title }} · Sefar Universal</title>
    <link rel="stylesheet" href="{{ asset('css/sefar.css') }}"><link rel="stylesheet" href="{{ asset('css/crm-capture.css') }}">
</head>
<body class="capture-public">
<main class="capture-public-card">
    <header><img src="{{ asset('img/logo2.png') }}" width="110" alt="Sefar Universal"><span>CONVIERTE TUS ORÍGENES EN DERECHO</span></header>
    <div class="capture-public-content">
        @if(request('success') && $asset->type==='form')
            <h1>Gracias por escribirnos</h1><p>{{ $asset->thank_you ?: 'Hemos recibido tu respuesta. Nuestro equipo te acompañará en el próximo paso.' }}</p>
        @else
            <h1>{{ $asset->title }}</h1><p class="capture-description">{{ $asset->body }}</p>
            @if(!empty($prefilledAnswers))<p class="capture-prefill-notice">Tus datos ya están precargados. Revísalos y completa tu respuesta.</p>@endif
            @if(!empty($validationErrors))
                <div role="alert" class="capture-validation-errors">@foreach($validationErrors as $messages)@foreach($messages as $message)<p>{{ $message }}</p>@endforeach @endforeach</div>
            @endif
            @php
                $parameters=['slug'=>$asset->slug];
                if (!empty($recipientToken)) $parameters['recipient_token']=$recipientToken;
                $answers=isset($submittedAnswers) ? (is_array($submittedAnswers)?$submittedAnswers:[]) : ($prefilledAnswers??[]);
            @endphp
            <form method="POST" target="_top" action="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('crm.capture.submit',now()->addHour(),$parameters) }}">
                <input type="hidden" name="request_id" value="{{ (string)\Illuminate\Support\Str::uuid() }}">
                <div hidden aria-hidden="true"><label>Website<input name="website" autocomplete="off" tabindex="-1"></label></div>
                @foreach($asset->type==='form'?($asset->fields??[]):[] as $field)
                    @php $value=is_scalar($answers[$field['key']]??null)?(string)$answers[$field['key']]:''; @endphp
                    <label class="capture-public-field">{{ $field['label'] }}{{ $field['required']?' *':'' }}
                        @if($field['type']==='textarea')
                            <textarea name="answers[{{ $field['key'] }}]" rows="4" @required($field['required']) maxlength="3000">{{ $value }}</textarea>
                        @elseif($field['type']==='select')
                            <select name="answers[{{ $field['key'] }}]" @required($field['required'])><option value="">Selecciona una opción</option>@foreach($field['options']??[] as $option)<option value="{{ $option }}" @selected($value===(string)$option)>{{ $option }}</option>@endforeach</select>
                        @else
                            <input type="{{ $field['type'] }}" name="answers[{{ $field['key'] }}]" value="{{ $field['type']==='checkbox'?'1':$value }}"
                                @if($field['type']==='checkbox') @checked(in_array($value,['1','yes','on','true'],true)) @else maxlength="300" @endif
                                @required($field['required']) @if($field['key']==='email')autocomplete="email"@elseif($field['key']==='name')autocomplete="name"@elseif($field['key']==='phone')autocomplete="tel"@endif
                                @if($field['type']==='number')step="any"@endif>
                        @endif
                    </label>
                @endforeach
                <x-turnstile :action="$asset->type === 'form' ? 'form_submit' : 'cta_submit'" />
                <button type="submit" class="capture-submit">{{ $asset->button }}</button>
                @if($asset->type==='form')<p class="capture-footnote">El equipo de Sefar Universal utilizará estos datos para atender tu solicitud. <a href="{{ url('/privacy-policy') }}" target="_blank" rel="noopener noreferrer">Privacidad</a></p>@endif
            </form>
        @endif
    </div>
</main>
</body>
</html>
