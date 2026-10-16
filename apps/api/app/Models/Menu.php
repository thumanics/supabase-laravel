<?php

namespace App\Models;

use App\Observers\MenuObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Sluggable\SlugOptions;

#[ObservedBy(MenuObserver::class)]
class Menu extends Model
{
    protected $fillable = [
        'name',
        'icon',
        'color',
        'route',
        'roles',
        'slug',
        'category_id',
        'order',
        'disable',
        'description',
    ];

    protected $casts = [
        'roles' => 'array',
        'disable' => 'integer',
        'description' => 'array',
    ];

    /**
     * Get description for a specific locale
     */
    public function getDescriptionForLocale(string $locale = 'fr'): ?string
    {
        $descriptions = $this->description;
        if (! is_array($descriptions)) {
            return null;
        }

        return $descriptions[$locale] ?? $descriptions['fr'] ?? null;
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function getSlugOptions(): SlugOptions
    {

        return SlugOptions::create()
            ->generateSlugsFrom(['name']) // Ou par exemple ->generateSlugsFrom('email') ou un champ 'username'
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate(); // Optionnel: si vous ne voulez pas que le slug change si le nom/prénom change
    }
}
