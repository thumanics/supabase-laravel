<?php

return [
    'group' => 'account',
    'user' => true,
    'variables' => [
        'action_url' => ['url', 'https://app.example.com'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => '{{ site.name }} - Rappel de sécurité',
            'preheader' => 'Pensez à changer régulièrement votre mot de passe.',
            'body' => <<<'MD'
# Rappel de sécurité

Pour plus de sécurité, nous vous prions de changer régulièrement votre mot de passe. Cliquez sur le bouton ci-dessous pour le modifier :

{% button action_url "Modifier le mot de passe" %}

Si vous n'avez pas demandé cet e-mail, vous pouvez l'ignorer en toute sécurité.
MD,
        ],
        'en' => [
            'subject' => '{{ site.name }} - Security reminder',
            'preheader' => 'Remember to change your password regularly.',
            'body' => <<<'MD'
# Security reminder

For enhanced security, we recommend changing your password regularly. Click the button below to update it:

{% button action_url "Change password" %}

If you did not request this email, you can safely ignore it.
MD,
        ],
        'pt' => [
            'subject' => '{{ site.name }} - Lembrete de segurança',
            'preheader' => 'Lembre-se de alterar a sua senha regularmente.',
            'body' => <<<'MD'
# Lembrete de segurança

Para maior segurança, recomendamos alterar sua senha regularmente. Clique no botão abaixo para atualizá-la:

{% button action_url "Alterar senha" %}

Se você não solicitou este e-mail, pode ignorá-lo com segurança.
MD,
        ],
    ],
];
