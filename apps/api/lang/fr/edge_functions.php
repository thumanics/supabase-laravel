<?php

return [
    'disabled' => 'Les fonctions edge ne sont pas activées sur cette installation.',
    'not_found' => 'Fonction introuvable.',
    'unauthorized' => 'Cette fonction demande un utilisateur connecté ou une clé d’API du projet.',
    'unreachable' => 'Le moteur des fonctions edge est injoignable.',
    'timeout' => 'La fonction n’a pas répondu à temps.',
    'storage' => 'Le code de la fonction n’a pas pu être écrit : :reason',
    'reserved' => 'Ce nom est réservé.',
    'slug' => 'Le nom d’une fonction est fait de lettres, de chiffres, de « - » et de « _ », commence par une lettre ou un chiffre (63 caractères au plus).',
    'path' => 'Le chemin :path n’est pas accepté (un chemin relatif de noms simples, sans « .. » ni fichier caché).',
    'extension' => 'Le fichier :path n’a pas une extension acceptée.',
    'duplicate' => 'Le fichier :path figure deux fois.',
    'too_large' => 'Les fichiers d’une fonction pèsent :max octets au plus.',
    'entrypoint' => 'Le point d’entrée :path ne fait pas partie des fichiers.',
    'confirm' => 'Redonnez le nom de la fonction (confirm) pour la supprimer.',
    'relay_secret_required' => 'En mode multi-projets, les fonctions edge demandent FUNCTIONS_RELAY_SECRET (la même valeur sur l’API et sur le moteur).',
    'invalid_path' => 'Le chemin après le nom de la fonction ne peut pas contenir de segment « . » ou « .. ».',
];
