<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    <title>@yield('title','Su presupuesto') · Sefar Universal</title>
    <link rel="stylesheet" href="{{ asset('vendor/adminlte/dist/css/adminlte.min.css') }}">
    <link rel="stylesheet" href="{{ asset('css/sefar.css') }}">
    <style>
        body{background:var(--sefar-page);color:var(--sefar-text)}.quote-public-header{background:var(--sefar-primary);border-bottom:3px solid var(--sefar-accent)}.quote-public-brand{max-width:1120px;margin:auto;padding:18px 24px;display:flex;align-items:center;gap:16px;color:#fff}.quote-public-brand img{width:64px;height:64px}.quote-public-brand strong{font-size:18px}.quote-public-brand span{display:block;font-size:12px;color:var(--sefar-accent-light);margin-top:3px}.quote-public-main{max-width:1120px;margin:auto;padding:30px 24px}.quote-public-main h1{font-size:24px;line-height:1.4;margin:0 0 24px}.quote-public-footer{text-align:center;padding:4px 20px 30px;font-size:13px;line-height:1.8;color:var(--sefar-muted)}.quote-public-footer a{color:var(--sefar-primary)}@media(max-width:600px){.quote-public-main{padding:22px 12px}.quote-public-main .qw-panel{padding:20px 16px}.quote-public-brand{padding:14px 16px}.quote-public-brand img{width:52px;height:52px}}
    </style>
    @yield('css')
</head>
<body>
    <header class="quote-public-header"><div class="quote-public-brand"><img src="{{ asset('img/logo2.png') }}" alt="Sefar Universal"><div><strong>@yield('public_brand_title','Su presupuesto personalizado')</strong><span>Especialistas en Derecho Genealogista</span></div></div></header>
    <main class="quote-public-main">@yield('content_header')@yield('content')</main>
    <footer class="quote-public-footer">Atención al Representado<br><a href="mailto:{{ config('app.client_access_support_email','info@sefaruniversal.com') }}">{{ config('app.client_access_support_email','info@sefaruniversal.com') }}</a> · <a href="tel:+34911980993">+34 911 980 993</a></footer>
    <script src="{{ asset('vendor/jquery/jquery.min.js') }}"></script><script src="{{ asset('vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
    @yield('js')
</body>
</html>
