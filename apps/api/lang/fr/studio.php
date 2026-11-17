<?php

return [
    'sql_writes_disabled' => 'Les écritures SQL sont désactivées sur cette installation (STUDIO_SQL_WRITES).',
    'policy_writes_disabled' => 'La modification des règles est désactivée sur cette installation (STUDIO_POLICY_WRITES).',
    'policy_table_unknown' => 'Cette table n\'existe pas dans le schéma public.',
    'policy_unknown' => 'Cette règle n\'existe pas.',
    'policy_expression' => 'L\'expression ne doit contenir ni point-virgule ni commentaire, et ses parenthèses doivent être équilibrées.',
    'backup_remote_key_missing' => 'Le dépôt distant ne peut pas être enregistré : BACKUP_SETTINGS_KEY n\'est pas définie sur l\'API. Définissez la même valeur sur l\'API et sur la pile de la base (openssl rand -hex 32).',
    'backup_remote_endpoint' => 'Le point d\'accès est un nom d\'hôte, suivi éventuellement de :port, sans http(s):// ni chemin.',
    'backup_remote_region' => 'La région ne contient que des lettres, des chiffres, des tirets et des tirets bas.',
    'backup_remote_bucket' => 'Le nom du bucket compte 3 à 63 lettres minuscules, chiffres, points ou tirets, et commence et finit par une lettre ou un chiffre.',
    'backup_remote_path' => 'Le chemin commence par / et ne contient que des lettres, des chiffres, des points, des tirets, des tirets bas et des barres obliques.',
    'backup_remote_key_id' => 'La clé d\'accès ne contient pas d\'espace.',
    'backup_remote_secret' => 'La clé secrète ne contient pas de saut de ligne.',
    'backup_remote_secret_required' => 'La clé secrète est nécessaire pour activer le dépôt distant.',
    'database_restore_disabled' => 'La restauration depuis le Studio est désactivée sur cette installation (STUDIO_DATABASE_RESTORE).',
    'database_restore_confirm' => 'Saisissez le mot :word pour confirmer.',
    'database_restore_target_format' => 'L\'instant doit être une date et une heure ISO 8601 avec son décalage (2026-11-17T10:00:00Z).',
    'database_restore_target_future' => 'L\'instant à restaurer doit être dans le passé.',
    'database_restore_no_backup' => 'Aucune sauvegarde n\'est encore connue : rien ne peut être restauré.',
    'database_restore_target_too_old' => 'Aucune sauvegarde ne remonte aussi loin : le plus ancien instant restaurable est :date.',
    'database_restore_running' => 'Une restauration est déjà en attente ou en cours.',
];
