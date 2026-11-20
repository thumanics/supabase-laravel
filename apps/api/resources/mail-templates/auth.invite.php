<?php

return [
    'group' => 'auth',
    'user' => true,
    'variables' => [
        'action_url' => ['url', 'https://app.example.com/auth/callback?token=abc123&type=invite'],
        'expires_in_hours' => ['text', '24'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => 'Vous êtes invité sur {{ site.name }}',
            'preheader' => 'Acceptez l’invitation et choisissez votre mot de passe.',
            'body' => <<<'MD'
# Vous êtes invité sur {{ site.name }}

Un administrateur vous a invité sur {{ site.name }}. Cliquez sur le bouton ci-dessous pour accepter l’invitation et choisir votre mot de passe.

{% button action_url "Accepter l’invitation" %}

Ce lien expire dans {{ expires_in_hours }} heure(s) et ne peut être utilisé qu’une fois.
MD,
        ],
        'en' => [
            'subject' => 'You are invited to {{ site.name }}',
            'preheader' => 'Accept the invitation and choose your password.',
            'body' => <<<'MD'
# You are invited to {{ site.name }}

An administrator invited you to {{ site.name }}. Click the button below to accept the invitation and choose your password.

{% button action_url "Accept the invitation" %}

This link expires in {{ expires_in_hours }} hour(s) and can be used once.
MD,
        ],
        'pt' => [
            'subject' => 'Foi convidado para {{ site.name }}',
            'preheader' => 'Aceite o convite e escolha a sua palavra-passe.',
            'body' => <<<'MD'
# Foi convidado para {{ site.name }}

Um administrador convidou-o para {{ site.name }}. Clique no botão abaixo para aceitar o convite e escolher a sua palavra-passe.

{% button action_url "Aceitar o convite" %}

Este link expira em {{ expires_in_hours }} hora(s) e só pode ser usado uma vez.
MD,
        ],
    ],
];
