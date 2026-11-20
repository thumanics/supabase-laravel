<?php

return [
    'group' => 'auth',
    'user' => true,
    'variables' => [
        'action_url' => ['url', 'https://app.example.com/verify-email?token=abc123'],
        'expires_in_minutes' => ['text', '180'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => '{{ site.name }} - Vérification de votre adresse email',
            'preheader' => 'Confirmez votre adresse e-mail pour finaliser votre inscription.',
            'body' => <<<'MD'
# Vérification de votre adresse email

Bienvenue ! Nous sommes ravis de vous avoir parmi nous. Pour finaliser votre inscription, cliquez sur le bouton ci-dessous :

{% button action_url "Confirmer mon email" %}

{% if expires_in_minutes %}Ce lien expire dans {{ expires_in_minutes }} minutes.{% endif %}

Si vous n'avez pas demandé cet e-mail, vous pouvez l'ignorer en toute sécurité.
MD,
        ],
        'en' => [
            'subject' => '{{ site.name }} - Verify Email Address',
            'preheader' => 'Confirm your e-mail address to finish signing up.',
            'body' => <<<'MD'
# Verify Email Address

Welcome! We are delighted to have you with us. To complete your registration, click the button below:

{% button action_url "Confirm my email" %}

{% if expires_in_minutes %}This link expires in {{ expires_in_minutes }} minutes.{% endif %}

If you did not request this email, you can safely ignore it.
MD,
        ],
        'pt' => [
            'subject' => '{{ site.name }} - Verificar endereço de e-mail',
            'preheader' => 'Confirme o seu endereço de e-mail para concluir o registo.',
            'body' => <<<'MD'
# Verificar endereço de e-mail

Bem-vindo! Estamos felizes em tê-lo conosco. Para completar seu registro, clique no botão abaixo:

{% button action_url "Confirmar meu e-mail" %}

{% if expires_in_minutes %}Este link expira em {{ expires_in_minutes }} minutos.{% endif %}

Se você não solicitou este e-mail, pode ignorá-lo com segurança.
MD,
        ],
    ],
];
