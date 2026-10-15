<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Acte - Impression</title>
    <style>
        @page {
            size: A4;
            margin: 2cm;
        }

        body {
            font-family: DejaVu Sans, Arial, sans-serif;
            font-size: 10pt;
            line-height: 1.3;
            margin: 0;
            padding: 0;
            color: #333;
        }

        h1 {
            color: #333;
            text-align: center;
            font-size: 14pt;
            margin-bottom: 20pt;
            font-weight: bold;
            padding: 10pt 0;
        }

        h2 {
            font-size: 12pt;
            margin-top: 15pt;
            margin-bottom: 10pt;
            color: #444;
            text-align: left;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20pt;
            table-layout: fixed;
        }

        th, td {
            border: 1px solid #ccc;
            padding: 6pt;
            text-align: left;
            font-size: 9pt;
            vertical-align: top;
            overflow-wrap: break-word;
            word-wrap: break-word;
        }

        th {
            background-color: #f5f5f5;
            font-weight: bold;
            color: #333;
        }

        .info-table {
            margin-top: 15pt;
        }

        .info-table td:first-child {
            width: 40%;
            font-weight: bold;
            background-color: #f9f9f9;
        }

        .deed-table th:nth-child(1) { width: 35%; }
        .deed-table th:nth-child(2) { width: 15%; }
        .deed-table th:nth-child(3) { width: 20%; }
        .deed-table th:nth-child(4) { width: 30%; }

        .hash-cell {
            font-family: 'Courier New', monospace;
            font-size: 8pt;
            word-break: break-word;
        }

        .no-documents {
            text-align: center;
            font-style: italic;
            color: #666;
        }

        .text-center {
            text-align: center;
        }

        .footer {
            margin-top: 30pt;
            font-size: 9pt;
            color: #666;
            text-align: right;
        }
    </style>
</head>
<body>
    <h1>Le dépôt est confirmé et enregistré sous le numéro d'affaire : {{ $affaire }}</h1>

    <table class="info-table">
        <tr>
            <td>Numéro d'affaire :</td>
            <td>{{ $affaire }}</td>
        </tr>
        <tr>
            <td>Objet de l'acte :</td>
            <td>{{ $object }}</td>
        </tr>
        <tr>
            <td>Date de dépôt :</td>
            <td>{{ $date_depot }}</td>
        </tr>
        <tr>
            <td>Personne concernée :</td>
            <td>{{ $name }}</td>
        </tr>
        <tr>
            <td>Type de document :</td>
            <td>{{ $type }}</td>
        </tr>
        <tr>
            <td>Partie déposante :</td>
            <td>{{ $partie_depose }}</td>
        </tr>
        <tr>
            <td>Partie réceptrice :</td>
            <td>{{ $partie_reception }}</td>
        </tr>
    </table>

    <h2>Actes déposés</h2>
    <table class="deed-table">
        <thead>
            <tr>
                <th>Nom du fichier</th>
                <th>Taille</th>
                <th>Type</th>
                <th>Hash</th>
            </tr>
        </thead>
        <tbody>
            @if(!empty($deeds))
                @foreach($deeds as $deed)
                    <tr>
                        <td>{{ $deed['filename'] ?? 'N/A' }}</td>
                        <td>{{ $deed['size'] ?? 'N/A' }}</td>
                        <td>{{ $deed['collection'] ?? 'N/A' }}</td>
                        <td class="hash-cell">{{ $deed['hash'] ?? 'N/A' }}</td>
                    </tr>
                @endforeach
            @else
                <tr>
                    <td colspan="4" class="no-documents">Aucun document trouvé.</td>
                </tr>
            @endif
        </tbody>
    </table>

    <div class="footer">
        <p>Document généré le {{ date('d/m/Y à H:i') }}</p>
    </div>
</body>
</html>