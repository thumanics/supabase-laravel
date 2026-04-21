<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Récupérer l'utilisateur greffe
$user = \App\Models\User::where('email', 'greffe@admin.com')->first();

if (! $user) {
    echo "Utilisateur greffe@admin.com non trouvé.\n";
    exit(1);
}

// Créer un token d'authentification
$token = $user->createToken('test-token')->plainTextToken;

echo "Token généré: {$token}\n\n";
echo "=== Utiliser cette commande curl ===\n\n";
echo "curl -X GET \"http://127.0.0.1:8000/api/roles\" \\\n";
echo "  -H \"Accept: application/json\" \\\n";
echo "  -H \"Content-Type: application/json\" \\\n";
echo "  -H \"Authorization: Bearer {$token}\"\n\n";

echo "=== Ou avec Laragon ===\n\n";
echo "curl -X GET \"http://ecjuemoa-project-backend.test/api/roles\" \\\n";
echo "  -H \"Accept: application/json\" \\\n";
echo "  -H \"Content-Type: application/json\" \\\n";
echo "  -H \"Authorization: Bearer {$token}\"\n\n";

echo "=== Récupération directe des rôles ===\n\n";
$roles = \App\Models\Roles::all();
echo "Nombre de rôles: ".$roles->count()."\n";
foreach ($roles as $role) {
    echo "- ID: {$role->id}, Name: {$role->name}, Display Name: {$role->display_name}\n";
}
