<?php

namespace App\Providers;

use App\Models\Asset;
use App\Models\AssetAlert;
use App\Models\AssetMetric;
use App\Models\Category;
use App\Models\Country;
use App\Models\Document;
use App\Models\EmailTempDetail;
use App\Models\Language;
use App\Models\Menu;
use App\Models\MetricImport;
use App\Models\Module;
use App\Models\Permissions;
use App\Models\Portfolio;
use App\Models\PortfolioReport;
use App\Models\Roles;
use App\Models\User;
use App\Policies\AssetAlertPolicy;
use App\Policies\AssetMetricPolicy;
use App\Policies\AssetPolicy;
use App\Policies\CategoryPolicy;
use App\Policies\CountryPolicy;
use App\Policies\DocumentPolicy;
use App\Policies\EmailTempDetailPolicy;
use App\Policies\LanguagePolicy;
use App\Policies\MenuPolicy;
use App\Policies\MetricImportPolicy;
use App\Policies\ModulePolicy;
use App\Policies\PermissionPolicy;
use App\Policies\PortfolioPolicy;
use App\Policies\PortfolioReportPolicy;
use App\Policies\RolePolicy;
use App\Policies\UserPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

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
        Portfolio::class => PortfolioPolicy::class,
        Asset::class => AssetPolicy::class,
        AssetMetric::class => AssetMetricPolicy::class,
        AssetAlert::class => AssetAlertPolicy::class,
        MetricImport::class => MetricImportPolicy::class,
        PortfolioReport::class => PortfolioReportPolicy::class,
    ];

    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        //
    }
}
