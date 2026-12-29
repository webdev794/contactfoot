{{--
    B130: a plain browser page load refused by a rate limit (e.g. "Compare players" reloaded more than 60 times in a
    minute; picker changes are Inertia visits and get the RequestNotice instead, bootstrap/app.php). Laravel's own page
    was English only. The limiter runs before the SetLocale middleware, so the language is chosen here the same way
    (SetLocale::detect: cookie, account, browser, French).
    The texts are copies of errors.too_many_requests and coming_soon.back from packages/shared/src/i18n/locales (the
    release ships backend/ only): RateLimitTest checks that they still match. Inline styles: no build needed.
--}}
@php
    $texts = [
        'fr' => ['message' => 'Trop d\'actions en peu de temps. Patientez une minute, puis réessayez.', 'home' => 'Retour à l\'accueil'],
        'en' => ['message' => 'Too many actions in a short time. Please wait a minute, then try again.', 'home' => 'Back to home'],
        'es' => ['message' => 'Demasiadas acciones en poco tiempo. Espera un minuto y vuelve a intentarlo.', 'home' => 'Volver al inicio'],
        'pt' => ['message' => 'Demasiadas ações em pouco tempo. Aguarde um minuto e tente de novo.', 'home' => 'Voltar ao início'],
        'de' => ['message' => 'Zu viele Aktionen in kurzer Zeit. Bitte warten Sie eine Minute und versuchen Sie es dann erneut.', 'home' => 'Zurück zur Startseite'],
        'ru' => ['message' => 'Слишком много действий за короткое время. Подождите минуту и попробуйте снова.', 'home' => 'На главную'],
        'zh' => ['message' => '短时间内操作过多。请等待一分钟后再试。', 'home' => '返回首页'],
        'ar' => ['message' => 'إجراءات كثيرة في وقت قصير. انتظر دقيقة ثم حاول مرة أخرى.', 'home' => 'العودة إلى الرئيسية'],
    ];
    $locale = \App\Http\Middleware\SetLocale::detect(request());
    $text = $texts[$locale] ?? $texts[\App\Http\Middleware\SetLocale::DEFAULT];
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ \App\Http\Middleware\SetLocale::dir($locale) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        @include('partials.favicon')
        <title>{{ config('app.name', 'ContactFoot') }}</title>
        <style>
            body { margin: 0; min-height: 100vh; background: #f4f7f5; color: #10201a; font-family: Barlow, 'Noto Sans', 'Noto Sans Arabic', 'Noto Sans SC', ui-sans-serif, system-ui, sans-serif; }
            header { background: #0b5d3b; padding: 10px max(4vw, 16px); }
            header img { display: block; height: 32px; width: auto; max-width: 100%; border-radius: 8px; }
            main { box-sizing: border-box; max-width: 34rem; margin: 12vh auto 0; padding: 0 16px; }
            .card { background: #fff; border: 1px solid #dfe8e2; border-radius: 14px; padding: 24px 20px; text-align: center; }
            .card p { margin: 0 0 20px; font-size: 18px; line-height: 1.5; font-weight: 600; }
            .card a { display: inline-block; min-height: 44px; box-sizing: border-box; padding: 11px 20px; border-radius: 10px; background: #0f7349; color: #fff; font-weight: 700; text-decoration: none; }
            .card a:focus-visible { outline: 3px solid #ffc531; outline-offset: 3px; }
        </style>
    </head>
    <body>
        <header><img src="{{ asset('images/contactfoot-logo.webp') }}" alt="{{ config('app.name', 'ContactFoot') }}" width="226" height="40"></header>
        <main>
            <div class="card">
                <p role="alert">{{ $text['message'] }}</p>
                <a href="{{ url('/') }}">{{ $text['home'] }}</a>
            </div>
        </main>
    </body>
</html>
