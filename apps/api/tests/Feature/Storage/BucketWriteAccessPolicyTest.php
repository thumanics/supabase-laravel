<?php

declare(strict_types=1);

namespace Tests\Feature\Storage;

use SupabaseLaravel\Storage\Authorization\PolicyAuthorizer;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;

/**
 * BucketWriteAccessTestCase in the policy mode (BucketPolicy,
 * StorageObjectPolicy).
 */
class BucketWriteAccessPolicyTest extends BucketWriteAccessTestCase
{
    protected ?bool $storageRlsMode = false;

    public function test_it_runs_in_the_policy_mode(): void
    {
        $this->assertInstanceOf(PolicyAuthorizer::class, app(StorageAuthorizer::class));
    }
}
