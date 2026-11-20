<?php

return [
    'group' => 'account',
    'user' => true,
    'variables' => [
        'action_url' => ['url', 'https://app.example.com'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => '{{ site.name }} - Votre compte a été bloqué',
            'preheader' => 'Votre compte a été temporairement bloqué.',
            'body' => <<<'MD'
# Votre compte a été bloqué

Votre compte a été temporairement bloqué pour des raisons de sécurité. Pour plus d'informations ou pour faire appel de cette décision, veuillez contacter notre équipe support.

{% button action_url "Contacter le support" %}

Si vous n'avez pas demandé cet e-mail, vous pouvez l'ignorer en toute sécurité.
MD,
        ],
        'en' => [
            'subject' => '{{ site.name }} - Account blocked',
            'preheader' => 'Your account has been temporarily blocked.',
            'body' => <<<'MD'
# Account blocked

Your account has been temporarily blocked for security reasons. For more information or to appeal this decision, please contact our support team.

{% button action_url "Contact support" %}

If you did not request this email, you can safely ignore it.
MD,
        ],
        'pt' => [
            'subject' => '{{ site.name }} - Conta bloqueada',
            'preheader' => 'A sua conta foi temporariamente bloqueada.',
            'body' => <<<'MD'
# Conta bloqueada

Sua conta foi temporariamente bloqueada por razões de segurança. Para mais informações ou para contestar esta decisão, entre em contato com nossa equipe de suporte.

{% button action_url "Contatar suporte" %}

Se você não solicitou este e-mail, pode ignorá-lo com segurança.
MD,
        ],
    ],
];
