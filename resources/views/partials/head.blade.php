<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="color-scheme" content="light" />
<title>@isset($title){{ __($title) }} · @endisset{{ __('Bildau Product Desk') }}</title>
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="preload" href="{{ asset('fonts/manrope-latin.woff2') }}" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="{{ asset('fonts/fonts.css') }}">
@vite(['resources/css/app.css', 'resources/js/app.js'])
