<!DOCTYPE html>
<html lang="{{ $locale }}" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>{{ $subject }}</title>
    <style>
        body { margin: 0; padding: 0; width: 100%; -webkit-text-size-adjust: 100%; }
        img { max-width: 100%; border: 0; }
        a { color: {{ $accent }}; }
        h1 { font-size: 24px; line-height: 1.3; margin: 0 0 16px; }
        h2 { font-size: 20px; line-height: 1.3; margin: 0 0 12px; }
        h3, h4 { font-size: 16px; margin: 0 0 8px; }
        p { margin: 0 0 16px; }
        ul, ol { margin: 0 0 16px; padding-left: 24px; }
        blockquote { margin: 0 0 16px; padding-left: 12px; border-left: 3px solid #d4d4d8; color: #52525b; }
        @media only screen and (max-width: 620px) {
            .mail-card { padding: 24px 18px !important; }
            .mail-wrap { padding: 12px 8px !important; }
        }
        @media (prefers-color-scheme: dark) {
            body, .mail-bg { background-color: #0a0a0a !important; }
            .mail-card { background-color: #171717 !important; color: #e5e5e5 !important; border-color: #262626 !important; }
            .mail-card h1, .mail-card h2, .mail-card h3, .mail-card h4 { color: #fafafa !important; }
            .mail-code { background-color: #262626 !important; border-color: #404040 !important; color: #fafafa !important; }
            .mail-footer, .mail-footer a { color: #a3a3a3 !important; }
            blockquote { color: #a3a3a3 !important; border-color: #404040 !important; }
        }
    </style>
</head>
<body class="mail-bg" style="margin:0;padding:0;background-color:#f4f4f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
@if ($preheader !== '')
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;font-size:1px;line-height:1px">{{ $preheader }}&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;</div>
@endif
    <div role="article" aria-roledescription="email" lang="{{ $locale }}">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="mail-bg" style="background-color:#f4f4f5">
            <tr>
                <td align="center" class="mail-wrap" style="padding:32px 16px">
                    <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:100%">
                        <tr>
                            <td align="center" style="padding:0 0 20px">
                                <a href="{{ $siteUrl }}" style="text-decoration:none;color:inherit">
@if ($showLogo && $logoUrl !== '')
                                    <img src="{{ $logoUrl }}" alt="{{ $siteName }}" style="height:56px;width:auto;display:inline-block;vertical-align:middle">
@else
                                    <span style="font-size:20px;font-weight:700;color:{{ $accent }}">{{ $siteName }}</span>
@endif
                                </a>
                            </td>
                        </tr>
                        <tr>
                            <td class="mail-card" style="background-color:#ffffff;color:#27272a;padding:36px 40px;border:1px solid #e4e4e7;border-radius:12px;font-size:16px;line-height:1.6">
                                {!! $body !!}
                            </td>
                        </tr>
                        <tr>
                            <td align="center" class="mail-footer" style="padding:20px 8px;font-size:12px;line-height:1.6;color:#71717a">
                                <strong>{{ $siteName }}</strong>
@foreach ($footerLines as $line)
                                <br>{{ $line }}
@endforeach
@if ($supportEmail !== '')
                                <br><a href="mailto:{{ $supportEmail }}" style="color:#71717a">{{ $supportEmail }}</a>
@endif
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
