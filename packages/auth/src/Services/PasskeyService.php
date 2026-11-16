<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services;

use Cose\Algorithm\Manager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\RSA\RS256;
use Cose\Algorithms;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Psr\Log\LoggerInterface;
use SupabaseLaravel\Auth\Models\WebAuthnCredential;
use SupabaseLaravel\Auth\Support\Users;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AttestationStatement\PackedAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Passkeys (WebAuthn), on top of web-auth/webauthn-lib.
 *
 * Two ceremonies: a registration (the authenticator creates a key pair for
 * this site and hands over the public key) and an assertion (it signs a
 * challenge with the private key). Both start with options the server
 * builds and keeps: the challenge the answer is checked against is always
 * the one stored here, never one the client sends back. It lives a few
 * minutes and is spent by the first answer, right or wrong.
 *
 * A ceremony belongs to a scope so that an answer cannot be carried from
 * one use to another: `passkey` for /auth/v1/passkeys, `mfa` for the
 * `webauthn` second factor.
 */
class PasskeyService
{
    public const SCOPE_PASSKEY = 'passkey';

    public const SCOPE_MFA = 'mfa';

    private ?SerializerInterface $serializer = null;

    private ?CeremonyStepManagerFactory $steps = null;

    public function __construct(
        private readonly Cache $cache,
        private readonly Config $config,
        private readonly LoggerInterface $log,
    ) {}

    /** The library is a dependency of the application, not of this package. */
    public static function available(): bool
    {
        return class_exists(CeremonyStepManagerFactory::class);
    }

    public function enabled(): bool
    {
        return (bool) $this->config->get('supabase-auth.webauthn.enabled', false) && self::available();
    }

    /**
     * @return Collection<int, WebAuthnCredential>
     */
    public function credentialsOf(Authenticatable $user): Collection
    {
        return WebAuthnCredential::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->orderBy('created_at')
            ->get();
    }

