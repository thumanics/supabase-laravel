<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirmation d'inscription</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            padding: 40px 20px;
            line-height: 1.6;
        }

        .email-wrapper {
            max-width: 600px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
        }

        .header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            padding: 40px 30px;
            text-align: center;
            color: white;
        }

        .header h1 {
            font-size: 28px;
            font-weight: 700;
            margin-bottom: 10px;
            text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }

        .header p {
            font-size: 16px;
            opacity: 0.95;
        }

        .content {
            padding: 40px 30px;
            color: #374151;
        }

        .greeting {
            font-size: 20px;
            font-weight: 600;
            color: #1f2937;
            margin-bottom: 20px;
        }

        .text-block {
            margin-bottom: 25px;
            font-size: 15px;
            line-height: 1.7;
            color: #4b5563;
        }

        .success-box {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            padding: 25px;
            border-radius: 12px;
            margin: 30px 0;
            text-align: center;
        }

        .success-box .icon {
            font-size: 48px;
            margin-bottom: 15px;
        }

        .success-box h2 {
            color: white;
            font-size: 22px;
            font-weight: 600;
            margin-bottom: 10px;
        }

        .success-box p {
            color: rgba(255, 255, 255, 0.95);
            font-size: 15px;
        }

        .info-box {
            background: linear-gradient(135deg, #f3f4f6 0%, #e5e7eb 100%);
            padding: 20px;
            border-radius: 10px;
            margin: 25px 0;
            border-left: 4px solid #667eea;
        }

        .info-box p {
            margin: 0;
            color: #374151;
            font-size: 14px;
        }

        .info-box strong {
            color: #1f2937;
            display: block;
            margin-bottom: 5px;
        }

        .attachment-info {
            background: linear-gradient(135deg, #fef3c7 0%, #fde68a 100%);
            padding: 20px;
            border-radius: 10px;
            margin: 25px 0;
            text-align: center;
            border-left: 4px solid #f59e0b;
        }

        .attachment-info .icon {
            font-size: 36px;
            margin-bottom: 10px;
        }

        .attachment-info p {
            color: #78350f;
            font-size: 14px;
            font-weight: 500;
        }

        .next-steps {
            background: #f9fafb;
            padding: 25px;
            border-radius: 10px;
            margin: 25px 0;
        }

        .next-steps h3 {
            color: #1f2937;
            font-size: 18px;
            font-weight: 600;
            margin-bottom: 15px;
        }

        .next-steps ol {
            margin-left: 20px;
            color: #4b5563;
        }

        .next-steps li {
            margin-bottom: 10px;
            font-size: 14px;
            line-height: 1.6;
        }

        .divider {
            height: 1px;
            background: linear-gradient(to right, transparent, #e5e7eb, transparent);
            margin: 30px 0;
        }

        .footer {
            background: #f9fafb;
            padding: 30px;
            text-align: center;
            border-top: 1px solid #e5e7eb;
        }

        .footer p {
            color: #6b7280;
            font-size: 13px;
            margin-bottom: 8px;
        }

        .small-text {
            font-size: 14px;
            color: #6b7280;
            line-height: 1.6;
        }

        strong {
            color: #1f2937;
            font-weight: 600;
        }

        @media only screen and (max-width: 600px) {
            body {
                padding: 20px 10px;
            }

            .header {
                padding: 30px 20px;
            }

            .header h1 {
                font-size: 24px;
            }

            .content {
                padding: 30px 20px;
            }

            .greeting {
                font-size: 18px;
            }

            .success-box h2 {
                font-size: 20px;
            }
        }
    </style>
</head>
<body>
    <div class="email-wrapper">
        <!-- Header -->
        <div class="header">
            <h1>🎉 Inscription Confirmée</h1>
            <p>{{ $company_name }}</p>
        </div>

        <!-- Content -->
        <div class="content">
            <p class="greeting">
                Bonjour {{ $name }},
            </p>

            <div class="success-box">
                <div class="icon">✅</div>
                <h2>Votre inscription est confirmée !</h2>
                <p>Votre compte a été créé avec succès</p>
            </div>

            <p class="text-block">
                Nous sommes ravis de vous accueillir sur <strong>{{ $company_name }}</strong>.
                Votre adresse email a été vérifiée avec succès et votre compte est maintenant actif.
            </p>

            <div class="attachment-info">
                <div class="icon">📄</div>
                <p>
                    <strong>Document joint :</strong><br>
                    Votre formulaire d'inscription est inclus en pièce jointe à cet email pour vos archives.
                </p>
            </div>

            <div class="next-steps">
                <h3>📋 Prochaines étapes :</h3>
                <ol>
                    <li>Votre demande d'accès sera examinée par notre équipe</li>
                    <li>Vous recevrez une notification une fois votre compte activé</li>
                    <li>Vous pourrez ensuite vous connecter à l'application</li>
                </ol>
            </div>

            <div class="info-box">
                <p>
                    <strong>📧 Référence de votre inscription :</strong>
                    @if($compte_inscription)
                        {{ $compte_inscription->reference ?? 'N/A' }}
                    @else
                        N/A
                    @endif
                </p>
            </div>

            <div class="divider"></div>

            <p class="small-text">
                <strong>Besoin d'aide ?</strong><br>
                Si vous avez des questions concernant votre inscription, n'hésitez pas à contacter notre équipe de support.
            </p>

            <div class="divider"></div>

            <p class="small-text">
                <strong>Vous n'avez pas créé ce compte ?</strong><br>
                Si vous n'avez pas demandé cette inscription, veuillez contacter immédiatement notre support.
            </p>
        </div>

        <!-- Footer -->
        <div class="footer">
            <p>
                Merci d'avoir choisi {{ $company_name }}
            </p>
            <div class="divider"></div>
            <p style="font-size: 12px; color: #9ca3af;">
                &copy; {{ date('Y') }} {{ $company_name }}. Tous droits réservés.
            </p>
        </div>
    </div>
</body>
</html>
