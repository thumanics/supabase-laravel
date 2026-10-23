<?php

declare(strict_types=1);

namespace Tests\Feature\Storage;

use SupabaseLaravel\Storage\Authorization\RlsAuthorizer;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;

/**
 * BucketWriteAccessTestCase in the RLS mode (row policies of
 * add_rls_policies_to_storage_tables).
 */
class BucketWriteAccessRlsTest extends BucketWriteAccessTestCase
{
    protected ?bool $storageRlsMode = true;

    public function test_it_runs_in_the_rls_mode(): void
    {
        $this->assertInstanceOf(RlsAuthorizer::class, app(StorageAuthorizer::class));
    }
}
