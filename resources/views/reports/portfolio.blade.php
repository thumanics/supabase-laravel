@php
    /**
     * Investor report, rendered by dompdf.
     *
     * Everything is inline: dompdf fetches no external stylesheet, font or
     * image, and a missing asset would silently produce a blank page. The
     * figures come from the frozen `summary` of the row, never from a live
     * query — this template must stay a pure rendering of that array.
     */
    $fmt = static function ($value, int $decimals = 0): string {
        return $value === null ? '—' : number_format((float) $value, $decimals, ',', ' ');
    };

    $rate = static function ($value) use ($fmt): string {
        return $value === null ? '—' : $fmt($value, 1).' %';
    };

    $date = static function (?string $value): string {
        return $value ? \Carbon\CarbonImmutable::parse($value)->format('d/m/Y') : '—';
    };

    $portfolio = $summary['portfolio'];
    $period = $summary['period'];
    $quality = $summary['data_quality'];
    $generatedAt = \Carbon\CarbonImmutable::parse($summary['generated_at']);

    $statusLabels = [
        'planned' => 'Planifié',
        'construction' => 'En construction',
        'commissioning' => 'Mise en service',
        'operational' => 'En exploitation',
        'maintenance' => 'En maintenance',
        'decommissioned' => 'Démantelé',
    ];
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 22mm 16mm 20mm 16mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5pt; color: #1a1d21; margin: 0; }
        h1 { font-size: 17pt; margin: 0 0 2mm 0; }
        h2 { font-size: 11pt; margin: 8mm 0 2mm 0; padding-bottom: 1.2mm; border-bottom: 1px solid #c9ced6; text-transform: uppercase; letter-spacing: 0.4pt; }
        p { margin: 0 0 2mm 0; }
        .muted { color: #5c6470; }
        .header { border-bottom: 2px solid #1a1d21; padding-bottom: 4mm; margin-bottom: 5mm; }
        .header .period { font-size: 11pt; color: #3b424c; }
        .lead { background: #f3f5f8; border-left: 3px solid #1a1d21; padding: 3mm 3.5mm; margin-bottom: 3mm; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 1.8mm 2mm; border-bottom: 0.5px solid #d8dce2; }
        th { background: #eef1f5; text-align: left; font-size: 8.5pt; text-transform: uppercase; letter-spacing: 0.3pt; }
        td.num, th.num { text-align: right; }
        tbody tr:last-child td { border-bottom: 0.5px solid #9aa2ae; }
        .metric { margin-bottom: 4mm; }
        .metric-name { font-weight: bold; font-size: 10pt; margin-bottom: 1.5mm; }
        .figures td { border-bottom: 0; padding: 0 2mm 1mm 0; }
        .figure-label { font-size: 8pt; color: #5c6470; text-transform: uppercase; letter-spacing: 0.3pt; }
        .figure-value { font-size: 13pt; font-weight: bold; }
        .kpi { width: 33%; }
        .footer { position: fixed; bottom: -12mm; left: 0; right: 0; font-size: 7.5pt; color: #5c6470; border-top: 0.5px solid #d8dce2; padding-top: 1.5mm; }
        .quality td { border-bottom: 0.5px solid #e4e7ec; }
        .quality td.label { color: #5c6470; }
        .empty { color: #5c6470; font-style: italic; }
    </style>
</head>
<body>

<div class="header">
    <h1>{{ $portfolio['name'] }}</h1>
    <div class="period">{{ $period['kind_label'] }} — {{ $period['label'] }}</div>
    <div class="muted">Période du {{ $date($period['start']) }} au {{ $date($period['end']) }} ({{ $fmt($period['days']) }} jours)@if($portfolio['manager']) · Gestionnaire : {{ $portfolio['manager'] }}@endif</div>
</div>

<div class="lead">
    Ce rapport couvre {{ $fmt($quality['assets_total']) }} actif(s) du portefeuille
    <strong>{{ $portfolio['name'] }}</strong>, dont {{ $fmt($quality['assets_reporting']) }} ont transmis des
    mesures sur la période, pour un total de {{ $fmt($quality['measurements_total']) }} mesure(s).
    Les montants sont exprimés en {{ $portfolio['currency'] ?? '—' }}.
</div>

@if(! empty($summary['alerts']))
    <p class="muted">
        Alertes ouvertes à la génération : {{ $fmt($summary['alerts']['open']) }}
        ({{ $fmt($summary['alerts']['critical']) }} critique(s), {{ $fmt($summary['alerts']['warning']) }} avertissement(s)).
    </p>
@endif

<h2>Indicateurs de la période</h2>

@forelse($summary['metrics'] as $metric)
    <div class="metric">
        <div class="metric-name">{{ $metric['label'] }}@if($metric['unit']) <span class="muted">({{ $metric['unit'] }})</span>@endif</div>
        <table class="figures">
            <tr>
                <td class="kpi">
                    <div class="figure-label">Réalisé</div>
                    <div class="figure-value">{{ $fmt($metric['value'], 2) }}</div>
                </td>
                <td class="kpi">
                    <div class="figure-label">Attendu</div>
                    <div class="figure-value">{{ $fmt($metric['expected'], 2) }}</div>
                </td>
                <td class="kpi">
                    <div class="figure-label">Taux d'atteinte</div>
                    <div class="figure-value">{{ $rate($metric['achievement_rate']) }}</div>
                </td>
            </tr>
        </table>

        @if(! empty($metric['points']))
            <table>
                <thead>
                <tr>
                    <th>Mois</th>
                    <th class="num">Réalisé</th>
                    <th class="num">Attendu</th>
                    <th class="num">Taux d'atteinte</th>
                </tr>
                </thead>
                <tbody>
                @foreach($metric['points'] as $point)
                    @php
                        $pointRate = ($point['value'] !== null && $point['expected'] !== null && abs((float) $point['expected']) > 1e-9)
                            ? round((float) $point['value'] / (float) $point['expected'] * 100, 1)
                            : null;
                    @endphp
                    <tr>
                        <td>{{ $point['period'] }}</td>
                        <td class="num">{{ $fmt($point['value'], 2) }}</td>
                        <td class="num">{{ $fmt($point['expected'], 2) }}</td>
                        <td class="num">{{ $rate($pointRate) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
@empty
    <p class="empty">Aucun indicateur n'est configuré pour ce rapport.</p>
@endforelse

<h2>Détail par actif</h2>

@if(count($summary['assets']) > 0)
    <table>
        <thead>
        <tr>
            <th>Actif</th>
            <th>Référence</th>
            <th>Type</th>
            <th>Statut</th>
            <th class="num">Capacité</th>
            <th class="num">Réalisé</th>
            <th class="num">Attendu</th>
            <th class="num">Taux</th>
            <th>Dernière mesure</th>
        </tr>
        </thead>
        <tbody>
        @foreach($summary['assets'] as $asset)
            <tr>
                <td>{{ $asset['name'] }}</td>
                <td>{{ $asset['reference'] ?? '—' }}</td>
                <td>{{ $asset['type'] ?? '—' }}</td>
                <td>{{ $statusLabels[$asset['status']] ?? ($asset['status'] ?? '—') }}</td>
                <td class="num">{{ $fmt($asset['capacity_value'], 2) }} {{ $asset['capacity_unit'] ?? '' }}</td>
                <td class="num">{{ $fmt($asset['value'], 2) }}</td>
                <td class="num">{{ $fmt($asset['expected'], 2) }}</td>
                <td class="num">{{ $rate($asset['achievement_rate']) }}</td>
                <td>{{ $date($asset['last_measurement_on']) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <p class="muted">Réalisé, attendu et taux d'atteinte portent sur l'indicateur « {{ $summary['primary_metric'] }} ».</p>
@else
    <p class="empty">Ce portefeuille ne contient aucun actif.</p>
@endif

<h2>Qualité des données</h2>

<table class="quality">
    <tr>
        <td class="label">Actifs du portefeuille</td>
        <td class="num">{{ $fmt($quality['assets_total']) }}</td>
        <td class="label">Actifs tenus de mesurer</td>
        <td class="num">{{ $fmt($quality['assets_expected_to_report']) }}</td>
    </tr>
    <tr>
        <td class="label">Actifs ayant transmis</td>
        <td class="num">{{ $fmt($quality['assets_reporting']) }}</td>
        <td class="label">Actifs silencieux</td>
        <td class="num">{{ $fmt($quality['assets_silent']) }}</td>
    </tr>
    <tr>
        <td class="label">Mesures sur la période</td>
        <td class="num">{{ $fmt($quality['measurements_total']) }}</td>
        <td class="label">Imports ayant alimenté la période</td>
        <td class="num">{{ $fmt($quality['imports']['count']) }}</td>
    </tr>
    <tr>
        <td class="label">Dernier import</td>
        <td class="num">{{ $date($quality['imports']['last_import_at']) }}</td>
        <td class="label"></td>
        <td class="num"></td>
    </tr>
</table>

<div class="footer">
    Généré le {{ $generatedAt->format('d/m/Y à H:i') }} — {{ $portfolio['name'] }} — {{ $period['label'] }}.
    Les chiffres présentés sont un instantané des données disponibles à cette date ; les corrections
    ultérieures apportées aux mesures ne modifient pas ce rapport.
</div>

</body>
</html>
