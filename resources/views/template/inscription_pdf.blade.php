<html>

<head>

    <style>
        .center {
            text-align: left;
            border: 1px solid #ccc;
            padding: 20px 15px;
        }
    </style>
</head>

<body class="center">
    <table style="width:100%">
        <tr> <img
                src="{{ $company->company_logo ? public_path('storage/uploads/compagnylogo/' . $company->company_logo) : '' }}"
                width="150" alt=""></th>
            <th>{{ $title }}</th>

        </tr>

    </table>
    {!! $content !!}

    {{-- <table border="1" width="100%">
        <thead>
            <tr>
                <td colspan="4">Adresses</td>
            </tr>
        </thead>


        <tbody>
            <tr>
                <td>Greffe de la Cour de justice
                    Demande d'accès à e-Curia <br>
                    Rue du Fort Niedergrünewald
                    L-2925 Luxembourg</td>
                <td>Greffe du Tribunal
                    Demande d'accès à e-Curia <br>
                    Rue du Fort Niedergrünewald
                    L-2925 Luxembourg</td>

            </tr>
        </tbody>

    </table> --}}
    {!! $adresse !!}


    <p>
        Pièces à joindre obligatoirement : </p>

    {!! $attachment !!}

    <p style="margin-top: 25px">
        Référence de votre demande: {{ $reference }}</p>

    <h2>Coordonnées professionnelles</h2>

    <table style="width:100%">
        <tr>
            <th>Civilité</th>
            <th>Nom(s)</th>
            <th>Prénom(s)</th>

            <th>Qualité</th>

            <th>Adresse complète</th>
            <th>Courriel</th>
            <th>Téléphone</th>

        </tr>
        <tr>
            <td>
                @if ($gender == 'f')
                <p>Madame</p>
                @else
                <p>Monsieur</p>
                @endif

            </td>
            <td>{{ $last_name }}</td>
            <td>{{ $first_name }}</td>
            <td>
                @if ($quality == '1')
                <p>Avocat</p>
                @endif
                @if ($quality == '2')
                <p>Agent</p>
                @endif
                @if ($quality == '3')
                <p>Professeur</p>
                @endif
                @if ($quality == '4')
                <p>Personne habilitée à représenter une partie dans le cadre d'une procédure préjudicielle</p>
                @endif
                @if ($quality == '5')
                <p>Personne agissant pour le compte d'une juridiction nationale</p>
                @endif

            </td>
            <td>{{ $coordonee_adresse_complete }}</td>
            <td>{{ $coordonee_courriel }}</td>
            <td>{{ $coordonee_telephone }}</td>

        </tr>

    </table>

    <h3>Informations complémentaires</h3>

    <p>Êtes-vous déjà intervenus devant les juridictions au {{ $country }} ?
        <strong>Oui</strong>
        ou
        <strong>Non</strong>
    </p>

    <p>Cour de justice:
        <strong>Oui</strong>
        ou
        <strong>Non</strong>
    </p>
    <p>Tribunal:
        <strong>Oui</strong>
        ou
        <strong>Non</strong>
    </p>

    Commentaires éventuels
    <div style="border : 2px solid #ccc;padding: 20px">
        {{ $complement_commentaire }}
    </div>

    <div style="margin-top: 20px">
        <p>Conditions G&eacute;n&eacute;rales</p>

        {!! $term_conditions !!}

        <p>&nbsp;</p>
    </div>

    <label class="row" style="margin-top:15px;font-weight:normal;display: block;float:right;font-size: 15px"><input
            type="radio" checked name="cgu" id="cgu" value="" required /> J'ai pris connaissance des
        conditions d'utilisation exposées ci-dessus.</label>

    <div style="margin-top: 30px">
        <p>A</p>
        <p>Le ....../....../.............</p>
        <p>Signature :</p>
    </div>
</body>

</html>