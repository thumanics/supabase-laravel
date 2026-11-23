<?php

return [
    'invalid_name' => 'O nome do segredo é inválido (letras, algarismos, ". _ : -", 2 a 159 carateres).',
    'empty_value' => 'O valor do segredo é obrigatório.',
    'not_found' => 'Segredo não encontrado.',
    'in_use' => 'Este segredo é usado por um componente da plataforma: desligue-o primeiro.',
    'unknown_version' => 'Esta versão já não existe.',
    'undecryptable' => 'Este segredo não pode ser decifrado com a chave mestra atual.',
    'pat_created_title' => 'Novo token de acesso criado',
    'pat_created' => 'O token de acesso «:name» foi criado na sua conta. Se não foi você, revogue-o em Definições > Segurança.',
    'pat_revoked_title' => 'Tokens de acesso revogados',
    'pat_revoked' => '{1} :count token de acesso da sua conta foi revogado após uma alteração na segurança da sua conta. Crie um novo se ainda precisar.|[2,*] :count tokens de acesso da sua conta foram revogados após uma alteração na segurança da sua conta. Crie novos se ainda precisar.',
    'pat_invalid_token' => 'Token de acesso inválido ou revogado.',
    'pat_token_expired' => 'Este token de acesso expirou.',
    'pat_ip_not_allowed' => 'Este token não é permitido a partir deste endereço IP.',
    'pat_rate_limited' => 'Demasiados pedidos para este token de acesso.',
    'pat_insufficient_scope' => 'Este token de acesso não tem o âmbito necessário para este pedido.',
    'pat_user_blocked' => 'A sua conta está bloqueada.',
    'impersonation_forbidden' => 'Ação recusada durante uma sessão «ver como».',
];
