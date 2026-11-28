<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;
use SupabaseLaravel\Webhooks\Support\UrlPolicy;

/**
 * DNS rebinding: the host of a webhook is resolved by the policy, then the
 * HTTP client resolved it AGAIN to connect. A name that answers a public
 * address to the first and 169.254.169.254 or 127.0.0.1 to the second sent
 * the POST inside the network, and the first bytes of the answer were kept in
 * the delivery history. The connection is now pinned to the addresses the
 * policy checked (CURLOPT_RESOLVE).
 */
class WebhookPinningTest extends WebhookTestCase
{
    public function test_the_checked_addresses_are_the_ones_the_connection_is_pinned_to(): void
    {
        config(['webhooks.url.resolve_dns' => true, 'webhooks.url.require_https' => false]);
        $policy = $this->policy(['hooks.example.com' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']]);

        $this->assertNull($policy->reject('https://hooks.example.com/notes'));
        $this->assertSame(
            ['curl' => [CURLOPT_RESOLVE => ['hooks.example.com:443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]']]],
            $policy->pinned('https://hooks.example.com/notes'),
        );

        // The port the client connects to: the one of the URL, or the one of the scheme.
        $this->assertSame([CURLOPT_RESOLVE => ['hooks.example.com:80:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]']], $policy->pinned('http://hooks.example.com/notes')['curl']);
        $this->assertSame([CURLOPT_RESOLVE => ['hooks.example.com:8443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]']], $policy->pinned('https://hooks.example.com:8443/notes')['curl']);
    }

    public function test_nothing_is_pinned_for_a_host_that_was_not_accepted(): void
    {
        config(['webhooks.url.resolve_dns' => true]);
        $policy = $this->policy(['rebind.example.com' => ['93.184.216.34']]);

        $this->assertNull($policy->reject('https://rebind.example.com/x'));
        $this->assertNotSame([], $policy->pinned('https://rebind.example.com/x'));

        // Public when it was checked, the metadata service afterwards.
        $policy->answers['rebind.example.com'] = ['169.254.169.254'];

        $this->assertStringContainsString('169.254.169.254', (string) $policy->reject('https://rebind.example.com/x'));
        $this->assertSame([], $policy->pinned('https://rebind.example.com/x'), 'a refused host keeps no address');

        $this->assertSame([], $policy->pinned('https://never-checked.example.com/x'));
        // A literal address is what the client connects to: nothing to pin.
        $this->assertNull($policy->reject('https://93.184.216.34/x'));
        $this->assertSame([], $policy->pinned('https://93.184.216.34/x'));
    }

    public function test_a_literal_address_is_judged_without_dns_and_an_embedded_ipv4_as_that_ipv4(): void
    {
        config(['webhooks.url.resolve_dns' => true]);
        $policy = $this->policy([]);

        $this->assertNull($policy->reject('https://93.184.216.34/x'));
        $this->assertNull($policy->reject('https://[2606:2800:220:1:248:1893:25c8:1946]/x'));

        // Compatible, mapped, NAT64 and 6to4 spellings of loopback and of the metadata service.
        foreach (['[::127.0.0.1]', '[::ffff:169.254.169.254]', '[64:ff9b::a9fe:a9fe]', '[2002:a9fe:a9fe::]', '[2002:7f00:1::]', '[::1]', '10.0.0.5'] as $host) {
            $this->assertNotNull($policy->reject('https://'.$host.'/x'), $host);
        }

        $this->assertSame(0, $policy->resolutions);
    }

    public function test_a_delivery_connects_to_the_address_that_was_checked(): void
    {
        config(['webhooks.url.resolve_dns' => true]);
        $policy = $this->policy(['hooks.example.com' => ['93.184.216.34']]);
        $this->app->instance(UrlPolicy::class, $policy);

        $options = [];
        Http::fake(function (Request $request, array $sent) use (&$options) {
            $options[] = $sent;

            return Http::response('ok', 200);
        });

        $this->createWebhook();
        // What the name answers when the delivery checks it: the address the
        // client connects to, without asking the DNS again.
        $policy->answers['hooks.example.com'] = ['93.184.216.35'];
        $before = $policy->resolutions;
        $this->insertNote($this->makeUser(), 'pinned');
        Realtime::drain();

        $this->assertSame(WebhookDelivery::SUCCEEDED, WebhookDelivery::query()->sole()->status);
        $this->assertCount(1, $options);
        $this->assertSame([CURLOPT_RESOLVE => ['hooks.example.com:443:93.184.216.35']], $options[0]['curl'] ?? null);
        $this->assertTrue($options[0]['stream'] ?? null);
        $this->assertSame($before + 1, $policy->resolutions);
    }

    public function test_a_host_that_turned_private_is_refused_without_a_request(): void
    {
        config(['webhooks.url.resolve_dns' => true]);
        $policy = $this->policy(['hooks.example.com' => ['93.184.216.34']]);
        $this->app->instance(UrlPolicy::class, $policy);
        Http::fake();

        $this->createWebhook();
        $policy->answers['hooks.example.com'] = ['127.0.0.1'];
        $this->insertNote($this->makeUser(), 'rebound');
        Realtime::drain();

        Http::assertNothingSent();
        $this->assertStringContainsString('URL refused', (string) WebhookDelivery::query()->sole()->error);
    }

    /**
     * A policy whose DNS is scripted: host => addresses (public property, so
     * a test changes what the name answers between two resolutions).
     *
     * @param  array<string, list<string>>  $answers
     */
    private function policy(array $answers): UrlPolicy
    {
        return new class($this->app->make(Repository::class), $answers) extends UrlPolicy
        {
            public int $resolutions = 0;

            /**
             * @param  array<string, list<string>>  $answers
             */
            public function __construct(Repository $config, public array $answers)
            {
                parent::__construct($config);
            }

            protected function resolve(string $host): array
            {
                $this->resolutions++;

                return $this->answers[$host] ?? [];
            }
        };
    }
}
