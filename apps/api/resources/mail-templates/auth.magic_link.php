<?php

return [
    'group' => 'auth',
    'user' => true,
    'variables' => [
        'action_url' => ['url', 'https://app.example.com/auth/callback?token=abc123&type=magiclink'],
        'expires_in_minutes' => ['text', '15'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => 'Votre lien de connexion à {{ site.name }}',
            'preheader' => 'Utilisez ce lien pour vous connecter, il ne fonctionne qu’une fois.',
            'body' => <<<'MD'
# Votre lien de connexion

Cliquez sur le bouton ci-dessous pour vous connecter. Si vous n’êtes pas à l’origine de cette demande, ignorez cet e-mail.

{% button action_url "Se connecter" %}

Ce lien expire dans {{ expires_in_minutes }} minutes et ne peut être utilisé qu’une fois.
MD,
        ],
        'en' => [
            'subject' => 'Your sign-in link for {{ site.name }}',
            'preheader' => 'Use this link to sign in; it works only once.',
            'body' => <<<'MD'
# Your sign-in link

Click the button below to sign in. If you did not request this link, ignore this e-mail.

{% button action_url "Sign in" %}

This link expires in {{ expires_in_minutes }} minutes and can be used once.
MD,
        ],
        'pt' => [
            'subject' => 'O seu link de início de sessão em {{ site.name }}',
            'preheader' => 'Use este link para iniciar sessão; só funciona uma vez.',
            'body' => <<<'MD'
# O seu link de início de sessão

Clique no botão abaixo para iniciar sessão. Se não foi você a pedir este link, ignore este e-mail.

{% button action_url "Iniciar sessão" %}

Este link expira em {{ expires_in_minutes }} minutos e só pode ser usado uma vez.
MD,
        ],
    ],
];
