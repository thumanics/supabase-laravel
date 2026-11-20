<?php

return [
    'group' => 'account',
    'user' => true,
    'variables' => [
        'action_url' => ['url', 'https://app.example.com'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => '{{ site.name }} - Notification importante',
            'preheader' => 'Vous avez reçu une notification importante.',
            'body' => <<<'MD'
# Notification importante

Vous avez reçu une notification importante. Cliquez sur le bouton ci-dessous pour accéder à votre compte :

{% button action_url "Accéder à mon compte" %}

Si vous n'avez pas demandé cet e-mail, vous pouvez l'ignorer en toute sécurité.
MD,
        ],
        'en' => [
            'subject' => '{{ site.name }} - Important notification',
            'preheader' => 'You have received an important notification.',
            'body' => <<<'MD'
# Important notification

You have received an important notification. Click the button below to access your account:

{% button action_url "Access my account" %}

If you did not request this email, you can safely ignore it.
MD,
        ],
        'pt' => [
            'subject' => '{{ site.name }} - Notificação importante',
            'preheader' => 'Você recebeu uma notificação importante.',
            'body' => <<<'MD'
# Notificação importante

Você recebeu uma notificação importante. Clique no botão abaixo para acessar sua conta:

{% button action_url "Acessar minha conta" %}

Se você não solicitou este e-mail, pode ignorá-lo com segurança.
MD,
        ],
    ],
];
