<?php

return [
    'invalid_name' => 'Le nom du secret est invalide (lettres, chiffres, « . _ : - », 2 à 159 caractères).',
    'empty_value' => 'La valeur du secret est obligatoire.',
    'not_found' => 'Secret introuvable.',
    'in_use' => 'Ce secret est utilisé par un composant de la plateforme : détachez-le d’abord.',
    'unknown_version' => 'Cette version n’existe plus.',
    'undecryptable' => 'Ce secret ne peut pas être déchiffré avec la clé maître actuelle.',
    'pat_created_title' => 'Nouveau jeton d’accès créé',
    'pat_created' => 'Le jeton d’accès « :name » a été créé sur votre compte. Si ce n’est pas vous, révoquez-le dans Paramètres > Sécurité.',
    'pat_revoked_title' => 'Jetons d’accès révoqués',
    'pat_revoked' => '{1} :count jeton d’accès de votre compte a été révoqué après une modification de la sécurité de votre compte. Créez-en un nouveau si nécessaire.|[2,*] :count jetons d’accès de votre compte ont été révoqués après une modification de la sécurité de votre compte. Créez-en de nouveaux si nécessaire.',
    'pat_invalid_token' => 'Jeton d’accès invalide ou révoqué.',
    'pat_token_expired' => 'Ce jeton d’accès a expiré.',
    'pat_ip_not_allowed' => 'Ce jeton n’est pas autorisé depuis cette adresse IP.',
    'pat_rate_limited' => 'Trop de requêtes pour ce jeton d’accès.',
    'pat_insufficient_scope' => 'Ce jeton d’accès n’a pas la portée nécessaire pour cette requête.',
    'pat_user_blocked' => 'Votre compte est bloqué.',
    'impersonation_forbidden' => 'Action refusée pendant une session « voir en tant que ».',
];
