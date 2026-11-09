<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\DataProvider;
use SupabaseLaravel\Webhooks\Support\UrlPolicy;
use Tests\TestCase;

/**
 * The anti-SSRF policy must fail closed: every spelling of a loopback or
 * private address that curl understands is refused, and a host the DNS
 * cannot resolve is refused when the resolution is on.
 */
class UrlPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'webhooks.url.require_https' => false,
            'webhooks.url.allow_private' => false,
            'webhooks.url.resolve_dns' => false,
        ]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function numericHosts(): iterable
    {
        // The shorthands inet_aton() / curl accept: all connect to 127.0.0.1
        // while FILTER_VALIDATE_IP sees a domain name.
        yield 'short dotted' => ['http://127.1/x', 'canonical'];
        yield 'hexadecimal' => ['http://0x7f.0.0.1/x', 'canonical'];
        yield 'octal' => ['http://0177.0.0.1/x', 'canonical'];
        yield 'single decimal' => ['http://2130706433/x', 'canonical'];
        yield 'single hexadecimal' => ['http://0x7f000001/x', 'canonical'];
        yield 'canonical loopback' => ['http://127.0.0.1/x', 'private'];
        yield 'canonical metadata' => ['http://169.254.169.254/x', 'private'];
    }

    #[DataProvider('numericHosts')]
    public function test_a_numeric_host_is_an_address_and_only_a_canonical_public_one_passes(string $url, string $reason): void
    {
        $policy = app(UrlPolicy::class);

        $this->assertStringContainsStringIgnoringCase($reason, (string) $policy->reject($url), $url);
        $this->assertStringContainsStringIgnoringCase($reason, (string) $policy->reject($url, resolve: true), $url);
    }

    public function test_a_canonical_public_address_and_a_domain_name_pass_without_dns(): void
    {
        $policy = app(UrlPolicy::class);

        $this->assertNull($policy->reject('http://93.184.216.34/x'));
        $this->assertNull($policy->reject('http://hooks.example.com/x'));
        $this->assertNull($policy->reject('http://hooks.example123.com/x'));
    }

    public function test_an_unresolvable_host_is_refused_when_dns_is_on(): void
    {
        $policy = $this->policyResolving([]);

        $this->assertNull($policy->reject('http://hooks.example.com/x', resolve: false));
        $this->assertStringContainsString('does not resolve', (string) $policy->reject('http://hooks.example.com/x', resolve: true));

        config(['webhooks.url.resolve_dns' => true]);
        $this->assertStringContainsString('does not resolve', (string) $policy->reject('http://hooks.example.com/x'));
    }

    public function test_a_host_resolving_to_a_private_address_is_refused_when_dns_is_on(): void
    {
        $this->assertNull($this->policyResolving(['93.184.216.34'])->reject('http://hooks.example.com/x', resolve: true));
        $this->assertStringContainsString(
            'private or reserved address (10.0.0.5)',
            (string) $this->policyResolving(['93.184.216.34', '10.0.0.5'])->reject('http://hooks.example.com/x', resolve: true),
        );
    }

    /**
     * @param  list<string>  $addresses
     */
    private function policyResolving(array $addresses): UrlPolicy
    {
        return new class(app(Repository::class), $addresses) extends UrlPolicy
        {
            /**
             * @param  list<string>  $addresses
             */
            public function __construct(Repository $config, private readonly array $addresses)
            {
                parent::__construct($config);
            }

            protected function resolve(string $host): array
            {
                return $this->addresses;
            }
        };
    }
}
