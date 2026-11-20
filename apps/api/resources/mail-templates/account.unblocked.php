<?php

return [
    'group' => 'account',
    'user' => true,
    'variables' => [
        'action_url' => ['url', 'https://app.example.com/login'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => '{{ site.name }} - Votre compte a été débloqué',
            'preheader' => 'Vous pouvez de nouveau vous connecter.',
            'body' => <<<'MD'
# Votre compte a été débloqué

Bonne nouvelle ! Votre compte a été débloqué avec succès. Vous pouvez maintenant vous connecter normalement à votre espace personnel.

{% button action_url "Se connecter" %}

Si vous n'avez pas demandé cet e-mail, vous pouvez l'ignorer en toute sécurité.
MD,
        ],
        'en' => [
            'subject' => '{{ site.name }} - Account unblocked',
            'preheader' => 'You can sign in again.',
            'body' => <<<'MD'
# Account unblocked

Good news! Your account has been successfully unblocked. You can now log in normally to your personal space.

{% button action_url "Sign in" %}

If you did not request this email, you can safely ignore it.
MD,
        ],
        'pt' => [
            'subject' => '{{ site.name }} - Conta desbloqueada',
            'preheader' => 'Pode voltar a iniciar sessão.',
            'body' => <<<'MD'
# Conta desbloqueada

Boas notícias! Sua conta foi desbloqueada com sucesso. Agora você pode fazer login normalmente em seu espaço pessoal.

{% button action_url "Entrar" %}

Se você não solicitou este e-mail, pode ignorá-lo com segurança.
MD,
        ],
    ],
];
