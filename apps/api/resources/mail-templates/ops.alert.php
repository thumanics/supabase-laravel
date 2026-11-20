<?php

return [
    'group' => 'ops',
    'user' => false,
    'variables' => [
        'alert.title' => ['text', 'API error rate is high'],
        'alert.text' => ['text', 'The error rate reached 7.5 % over the last 5 minutes.'],
        'alert.severity' => ['text', 'CRITICAL'],
        'alert.rule' => ['text', 'API errors'],
        'alert.metric' => ['text', 'api.error_rate'],
        'alert.value' => ['text', '7.5'],
        'alert.unit' => ['text', '%'],
        'alert.at' => ['text', '2026-11-20 10:42'],
    ],
    'defaults' => [
        'fr' => [
            'subject' => '[{{ alert.severity }}] {{ alert.title }}',
            'preheader' => '{{ alert.text }}',
            'body' => <<<'MD'
## {{ alert.title }}

{{ alert.text }}

Règle : {{ alert.rule }} · Mesure : {{ alert.metric }} · Valeur : {{ alert.value }} {{ alert.unit }} · {{ alert.at }}
MD,
        ],
        'en' => [
            'subject' => '[{{ alert.severity }}] {{ alert.title }}',
            'preheader' => '{{ alert.text }}',
            'body' => <<<'MD'
## {{ alert.title }}

{{ alert.text }}

Rule : {{ alert.rule }} · Metric : {{ alert.metric }} · Value : {{ alert.value }} {{ alert.unit }} · {{ alert.at }}
MD,
        ],
        'pt' => [
            'subject' => '[{{ alert.severity }}] {{ alert.title }}',
            'preheader' => '{{ alert.text }}',
            'body' => <<<'MD'
## {{ alert.title }}

{{ alert.text }}

Regra : {{ alert.rule }} · Métrica : {{ alert.metric }} · Valor : {{ alert.value }} {{ alert.unit }} · {{ alert.at }}
MD,
        ],
    ],
];
