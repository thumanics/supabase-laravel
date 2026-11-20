<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 28px 24px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8px; color: #171717; }
        h1 { font-size: 14px; margin: 0 0 2px; }
        p.sub { margin: 0 0 10px; color: #6b6b6b; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #f1f1f1; text-align: left; font-size: 7.5px; padding: 3px 4px; border-bottom: 1px solid #999; }
        td { padding: 2px 4px; border-bottom: 1px solid #e5e5e5; vertical-align: top; }
        .num { text-align: right; white-space: nowrap; }
        tr.total td, tr.class td { font-weight: bold; background: #f7f7f7; }
        tr.opening td { font-style: italic; }
        tr.grand td { font-weight: bold; border-top: 1px solid #171717; }
        .foot { margin-top: 8px; color: #6b6b6b; font-size: 7px; }
    </style>
</head>
<body>
<h1>{{ $title }}</h1>
<p class="sub">{{ $subtitle }}</p>
<table>
    <thead>
    <tr>
        @foreach ($headers as $i => $header)
            <th class="{{ in_array($i, $money, true) ? 'num' : '' }}">{{ $header }}</th>
        @endforeach
    </tr>
    </thead>
    <tbody>
    @foreach ($rows as $row)
        <tr class="{{ $row['style'] }}">
            @foreach ($row['cells'] as $i => $cell)
                <td class="{{ in_array($i, $money, true) ? 'num' : '' }}">{{ $cell }}</td>
            @endforeach
        </tr>
    @endforeach
    @if ($total !== null)
        <tr class="grand">
            @foreach ($total as $i => $cell)
                <td class="{{ in_array($i, $money, true) ? 'num' : '' }}">{{ $cell }}</td>
            @endforeach
        </tr>
    @endif
    </tbody>
</table>
<p class="foot">Édité le {{ $generatedAt }}</p>
</body>
</html>
