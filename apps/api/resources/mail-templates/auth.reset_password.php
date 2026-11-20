<?php

return [
    'group' => 'auth',
    'user' => true,
    'variables' => [
        'action_url' => ['url', 'https://app.example.com/reset-password?token=abc123'],
        'expires_in_minutes' => ['text', '180'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => '{{ site.name }} - Réinitialisation de votre mot de passe',
            'preheader' => 'Choisissez un nouveau mot de passe.',
            'body' => <<<'MD'
# Réinitialisation de votre mot de passe

Vous avez demandé à réinitialiser votre mot de passe. Cliquez sur le bouton ci-dessous pour le modifier :

{% button action_url "Réinitialiser le mot de passe" %}

{% if expires_in_minutes %}Ce lien expire dans {{ expires_in_minutes }} minutes.{% endif %}

Si vous n'avez pas demandé cet e-mail, vous pouvez l'ignorer en toute sécurité.
MD,
        ],
        'en' => [
            'subject' => '{{ site.name }} - Reset password',
            'preheader' => 'Choose a new password.',
            'body' => <<<'MD'
# Reset password

You have requested to reset your password. Click the button below to change it:

{% button action_url "Reset password" %}

{% if expires_in_minutes %}This link expires in {{ expires_in_minutes }} minutes.{% endif %}

If you did not request this email, you can safely ignore it.
MD,
        ],
        'pt' => [
            'subject' => '{{ site.name }} - Redefinir senha',
            'preheader' => 'Escolha uma nova palavra-passe.',
            'body' => <<<'MD'
# Redefinir senha

Você solicitou redefinir sua senha. Clique no botão abaixo para alterá-la:

{% button action_url "Redefinir senha" %}

{% if expires_in_minutes %}Este link expira em {{ expires_in_minutes }} minutos.{% endif %}

Se você não solicitou este e-mail, pode ignorá-lo com segurança.
MD,
        ],
    ],
];
