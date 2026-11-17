<?php

return [
    'sql_writes_disabled' => 'As escritas SQL estão desativadas nesta instalação (STUDIO_SQL_WRITES).',
    'policy_writes_disabled' => 'A alteração das regras está desativada nesta instalação (STUDIO_POLICY_WRITES).',
    'policy_table_unknown' => 'Esta tabela não existe no esquema public.',
    'policy_unknown' => 'Esta regra não existe.',
    'policy_expression' => 'A expressão não pode conter ponto e vírgula nem comentário, e os parênteses devem estar equilibrados.',
    'backup_remote_key_missing' => 'O repositório remoto não pode ser guardado: BACKUP_SETTINGS_KEY não está definida na API. Defina o mesmo valor na API e na pilha da base de dados (openssl rand -hex 32).',
    'backup_remote_endpoint' => 'O endpoint é um nome de anfitrião, seguido opcionalmente de :porta, sem http(s):// e sem caminho.',
    'backup_remote_region' => 'A região só contém letras, algarismos, hífenes e sublinhados.',
    'backup_remote_bucket' => 'O nome do bucket tem 3 a 63 letras minúsculas, algarismos, pontos ou hífenes, e começa e acaba com uma letra ou um algarismo.',
    'backup_remote_path' => 'O caminho começa por / e só contém letras, algarismos, pontos, hífenes, sublinhados e barras.',
    'backup_remote_key_id' => 'A chave de acesso não contém espaços.',
    'backup_remote_secret' => 'A chave secreta não contém quebras de linha.',
    'backup_remote_secret_required' => 'A chave secreta é necessária para ativar o repositório remoto.',
    'database_restore_disabled' => 'O restauro a partir do Studio está desativado nesta instalação (STUDIO_DATABASE_RESTORE).',
    'database_restore_confirm' => 'Escreva a palavra :word para confirmar.',
    'database_restore_target_format' => 'O instante deve ser uma data e hora ISO 8601 com o seu desvio (2026-11-17T10:00:00Z).',
    'database_restore_target_future' => 'O instante a restaurar deve estar no passado.',
    'database_restore_no_backup' => 'Ainda não se conhece nenhuma cópia de segurança: nada pode ser restaurado.',
    'database_restore_target_too_old' => 'Nenhuma cópia de segurança recua tanto: o instante mais antigo que pode ser restaurado é :date.',
    'database_restore_running' => 'Já existe um restauro pendente ou em curso.',
];
