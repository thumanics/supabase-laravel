<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Sso;

use Illuminate\Support\Facades\Cache;
use OneLogin\Saml2\AuthnRequest;
use OneLogin\Saml2\Constants;
use OneLogin\Saml2\IdPMetadataParser;
use OneLogin\Saml2\Response;
use OneLogin\Saml2\Settings;
use OneLogin\Saml2\Utils;
use SupabaseLaravel\Auth\Exceptions\SsoException;
use SupabaseLaravel\Auth\Models\SsoProvider;
use Throwable;

/**
 * SAML 2.0 service provider, SP-initiated only: the request goes out by
 * the HTTP-Redirect binding, the answer comes back by HTTP-POST on the
 * assertion consumer service. Parsing and signature checks are those of
 * onelogin/php-saml in strict mode; on top of it this class requires that
 * the answer names the request it follows, that the audience is this
 * service provider, that SHA-1 signatures are refused and that an
 * assertion is taken once.
 */
class SamlClient
{
    private const REPLAY_PREFIX = 'supabase-auth:sso-saml-assertion:';

    /** Attribute names the usual providers send the e-mail and the names under. */
    private const FIRST_NAME = ['givenName', 'firstName', 'first_name', 'urn:oid:2.5.4.42', 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname'];

    private const LAST_NAME = ['sn', 'surname', 'lastName', 'last_name', 'urn:oid:2.5.4.4', 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname'];

    public function __construct(private readonly SsoService $sso) {}

    public static function available(): bool
    {
        return class_exists(Settings::class);
    }

    /** Entity id of this service provider for the given identity provider; also where its metadata is served. */
    public function entityId(SsoProvider $provider): string
    {
        return $this->sso->endpoint('sso/saml/metadata/'.$provider->id);
    }

    /** Assertion consumer service URL to register at the identity provider. */
    public function acsUrl(SsoProvider $provider): string
    {
        return $this->sso->endpoint('sso/saml/acs/'.$provider->id);
    }

    /**
     * The authentication request: where to send the browser, and the id
     * the answer must name.
     *
     * @return array{url: string, id: string}
     *
     * @throws SsoException
     */
    public function request(SsoProvider $provider, string $relayState): array
    {
        try {
            $settings = $this->settings($provider);
            $request = new AuthnRequest($settings);
            $destination = (string) $settings->getIdPSSOUrl();

            return [
                'url' => $destination.(str_contains($destination, '?') ? '&' : '?').http_build_query([
                    'SAMLRequest' => $request->getRequest(),
                    'RelayState' => $relayState,
                ]),
                'id' => $request->getId(),
            ];
        } catch (Throwable $exception) {
            throw new SsoException('provider_misconfigured', detail: $exception->getMessage());
        }
    }

    /**
     * @throws SsoException
     */
    public function metadata(SsoProvider $provider): string
    {
        try {
            $settings = $this->settings($provider);
            $metadata = $settings->getSPMetadata();

            if ($settings->validateMetadata($metadata) !== []) {
                throw new SsoException('provider_misconfigured', detail: 'The generated metadata is invalid.');
            }

            return $metadata;
        } catch (SsoException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new SsoException('provider_misconfigured', detail: $exception->getMessage());
        }
    }

    /**
     * Who a SAML response names, once it is proven to be the answer of
     * the provider to the request `$requestId`.
     *
     * @return array{subject: string, email: string, first_name: ?string, last_name: ?string}
     *
     * @throws SsoException
     */
    public function identity(SsoProvider $provider, string $samlResponse, string $requestId): array
    {
        if ($requestId === '') {
            throw $this->invalid('No request is known for this answer.');
        }

        try {
            $settings = $this->settings($provider);
            $response = $this->validated($provider, $settings, $samlResponse, $requestId);

            $document = $response->getXMLDocument();
            $audiences = $response->getAudiences();
            $assertionId = $response->getAssertionId();
            $nameId = $response->getNameId();
            $attributes = $response->getAttributes();
            $expires = (int) $response->getAssertionNotOnOrAfter();
        } catch (SsoException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->invalid($exception->getMessage());
        }

        // The library accepts an assertion without any audience.
        if (! in_array($this->entityId($provider), $audiences, true)) {
            throw $this->invalid('The assertion is not addressed to this service provider.');
        }

        // The library compares the destination by prefix only.
        $destination = (string) $document->documentElement?->getAttribute('Destination');

        if ($destination !== '' && $destination !== $this->acsUrl($provider)) {
            throw $this->invalid('The response was sent to another address.');
        }

        foreach (['SignatureMethod', 'DigestMethod'] as $element) {
            foreach ($document->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', $element) as $node) {
                if (str_ends_with(strtolower($node->getAttribute('Algorithm')), 'sha1')) {
                    throw $this->invalid('SHA-1 signatures are not accepted.');
                }
            }
        }

        // One assertion opens one session: its id is remembered until it
        // could no longer be valid (and an hour at least).
        $ttl = max(3600, $expires - time() + Constants::ALLOWED_CLOCK_DRIFT);

        if (! is_string($assertionId) || $assertionId === ''
            || ! Cache::add(self::REPLAY_PREFIX.hash('sha256', $provider->id.'|'.$assertionId), true, now()->addSeconds($ttl))) {
            throw $this->invalid('The assertion has no id or was already used.');
        }

        $emailAttribute = $provider->text('email_attribute');
        $email = $emailAttribute === '' ? $nameId : $this->first($attributes, [$emailAttribute]);

        if (! is_string($nameId) || $nameId === '') {
            throw $this->invalid('The assertion has no NameID.');
        }

        if (! is_string($email) || $email === '') {
            throw new SsoException('email_missing', 'The provider did not give an e-mail address.', 403);
        }

        return [
            'subject' => $nameId,
            'email' => $email,
            'first_name' => $this->first($attributes, self::FIRST_NAME),
            'last_name' => $this->first($attributes, self::LAST_NAME),
        ];
    }

    /**
     * Entity id, sign-on URL and signing certificates read from the
     * metadata document of an identity provider.
     *
     * @return array{idp_entity_id: string, idp_sso_url: string, idp_certificates: list<string>}|null
     */
    public function fromMetadata(string $xml): ?array
    {
        try {
            $idp = IdPMetadataParser::parseXML($xml)['idp'] ?? [];
        } catch (Throwable) {
            return null;
        }

        $certificates = array_values(array_filter(
            (array) ($idp['x509certMulti']['signing'] ?? [$idp['x509cert'] ?? null]),
            fn (mixed $certificate): bool => is_string($certificate) && $certificate !== '',
        ));

        $entityId = $idp['entityId'] ?? null;
        $url = $idp['singleSignOnService']['url'] ?? null;

        $certificates = array_values(array_filter(array_map(self::pem(...), $certificates)));

        if (! is_string($entityId) || $entityId === '' || ! is_string($url) || $url === '' || $certificates === []) {
            return null;
        }

        return ['idp_entity_id' => $entityId, 'idp_sso_url' => $url, 'idp_certificates' => $certificates];
    }

    /**
     * A certificate as it is stored: PEM, whatever form it was pasted in.
     * Null when it is not an X.509 certificate.
     */
    public static function pem(string $certificate): ?string
    {
        $pem = Utils::formatCert($certificate, true);

        return @openssl_x509_read($pem) === false ? null : $pem;
    }

    /**
     * The library reads the address the answer arrived at from $_SERVER
     * and from statics, to compare it with `Destination` and `Recipient`.
     * Both are given the URL the provider was told to post to, for the
     * time of the check: behind a proxy, or in a long-running worker, the
     * globals do not describe the public address of this request.
     */
    private function validated(SsoProvider $provider, Settings $settings, string $samlResponse, string $requestId): Response
    {
        $acs = parse_url($this->acsUrl($provider));
        $scheme = is_array($acs) ? strtolower((string) ($acs['scheme'] ?? 'https')) : 'https';
        $previous = $_SERVER['REQUEST_URI'] ?? null;
        $previousQuery = $_SERVER['QUERY_STRING'] ?? null;

        try {
            Utils::setSelfProtocol($scheme);
            Utils::setSelfHost(is_array($acs) ? (string) ($acs['host'] ?? '') : '');
            Utils::setSelfPort(is_array($acs) ? ($acs['port'] ?? ($scheme === 'https' ? 443 : 80)) : 443);
            $_SERVER['REQUEST_URI'] = is_array($acs) ? (string) ($acs['path'] ?? '/') : '/';
            unset($_SERVER['QUERY_STRING']);

            $response = new Response($settings, $samlResponse);

            if (! $response->isValid($requestId)) {
                throw $this->invalid((string) $response->getError());
            }

            return $response;
        } finally {
            Utils::setBaseURL('');

            if ($previous === null) {
                unset($_SERVER['REQUEST_URI']);
            } else {
                $_SERVER['REQUEST_URI'] = $previous;
            }

            if ($previousQuery !== null) {
                $_SERVER['QUERY_STRING'] = $previousQuery;
            }
        }
    }

    private function settings(SsoProvider $provider): Settings
    {
        $certificates = array_values(array_filter((array) $provider->setting('idp_certificates', []), 'is_string'));

        return new Settings([
            // Strict: unsigned, misaddressed, expired or malformed answers are refused.
            'strict' => true,
            'debug' => false,
            'sp' => [
                'entityId' => $this->entityId($provider),
                'assertionConsumerService' => ['url' => $this->acsUrl($provider), 'binding' => Constants::BINDING_HTTP_POST],
                'NameIDFormat' => $provider->text('name_id_format', Constants::NAMEID_UNSPECIFIED),
            ],
            'idp' => [
                'entityId' => $provider->text('idp_entity_id'),
                'singleSignOnService' => ['url' => $provider->text('idp_sso_url'), 'binding' => Constants::BINDING_HTTP_REDIRECT],
                'x509certMulti' => ['signing' => $certificates],
            ],
            'security' => [
                // This service provider has no key of its own: requests are
                // not signed and assertions are not encrypted.
                'authnRequestsSigned' => false,
                // The response or the assertion must be signed (strict mode);
                // which one is left to the provider.
                'wantMessagesSigned' => false,
                'wantAssertionsSigned' => false,
                'wantNameId' => true,
                'wantXMLValidation' => true,
                'destinationStrictlyMatches' => true,
                'rejectUnsolicitedResponsesWithInResponseTo' => true,
                // Asking for a password context makes providers that used
                // another method (MFA, certificate) answer with an error.
                'requestedAuthnContext' => false,
            ],
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @param  list<string>  $names
     */
    private function first(array $attributes, array $names): ?string
    {
        foreach ($names as $name) {
            $value = $attributes[$name] ?? null;
            $value = is_array($value) ? ($value[0] ?? null) : $value;

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function invalid(string $detail): SsoException
    {
        return new SsoException('invalid_saml_response', 'The identity provider answer could not be verified.', 400, $detail);
    }
}
