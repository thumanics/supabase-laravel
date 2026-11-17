<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

/**
 * POST /api/studio/database/remotes
 * {name, s3_endpoint, s3_region, s3_bucket, s3_key_id, s3_secret,
 *  enabled?, s3_path?, s3_uri_style?, verify_tls?, retention_full?}
 *
 * A new remote storage of the backups: the rules of
 * UpdateBackupRemoteRequest, the name, the S3 fields and the secret needed.
 */
class StoreBackupRemoteRequest extends UpdateBackupRemoteRequest
{
    protected function creating(): bool
    {
        return true;
    }
}
