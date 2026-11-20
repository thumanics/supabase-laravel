<?php

return [
    'group' => 'account',
    'user' => true,
    'variables' => [
        'action_url' => ['url', 'https://app.example.com/login'],
        'temporary_password' => ['text', 'Tmp-4f9K-2xQw'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => 'Votre compte {{ site.name }} a été créé',
            'preheader' => 'Connectez-vous avec votre mot de passe temporaire.',
            'body' => <<<'MD'
# Votre compte {{ site.name }} a été créé

Un administrateur vous a créé un compte sur {{ site.name }} avec cette adresse e-mail. Connectez-vous avec le mot de passe temporaire ci-dessous, puis modifiez-le depuis votre profil.

{% code temporary_password %}

{% button action_url "Se connecter" %}

Si vous n'avez pas demandé cet e-mail, vous pouvez l'ignorer en toute sécurité.
MD,
        ],
        'en' => [
            'subject' => 'Your {{ site.name }} account has been created',
            'preheader' => 'Sign in with your temporary password.',
            'body' => <<<'MD'
# Your {{ site.name }} account has been created

An administrator created an account for you on {{ site.name }} with this e-mail address. Sign in with the temporary password below, then change it from your profile.

{% code temporary_password %}

{% button action_url "Sign in" %}

If you did not request this email, you can safely ignore it.
MD,
        ],
        'pt' => [
            'subject' => 'A sua conta {{ site.name }} foi criada',
            'preheader' => 'Inicie sessão com a sua palavra-passe temporária.',
            'body' => <<<'MD'
# A sua conta {{ site.name }} foi criada

Um administrador criou uma conta para si em {{ site.name }} com este endereço de e-mail. Inicie sessão com a palavra-passe temporária abaixo e altere-a no seu perfil.

{% code temporary_password %}

{% button action_url "Iniciar sessão" %}

Se você não solicitou este e-mail, pode ignorá-lo com segurança.
MD,
        ],
    ],
];
