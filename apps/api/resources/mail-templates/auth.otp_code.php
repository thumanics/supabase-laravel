<?php

return [
    'group' => 'auth',
    'user' => true,
    'variables' => [
        'code' => ['text', '48291736'],
        'expires_in_minutes' => ['text', '5'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => 'Se connecter à {{ site.name }}',
            'preheader' => 'Votre code de connexion à usage unique.',
            'body' => <<<'MD'
# Se connecter à {{ site.name }}

Nous avons reçu une demande de connexion pour le compte {{ user.email }}. Utilisez le code ci-dessous pour vous connecter.

{% code code %}

Ce code expire dans {{ expires_in_minutes }} minutes. Ne le partagez avec personne.

Si vous n'avez pas demandé cet e-mail, vous pouvez l'ignorer en toute sécurité.
MD,
        ],
        'en' => [
            'subject' => 'Sign in to {{ site.name }}',
            'preheader' => 'Your one-time sign-in code.',
            'body' => <<<'MD'
# Sign in to {{ site.name }}

We received a sign-in request for the account {{ user.email }}. Use the code below to sign in.

{% code code %}

This code expires in {{ expires_in_minutes }} minutes. Do not share it with anyone.

If you did not request this email, you can safely ignore it.
MD,
        ],
        'pt' => [
            'subject' => 'Entrar em {{ site.name }}',
            'preheader' => 'O seu código de acesso de utilização única.',
            'body' => <<<'MD'
# Entrar em {{ site.name }}

Recebemos uma solicitação de login para a conta {{ user.email }}. Use o código abaixo para entrar.

{% code code %}

Este código expira em {{ expires_in_minutes }} minutos. Não o partilhe com ninguém.

Se você não solicitou este e-mail, pode ignorá-lo com segurança.
MD,
        ],
    ],
];
