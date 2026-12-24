<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ trans('Contact Form') }}</title>
</head>
<body>
    <p>{{ trans('Ви отримали нове звернення з форми зворотного зв’язку.') }}</p>
    <p>{{ __('forms.email') }}: {{ $email }}</p>
    <p>{{ __('forms.phone') }}: {{ $phone }}</p>
</body>
</html>