    /**
     * Starts a registration: the PublicKeyCredentialCreationOptions for
     * navigator.credentials.create(), binary members base64url encoded.
     *
     * @return array<string, mixed>
     */
    public function registrationOptions(Authenticatable $user, string $scope = self::SCOPE_PASSKEY, ?string $friendlyName = null): array
    {
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create(id: $this->relyingPartyId()),
            PublicKeyCredentialUserEntity::create($this->accountName($user), $this->userHandle($user), $this->displayName($user)),
            random_bytes(32),
            [
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_ES256),
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_RS256),
            ],
            AuthenticatorSelectionCriteria::create(
                null,
                AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            // An authenticator already registered for the account is not registered twice.
            $this->descriptorsOf($user),
            $this->timeout(),
        );

        $json = $this->toJson($options);
        $this->cache->put($this->userKey('register', $scope, $user), ['options' => $json, 'name' => $friendlyName], $this->ttl());

        $public = $this->decoded($json);
        $public['rp'] = ['id' => $this->relyingPartyId(), 'name' => (string) $this->config->get('supabase-auth.webauthn.rp_name', $this->relyingPartyId())];

        return $public;
    }

    /**
     * Ends a registration with the answer of navigator.credentials.create().
     * Null when the answer is refused: no ceremony pending, wrong challenge
     * or origin, user not verified, credential already known...
     *
     * @param  array<array-key, mixed>  $response
     */
    public function register(Authenticatable $user, array $response, string $scope = self::SCOPE_PASSKEY, ?string $friendlyName = null): ?WebAuthnCredential
    {
        $pending = $this->spend($this->userKey('register', $scope, $user));

        if ($pending === null) {
            return null;
        }

        try {
            $options = $this->serializer()->deserialize($pending['options'], PublicKeyCredentialCreationOptions::class, 'json');
            $credential = $this->credentialFrom($response);

            if (! $credential->response instanceof AuthenticatorAttestationResponse) {
                return null;
            }

            $record = AuthenticatorAttestationResponseValidator::create($this->steps()->creationCeremony())
                ->check($credential->response, $options, $this->relyingPartyId());
        } catch (Throwable $exception) {
            $this->refused('registration', $exception);

            return null;
        }

        $credentialId = Base64UrlSafe::encodeUnpadded($record->publicKeyCredentialId);

        // A credential id belongs to one account: the same one registered
        // again, here or elsewhere, is refused.
        if (WebAuthnCredential::query()->where('credential_id', $credentialId)->exists()) {
            return null;
        }

        $name = $friendlyName ?? (is_string($pending['name'] ?? null) ? $pending['name'] : null);
        $aaguid = $record->aaguid->toRfc4122();

        return WebAuthnCredential::query()->create([
            'user_id' => $user->getAuthIdentifier(),
            'credential_id' => $credentialId,
            'public_key' => Base64UrlSafe::encodeUnpadded($record->credentialPublicKey),
            'sign_count' => $record->counter,
            'transports' => array_values($record->transports),
            // All zeros is what an authenticator answers when it does not say what it is.
            'aaguid' => $aaguid === '00000000-0000-0000-0000-000000000000' ? null : $aaguid,
            'backup_eligible' => $record->backupEligible,
            'backed_up' => $record->backupStatus,
            'friendly_name' => $name !== null && trim($name) !== '' ? mb_substr(trim($name), 0, 128) : null,
        ]);
    }

    /**
     * Starts a sign-in nobody is signed in for. Without an e-mail the
     * authenticator offers the passkeys it holds for this site (discoverable
     * credentials); with one, only the passkeys of that account are asked for.
     *
     * The handle names the ceremony: the client sends it back with the
     * answer, and it only gives access to the challenge stored here.
     *
     * @return array{handle: string, options: array<string, mixed>}
     */
    public function signInOptions(?string $email = null): array
    {
        $allowed = [];

        if ($email !== null && trim($email) !== '') {
            $user = Users::provider()->retrieveByCredentials(['email' => trim($email)]);
            $allowed = $user === null ? [] : $this->descriptorsOf($user);

            // An address without passkey gets a made-up one, the same at
            // every call, so the answer does not plainly tell which addresses
            // have an account. It is no perfect disguise: an account with
            // several passkeys still looks different.
            if ($allowed === []) {
                $allowed = [PublicKeyCredentialDescriptor::create(
                    PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                    hash_hmac('sha256', 'passkey-decoy|'.Str::lower(trim($email)), (string) $this->config->get('app.key'), true),
                    [PublicKeyCredentialDescriptor::AUTHENTICATOR_TRANSPORT_INTERNAL, PublicKeyCredentialDescriptor::AUTHENTICATOR_TRANSPORT_HYBRID],
                )];
            }
        }

        $handle = Str::random(64);
        $json = $this->toJson($this->requestOptions($allowed));
        $this->cache->put($this->handleKey($handle), ['options' => $json], $this->ttl());

        return ['handle' => $handle, 'options' => $this->decoded($json)];
    }

    /**
     * Ends a sign-in with the answer of navigator.credentials.get(): the
     * passkey that signed, whose `user_id` is the account. Null when refused.
     *
     * @param  array<array-key, mixed>  $response
     */
    public function signIn(string $handle, array $response): ?WebAuthnCredential
    {
        $pending = $this->spend($this->handleKey($handle));

        return $pending === null ? null : $this->verifyAssertion($pending['options'], $response, null);
    }

    /**
     * Starts an assertion for a signed-in account (second factor).
     *
     * @return array<string, mixed>
     */
    public function assertionOptions(Authenticatable $user, string $scope = self::SCOPE_MFA): array
    {
        $json = $this->toJson($this->requestOptions($this->descriptorsOf($user)));
        $this->cache->put($this->userKey('assert', $scope, $user), ['options' => $json], $this->ttl());

        return $this->decoded($json);
    }

    /**
     * Ends an assertion of a signed-in account: only one of ITS passkeys is accepted.
     *
     * @param  array<array-key, mixed>  $response
     */
    public function assert(Authenticatable $user, array $response, string $scope = self::SCOPE_MFA): ?WebAuthnCredential
    {
        $pending = $this->spend($this->userKey('assert', $scope, $user));

        return $pending === null ? null : $this->verifyAssertion($pending['options'], $response, $user);
    }

    /**
     * @param  array<array-key, mixed>  $response
     */
    private function verifyAssertion(string $optionsJson, array $response, ?Authenticatable $owner): ?WebAuthnCredential
    {
        try {
            $options = $this->serializer()->deserialize($optionsJson, PublicKeyCredentialRequestOptions::class, 'json');
            $credential = $this->credentialFrom($response);

            if (! $credential->response instanceof AuthenticatorAssertionResponse) {
                return null;
            }

            $stored = WebAuthnCredential::query()
                ->where('credential_id', Base64UrlSafe::encodeUnpadded($credential->rawId))
                ->first();

            if ($stored === null || ($owner !== null && (string) $stored->user_id !== (string) $owner->getAuthIdentifier())) {
                return null;
            }

            $record = $this->recordOf($stored);

            // Nobody was named before the ceremony (empty allow list): the
            // authenticator itself must name the account, and it has to be
            // the owner of the credential. Otherwise the allow list already
            // restricted the answer to the passkeys of one account.
            $userHandle = $options->allowCredentials === [] ? null : $record->userHandle;

            // Checks, among the rest, the challenge, the origin, the relying
            // party, that the user was verified, the signature, and that the
            // signature counter went up (a counter going back is the mark of
            // a cloned authenticator).
            $record = AuthenticatorAssertionResponseValidator::create($this->steps()->requestCeremony())
                ->check($record, $credential->response, $options, $this->relyingPartyId(), $userHandle);
        } catch (Throwable $exception) {
            $this->refused('assertion', $exception);

            return null;
        }

        $stored->forceFill([
            'sign_count' => $record->counter,
            'backup_eligible' => $record->backupEligible,
            'backed_up' => $record->backupStatus,
            'last_used_at' => now(),
        ])->save();

        return $stored;
    }

    /**
     * @param  list<PublicKeyCredentialDescriptor>  $allowed
     */
    private function requestOptions(array $allowed): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            $this->relyingPartyId(),
            $allowed,
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            $this->timeout(),
        );
    }

    /**
     * @return list<PublicKeyCredentialDescriptor>
     */
    private function descriptorsOf(Authenticatable $user): array
    {
        return array_values($this->credentialsOf($user)
            ->map(fn (WebAuthnCredential $credential): PublicKeyCredentialDescriptor => PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                Base64UrlSafe::decodeNoPadding($credential->credential_id),
                $credential->transports ?? [],
            ))
            ->all());
    }

    /** What the library needs of a stored passkey to check an assertion. */
    private function recordOf(WebAuthnCredential $credential): CredentialRecord
    {
        return CredentialRecord::create(
            Base64UrlSafe::decodeNoPadding($credential->credential_id),
            PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            $credential->transports ?? [],
            'none',
            EmptyTrustPath::create(),
            Uuid::fromString($credential->aaguid ?? '00000000-0000-0000-0000-000000000000'),
            Base64UrlSafe::decodeNoPadding($credential->public_key),
            (string) $credential->user_id,
            $credential->sign_count,
            null,
            $credential->backup_eligible,
            $credential->backed_up,
            true,
        );
    }

    /**
     * @param  array<array-key, mixed>  $response
     */
    private function credentialFrom(array $response): PublicKeyCredential
    {
        return $this->serializer()->deserialize(json_encode($response, JSON_THROW_ON_ERROR), PublicKeyCredential::class, 'json');
    }

    /**
     * The pending ceremony stored under the key, which stops existing. Two
     * answers sent at the same instant cannot both get it: only the first
     * one marks the challenge as spent.
     *
     * @return array{options: string, name?: mixed}|null
     */
    private function spend(string $key): ?array
    {
        $pending = $this->cache->get($key);

        if (! is_array($pending) || ! is_string($pending['options'] ?? null)) {
            return null;
        }

        $this->cache->forget($key);

        if (! $this->cache->add('supabase-auth:webauthn:spent:'.hash('sha256', $pending['options']), true, $this->ttl())) {
            return null;
        }

        return ['options' => $pending['options'], 'name' => $pending['name'] ?? null];
    }

    private function toJson(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): string
    {
        return $this->serializer()->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => JSON_THROW_ON_ERROR,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decoded(string $json): array
    {
        /** @var array<string, mixed> $options */
        $options = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $options;
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory($this->attestationFormats()))->create();
    }

    private function steps(): CeremonyStepManagerFactory
    {
        if ($this->steps === null) {
            $this->steps = new CeremonyStepManagerFactory;
            $this->steps->setAllowedOrigins($this->origins());
            $this->steps->setAlgorithmManager($this->algorithms());
            $this->steps->setAttestationStatementSupportManager($this->attestationFormats());
        }

        return $this->steps;
    }

    /**
     * No attestation is asked for (`none`): the site does not need to know
     * the make of the authenticator. `packed` is read as well because a
     * browser may leave the self-attestation of an authenticator as it is.
     */
    private function attestationFormats(): AttestationStatementSupportManager
    {
        return AttestationStatementSupportManager::create([
            NoneAttestationStatementSupport::create(),
            PackedAttestationStatementSupport::create($this->algorithms()),
        ]);
    }

    private function algorithms(): Manager
    {
        return Manager::create()->add(ES256::create(), RS256::create());
    }

    private function relyingPartyId(): string
    {
        return (string) $this->config->get('supabase-auth.webauthn.rp_id', 'localhost');
    }

    /**
     * @return list<string>
     */
    private function origins(): array
    {
        $origins = $this->config->get('supabase-auth.webauthn.origins', []);
        $origins = is_string($origins) ? explode(',', $origins) : (array) $origins;

        return array_values(array_filter(array_map(
            static fn (mixed $origin): string => is_string($origin) ? rtrim(trim($origin), '/') : '',
            $origins,
        )));
    }

    private function ttl(): int
    {
        return max(30, (int) $this->config->get('supabase-auth.webauthn.challenge_ttl_seconds', 300));
    }

    /**
     * How long the browser waits for the authenticator, in milliseconds.
     *
     * @return positive-int
     */
    private function timeout(): int
    {
        return max(1, (int) $this->config->get('supabase-auth.webauthn.timeout_ms', 60000));
    }

    /**
     * The id the authenticator stores with the passkey and gives back at
     * sign-in. It must not say who the person is: the key of the account,
     * not its address.
     */
    private function userHandle(Authenticatable $user): string
    {
        return (string) $user->getAuthIdentifier();
    }

    private function accountName(Authenticatable $user): string
    {
        $email = $user instanceof Model ? $user->getAttribute('email') : null;

        return is_string($email) && $email !== '' ? $email : $this->userHandle($user);
    }

    private function displayName(Authenticatable $user): string
    {
        $name = '';

        if ($user instanceof Model) {
            $parts = array_filter([$user->getAttribute('first_name'), $user->getAttribute('last_name')], 'is_string');
            $name = trim(implode(' ', $parts));
        }

        return $name !== '' ? $name : $this->accountName($user);
    }

    private function userKey(string $ceremony, string $scope, Authenticatable $user): string
    {
        return 'supabase-auth:webauthn:'.$ceremony.':'.$scope.':'.$user->getAuthIdentifier();
    }

    private function handleKey(string $handle): string
    {
        return 'supabase-auth:webauthn:signin:'.hash('sha256', $handle);
    }

    private function refused(string $ceremony, Throwable $exception): void
    {
        $this->log->notice('supabase-auth: passkey '.$ceremony.' refused', ['reason' => $exception->getMessage()]);
    }
}
