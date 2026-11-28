<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\Country;
use App\Models\Document;
use App\Models\EmailTempDetail;
use App\Models\Language;
use App\Models\Menu;
use App\Models\Module;
use App\Models\Permissions;
use App\Models\Roles;
use App\Models\User;
use App\Policies\CategoryPolicy;
use App\Policies\CountryPolicy;
use App\Policies\DocumentPolicy;
use App\Policies\EmailTempDetailPolicy;
use App\Policies\LanguagePolicy;
use App\Policies\MenuPolicy;
use App\Policies\ModulePolicy;
use App\Policies\PermissionPolicy;
use App\Policies\RolePolicy;
use App\Policies\UserPolicy;
use App\Services\SupabaseAccountFlows;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use SupabaseLaravel\Auth\Contracts\AccountFlows;

class AuthServiceProvider extends ServiceProvider
{
    protected $policies = [
        Document::class => DocumentPolicy::class,
        User::class => UserPolicy::class,
        Category::class => CategoryPolicy::class,
        Menu::class => MenuPolicy::class,
        Module::class => ModulePolicy::class,
        Language::class => LanguagePolicy::class,
        Country::class => CountryPolicy::class,
        Roles::class => RolePolicy::class,
        Permissions::class => PermissionPolicy::class,
        EmailTempDetail::class => EmailTempDetailPolicy::class,
    ];

    public function register(): void
    {
        // The GoTrue endpoints of packages/auth (/auth/v1/signup, /recover...)
        // go through the services of the application.
        $this->app->bind(AccountFlows::class, SupabaseAccountFlows::class);
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        //
    }
}
