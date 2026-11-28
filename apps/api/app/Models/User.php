<?php

namespace App\Models;

use App\Helpers\MediaUrl;
use App\Http\Resources\CountryResource;
use App\Http\Resources\LanguageResource;
use App\Http\Resources\UsersResource;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use App\Observers\UserObserver;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use BenBjurstrom\Otpz\Models\Concerns\HasOtps;
use BenBjurstrom\Otpz\Models\Concerns\Otpable;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Spatie\MediaLibrary\HasMedia; // AJOUTER CECI
use Spatie\MediaLibrary\InteractsWithMedia; // AJOUTER CECI
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Traits\HasRoles;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;
use SupabaseLaravel\Rls\Eloquent\PermittedColumnsQuery;
use SupabaseLaravel\Storage\Concerns\HasStorageObjects;
use SupabaseLaravel\Storage\Contracts\LinksStorageObjects;

/**
 * @property Carbon|null $phone_verified_at when the account proved it holds its phone number (packages/auth)
 */
#[ObservedBy(UserObserver::class)]
class User extends Authenticatable implements HasMedia, LinksStorageObjects, MustVerifyEmail, Otpable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasOtps, HasRoles, HasSlug, HasStorageObjects, InteractsWithMedia, Notifiable;

    protected $guard_name = 'api';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    /**
     * Security-sensitive columns are deliberately NOT mass assignable and must be
     * set explicitly by trusted code paths: `role` (roles go through Spatie),
     * `is_blocked` (UsersController::blockUser, or performUpdate for an
     * administrator; consequences in UserObserver), `otp_enabled` / `otp_status_auth`
     * (OtpController), `session_user_second` (ResponseServer at login). Orion
     * fills models from the raw request, so anything listed here can be written
     * by whoever passes the policy.
     */
    protected $fillable = [
        'uuid',
        'last_name',
        'first_name',
        'photo',
        'email',
        'confirmed',
        'password',
        'birthday',
        'phone',
        'slug',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // packages/auth: served as `user_metadata` / `app_metadata` by /auth/v1 only.
        'raw_user_meta_data',
        'raw_app_meta_data',
        // Secret of the e-mail verification link (EmailVerifyController).
        'email_verification_nonce',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'birthday' => 'date',
            'is_blocked' => 'boolean',
            // packages/auth: temporary ban and invitation (administrative columns).
            'banned_until' => 'datetime',
            'invited_at' => 'datetime',
            // packages/auth: never fillable, written with forceFill.
            'raw_user_meta_data' => 'array',
            'raw_app_meta_data' => 'array',
        ];
    }

    /**
     * users.password and remember_token are not granted to anon /
     * authenticated (config rls.grants.secret_columns):
     * under those roles (the `rls` middleware, Rls::asUser()) the queries name
     * the columns the role reads instead of `select *`, which PostgreSQL would
     * refuse. Outside them, and as the service role, nothing changes.
     */
    protected function newBaseQueryBuilder(): QueryBuilder
    {
        return PermittedColumnsQuery::forModel($this);
    }

    public function getSlugOptions(): SlugOptions
    {
        // Choisissez le champ (ou les champs) source pour votre slug.
        // 'username' est un bon candidat s'il existe et est unique.
        // Sinon, une combinaison de first_name et last_name est courant.
        return SlugOptions::create()
            ->generateSlugsFrom(['first_name', 'last_name']) // Ou par exemple ->generateSlugsFrom('email') ou un champ 'username'
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate(); // Optionnel: si vous ne voulez pas que le slug change si le nom/prénom change
    }

    /**
     * Get the user's full name.
     */
    public function getNameAttribute(): ?string
    {
        if ($this->first_name && $this->last_name) {
            return trim($this->first_name.' '.$this->last_name);
        }

        return $this->first_name ?? $this->last_name ?? null;
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function getOtpEnabledAttribute()
    {
        return DB::table('users')
            ->where('id', $this->id)
            ->value('otp_enabled') == 1;
    }

    public function getOtpEnabledAuth()
    {
        return DB::table('users')
            ->where('id', $this->id)
            ->value('otp_status_auth') == 1;
    }

    public function getUserOtpId()
    {
        return DB::table('otps')
            ->where('user_id', $this->id)
            ->orderBy('created_at', 'DESC')
            ->value('id');
    }

    public function getUserOtpStatus()
    {
        $otp = DB::table('otps')
            ->where('user_id', $this->id)
            ->orderByDesc('created_at') // Récupère le plus récent
            ->first(); // Prend le premier (le plus récent)

        if (! $otp) {
            return false; // Aucun OTP trouvé
        }

        // A validated code is marked USED by OtpController::verifyOtp (1 is
        // SUPERSEDED in the otpz enum, so the former check never matched).
        return (int) $otp->status === OtpStatus::USED->value;
    }

    public function toggleOtp(bool $status): void
    {
        $this->forceFill([
            'otp_enabled' => $status,
        ])->save();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('profils')
            ->acceptsMimeTypes(['image/png', 'image/jpg', 'image/jpeg', 'image/gif', 'image/webp'])
            ->singleFile()
            ->useDisk('profils');
    }

    /**
     * The URL of the profile photo kept by the media library, signed when it
     * is read: the column only holds the URL of the last upload, which
     * expires (a signed link of a private bucket). An account without a photo
     * costs no query; a listing preloads `media` (UsersController).
     */
    public function getPhotoAttribute($value)
    {
        if ($value === null && ! $this->relationLoaded('media')) {
            return null;
        }

        $media = $this->getFirstMedia('profils');

        return $media instanceof Media ? MediaUrl::of($media) : $value;
    }

    // app/Models/User.php
    public function languages()
    {
        return $this->belongsToMany(Language::class, 'user_languages')
            ->withPivot(['is_preferred'])
            ->withTimestamps();
    }

    /**
     * Récupère UNIQUEMENT la langue préférée de l'utilisateur
     * Retourne null si aucune langue n'est explicitement marquée comme préférée
     *
     * @return array|null Retourne un tableau avec les infos de la langue ou null
     */
    public function getPreferredLanguageUser()
    {
        $preferredLanguage = $this->languages()->where('is_preferred', true)->first();

        return $preferredLanguage; // Aucune langue préférée définie
    }

    public function getPermissions()
    {
        $permissions = $this->permissions;

        return $permissions;
    }

    /**
     * Récupère le code de langue préféré de l'utilisateur (pt, fr, en)
     */
    public function getLocale(): string
    {
        $preferredLanguage = $this->getPreferredLanguageUser();

        if ($preferredLanguage && $preferredLanguage->code) {
            return $preferredLanguage->code;
        }

        // Fallback sur la locale par défaut de l'application
        return config('app.locale', 'en');
    }

    public function getUserToken()
    {
        $personal_access_tokens = DB::table('personal_access_tokens')->where('tokenable_id', $this->id)->first();

        if (! $personal_access_tokens) {
            return null;
        }

        return $personal_access_tokens->token;
    }

    public function getUserInfo()
    {

        return new UsersResource($this);
    }

    public function getAllLanguagesFormatted()
    {
        return LanguageResource::collection(language::all());
    }

    public function getCountriesWithUsers()
    {
        // Retourne le pays de l'utilisateur courant sous forme de collection
        return CountryResource::collection(
            collect([$this->country])->filter() // Filtre les valeurs null
        );
    }

    public function getAllCountries()
    {
        // Retourne tous les pays depuis la table countries
        $countries = Country::all();

        return CountryResource::collection($countries);
    }

    public function conversations()
    {
        return $this->belongsToMany(Conversation::class, 'conversation_user');
    }

    public function unreadChatMessagesCount()
    {
        // Compte les messages non lus dans les conversations de l'utilisateur
        return $this->conversations()
            ->withCount(['messages as unread_messages_count' => function ($query) {
                $query->whereNull('read_at'); // Filtre pour les messages non lus
            }])
            ->get()
            ->sum('unread_messages_count'); // Somme des messages non lus dans toutes les conversations

    }

    public function documents()
    {
        return $this->hasMany(Document::class);
    }

    public function getMenu()
    {
        $role = $this->getRoleNames()->first(); // Avec Spatie HasRoles
        $menus = Menu::query()
            ->whereJsonContains('roles', $role)
            ->orderBy('id')
            ->get();

        return $menus;
    }

    /**
     * `is_blocked` is deliberately not mass assignable: update() silently
     * dropped it, so blocking / unblocking never changed anything.
     */
    public function blockUser(): bool
    {
        return $this->forceFill(['is_blocked' => true])->save();
    }

    public function unblockUser(): bool
    {
        return $this->forceFill(['is_blocked' => false])->save();
    }

    public function isBlocked(): bool
    {
        return $this->is_blocked === true;
    }

    public function toggleBlock(): bool
    {
        return $this->forceFill(['is_blocked' => ! $this->is_blocked])->save();
    }

    public function getFileSystemDefault(): string
    {
        return config('filesystems.default');
    }

    /**
     * An account changing its own e-mail address has to prove it owns the
     * new one: the address becomes unverified and a verification link is
     * sent to it. Otherwise any account could display a verified address it
     * never owned, and a hijacked session could redirect the password
     * resets. An administrator editing somebody else's account is trusted.
     */
    protected static function booted(): void
    {
        static::updating(function (User $user): void {
            if ($user->isDirty('email') && ! $user->isDirty('email_verified_at') && auth()->id() === $user->getKey()) {
                $user->email_verified_at = null;
                // The links sent to the previous address die with it
                // (EmailVerifyController looks the account up by this nonce;
                // a link is bound to the sha1 of its address anyway). The
                // uuid is the identity of the account (`sub` of its tokens
                // with AUTH_JWT_SUBJECT=uuid): it is never replaced.
                $user->email_verification_nonce = Str::random(40);
            }

            // A new phone number is not a proven one: sign-in by text
            // message only accepts a number verified by a code.
            if ($user->isDirty('phone') && ! $user->isDirty('phone_verified_at')) {
                $user->phone_verified_at = null;
            }
        });

        static::updated(function (User $user): void {
            if ($user->wasChanged('email') && $user->email_verified_at === null && auth()->id() === $user->getKey()) {
                $user->sendEmailVerificationNotification();
            }
        });
    }

    /**
     * Send the email verification notification.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    /**
     * Send the password reset notification.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
