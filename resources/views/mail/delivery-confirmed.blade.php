{{-- Emails are always light (like printouts and exports); mail clients ignore the app's CSS variables. --}}
@php($c = \App\Support\Palette::light())
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $note['subject'] }}</title>
</head>
<body style="margin:0;padding:24px 16px;background:{{ $c["surface"] }};color:{{ $c["fg"] }};font-family:'Segoe UI',Tahoma,Arial,sans-serif;font-size:15px;line-height:1.5;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;margin:0 auto;background:{{ $c["card"] }};border:1px solid {{ $c["border"] }};border-radius:12px;">
        <tr>
            <td style="padding:24px;text-align:start;">
                {{-- Embedded when sent (shows without loading remote images); a plain URL when only rendered. --}}
                @php($logoPath = public_path('images/brand/etl-logo-email.png'))
                <img src="{{ isset($message) ? $message->embed($logoPath) : asset('images/brand/etl-logo-email.png') }}" width="160" alt="{{ __('app.logo_alt') }}" style="display:block;width:160px;height:auto;border:0;margin:0 0 16px;">
                <h1 style="margin:0 0 16px;font-size:20px;">{{ $note['subject'] }}</h1>
                <p style="margin:0 0 12px;">{{ $note['intro'] }}</p>
                <p style="margin:0 0 20px;">{{ $note['attached'] }}</p>
                <p style="margin:0;color:{{ $c["muted"] }};font-size:13px;">{{ $note['why'] }}</p>
            </td>
        </tr>
    </table>
</body>
</html>
