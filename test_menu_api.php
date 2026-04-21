<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Récupérer un menu pour voir les rôles
$menu = \App\Models\Menu::first();

if ($menu) {
    echo "Menu trouvé: {$menu->name}\n";
    echo "Roles (name): ".json_encode($menu->roles)."\n\n";

    // Récupérer les display_name des rôles
    if ($menu->roles && is_array($menu->roles)) {
        $roles = \Spatie\Permission\Models\Role::whereIn('name', $menu->roles)->get();
        $displayNames = $roles->pluck('display_name')->toArray();
        echo "Roles (display_name): ".json_encode($displayNames)."\n";
    }
} else {
    echo "Aucun menu trouvé.\n";
}
