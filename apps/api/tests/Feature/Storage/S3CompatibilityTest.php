<?php

declare(strict_types=1);

namespace Tests\Feature\Storage;

use App\Models\StorageS3Key;
use App\Services\Storage\VaultS3Credentials;
use App\Services\Vault\Vault;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SimpleXMLElement;
use SupabaseLaravel\Storage\Models\S3MultipartUpload;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\S3\S3Credential;
use SupabaseLaravel\Storage\S3\S3Exception;
use SupabaseLaravel\Storage\S3\SignatureV4;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The S3 compatible endpoint (/storage/v1/s3): AWS Signature Version 4 in
 * the header and in a presigned URL, every operation, the perimeter of an
 * access key (its buckets, read-only), multipart uploads and ranges.
 *
 * The requests are signed here by a signer written apart from the
 * verifier; the verifier is also checked against the examples AWS
 * publishes (test_the_verifier_accepts_the_examples_published_by_aws).
 */
class S3CompatibilityTest extends StorageTestCase
{
    private const ENDPOINT = '/storage/v1/s3';

    private const EMPTY = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** @var array{id: string, secret: string} */
    private array $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bucket('docs');
        $this->bucket('media');
        $this->bucket('vault');
        $this->key = $this->makeKey(['docs', 'media']);
    }

    // ---- Signature ----------------------------------------------------------

    public function test_the_verifier_accepts_the_examples_published_by_aws(): void
    {
        // https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html
        // https://docs.aws.amazon.com/AmazonS3/latest/API/sigv4-query-string-auth.html
        $credential = new S3Credential('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', ['examplebucket'], false);
        $find = static fn (string $id): ?S3Credential => $id === $credential->accessKeyId ? $credential : null;
        $verifier = new SignatureV4('us-east-1');
        $now = new DateTimeImmutable('2013-05-24T00:00:00Z');
        $scope = 'AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request';

        // GET Object, with a signed Range header.
        $signed = $verifier->verify('GET', '/test.txt', '', [
            'host' => 'examplebucket.s3.amazonaws.com',
            'range' => 'bytes=0-9',
            'x-amz-content-sha256' => self::EMPTY,
            'x-amz-date' => '20130524T000000Z',
            'authorization' => "AWS4-HMAC-SHA256 Credential={$scope},SignedHeaders=host;range;x-amz-content-sha256;x-amz-date,Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41",
        ], $find, $now);
        $this->assertSame(self::EMPTY, $signed->expectedBodyHash());

        // List objects: query parameters.
        $verifier->verify('GET', '/', 'max-keys=2&prefix=J', [
            'host' => 'examplebucket.s3.amazonaws.com',
            'x-amz-content-sha256' => self::EMPTY,
            'x-amz-date' => '20130524T000000Z',
            'authorization' => "AWS4-HMAC-SHA256 Credential={$scope},SignedHeaders=host;x-amz-content-sha256;x-amz-date,Signature=34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7",
        ], $find, $now);

        // Presigned URL.
        $query = 'X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20130524T000000Z&X-Amz-Expires=86400&X-Amz-SignedHeaders=host';
        $signed = $verifier->verify('GET', '/test.txt', $query.'&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404', ['host' => 'examplebucket.s3.amazonaws.com'], $find, $now);
        $this->assertTrue($signed->presigned);

        // One character off, and the same URL after its expiry.
        foreach ([
            [$query.'&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d405', $now, 'SignatureDoesNotMatch'],
            [$query.'&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404', new DateTimeImmutable('2013-05-25T00:00:01Z'), 'AccessDenied'],
        ] as [$rawQuery, $at, $code]) {
            try {
                $verifier->verify('GET', '/test.txt', $rawQuery, ['host' => 'examplebucket.s3.amazonaws.com'], $find, $at);
                $this->fail("The verifier accepted a request that must answer {$code}.");
            } catch (S3Exception $exception) {
                $this->assertSame($code, $exception->s3Code);
            }
        }
    }

    public function test_a_request_without_a_valid_signature_is_refused(): void
    {
        $this->putObject('docs', 'a.txt', 'hello')->assertOk();

        // No signature at all.
        $this->assertS3Error($this->get(self::ENDPOINT.'/docs/a.txt'), 403, 'AccessDenied');

        // A wrong secret, an unknown key, a tampered path, another region.
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', key: ['secret' => 'wrong'] + $this->key), 403, 'SignatureDoesNotMatch');
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', key: ['id' => 'SLUNKNOWNKEY00000000'] + $this->key), 403, 'InvalidAccessKeyId');
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', sendPath: '/docs/b.txt'), 403, 'SignatureDoesNotMatch');
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', region: 'eu-west-1'), 400, 'AuthorizationHeaderMalformed');

        // A header added after the signature (the source of a copy).
        $this->assertS3Error($this->s3('PUT', '/docs/copy.txt', unsigned: ['x-amz-copy-source' => '/vault/secret.txt']), 403, 'AccessDenied');

        // A body that is not the one that was signed.
        $this->assertS3Error($this->s3('PUT', '/docs/b.txt', body: 'tampered', headers: ['x-amz-content-sha256' => hash('sha256', 'original')]), 400, 'XAmzContentSHA256Mismatch');
        $this->assertNull(StorageObject::query()->where('name', 'b.txt')->first());

        // The error is an S3 XML document.
        $response = $this->s3('GET', '/docs/missing.txt');
        $this->assertS3Error($response, 404, 'NoSuchKey');
        $this->assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));
        $this->assertNotEmpty($response->headers->get('x-amz-request-id'));
    }

    public function test_a_request_outside_of_the_clock_window_is_refused(): void
    {
        $this->putObject('docs', 'a.txt', 'hello')->assertOk();

        $this->s3('GET', '/docs/a.txt', at: Carbon::now()->subMinutes(14))->assertOk();
        $this->s3('GET', '/docs/a.txt', at: Carbon::now()->addMinutes(14))->assertOk();
        // Replayed later, or signed by a clock far ahead.
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', at: Carbon::now()->subMinutes(16)), 403, 'RequestTimeTooSkewed');
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', at: Carbon::now()->addMinutes(16)), 403, 'RequestTimeTooSkewed');
    }

    public function test_a_presigned_url_reads_and_writes_until_it_expires(): void
    {
        $this->presigned('PUT', '/docs/report.pdf', 300, body: self::PDF)->assertOk();
        $response = $this->presigned('GET', '/docs/report.pdf', 300)->assertOk();
        $this->assertSame(self::PDF, $response->streamedContent());

        // Signed for GET: not valid for another method or another object.
        $url = $this->presignedUrl('GET', '/docs/report.pdf', 300);
        $this->assertS3Error($this->call('DELETE', $url, [], [], [], ['HTTP_HOST' => $this->host()]), 403, 'SignatureDoesNotMatch');
        $this->assertS3Error($this->call('GET', str_replace('report.pdf', 'other.pdf', $url), [], [], [], ['HTTP_HOST' => $this->host()]), 403, 'SignatureDoesNotMatch');

        // Expired, too long, not valid yet.
        $this->assertS3Error($this->presigned('GET', '/docs/report.pdf', 60, at: Carbon::now()->subMinutes(2)), 403, 'AccessDenied');
        $this->assertS3Error($this->presigned('GET', '/docs/report.pdf', 8 * 24 * 3600), 400, 'AuthorizationQueryParametersError');
        $this->assertS3Error($this->presigned('GET', '/docs/report.pdf', 300, at: Carbon::now()->addMinutes(20)), 403, 'AccessDenied');

        $this->travel(6)->minutes();
        $this->assertS3Error($this->call('GET', $url, [], [], [], ['HTTP_HOST' => $this->host()]), 403, 'AccessDenied');
    }

    // ---- Operations ---------------------------------------------------------

    public function test_put_head_get_and_delete_an_object(): void
    {
        $response = $this->putObject('docs', 'folder/report final.pdf', self::PDF, ['Content-Type' => 'application/pdf', 'x-amz-meta-origin' => 'backup', 'Cache-Control' => 'max-age=60']);
        $response->assertOk();
        $eTag = '"'.md5(self::PDF).'"';
        $this->assertSame($eTag, $response->headers->get('ETag'));

        // Same row, metadata and disk as the rest of the storage API; no owner.
        $object = StorageObject::query()->where('bucket_id', 'docs')->where('name', 'folder/report final.pdf')->firstOrFail();
        $this->assertSame('application/pdf', $object->mimeType());
        $this->assertSame(strlen(self::PDF), $object->size());
        $this->assertNull($object->owner_id);
        $this->assertSame(['origin' => 'backup'], $object->user_metadata);
        $this->assertTrue($this->disk()->exists($object->diskKey()));

        $head = $this->s3('HEAD', '/docs/folder/report final.pdf')->assertOk();
        $this->assertSame((string) strlen(self::PDF), $head->headers->get('Content-Length'));
        $this->assertSame($eTag, $head->headers->get('ETag'));
        $this->assertSame('backup', $head->headers->get('x-amz-meta-origin'));
        $this->assertSame('bytes', $head->headers->get('Accept-Ranges'));
        $this->assertSame('', (string) $head->getContent());

        $get = $this->s3('GET', '/docs/folder/report final.pdf')->assertOk();
        $this->assertSame(self::PDF, $get->streamedContent());
        $this->assertSame('application/pdf', $get->headers->get('Content-Type'));
        $this->s3('GET', '/docs/folder/report final.pdf', headers: ['If-None-Match' => $eTag])->assertStatus(304);

        // Overwrite: a new version, the previous bytes go.
        $this->putObject('docs', 'folder/report final.pdf', self::PDF.'more')->assertOk();
        $this->assertSame(1, StorageObject::query()->where('bucket_id', 'docs')->count());

        // An empty object (rclone touch, lock files of backup tools).
        $this->putObject('docs', 'empty.lock', '')->assertOk();
        $empty = $this->s3('GET', '/docs/empty.lock')->assertOk();
        $this->assertSame('', $empty->streamedContent());
        $this->assertSame('0', $empty->headers->get('Content-Length'));
        $this->s3('DELETE', '/docs/empty.lock')->assertNoContent();

        $this->s3('DELETE', '/docs/folder/report final.pdf')->assertNoContent();
        $this->s3('DELETE', '/docs/folder/report final.pdf')->assertNoContent();
        $this->assertS3Error($this->s3('HEAD', '/docs/folder/report final.pdf'), 404);
        $this->assertSame(0, StorageObject::query()->where('bucket_id', 'docs')->count());
    }

    public function test_a_range_returns_the_asked_bytes(): void
    {
        $content = '0123456789abcdefghij';
        $this->putObject('docs', 'range.txt', $content)->assertOk();

        foreach (['bytes=0-4' => ['01234', 'bytes 0-4/20'], 'bytes=5-' => ['56789abcdefghij', 'bytes 5-19/20'], 'bytes=-3' => ['hij', 'bytes 17-19/20'], 'bytes=18-99' => ['ij', 'bytes 18-19/20']] as $range => [$bytes, $contentRange]) {
            $response = $this->s3('GET', '/docs/range.txt', headers: ['Range' => $range])->assertStatus(206);
            $this->assertSame($bytes, $response->streamedContent(), $range);
            $this->assertSame($contentRange, $response->headers->get('Content-Range'));
            $this->assertSame((string) strlen($bytes), $response->headers->get('Content-Length'));
        }

        $this->assertS3Error($this->s3('GET', '/docs/range.txt', headers: ['Range' => 'bytes=20-30']), 416, 'InvalidRange');
    }

    public function test_the_rules_of_the_bucket_apply_to_an_s3_upload(): void
    {
        $this->bucket('images', false, ['allowed_mime_types' => ['image/*'], 'file_size_limit' => 2048]);
        $key = $this->makeKey(['images']);

        $this->putObject('images', 'logo.png', $this->png(), key: $key)->assertOk();
        // Real type, whatever the client declares; size limit of the bucket; global deny list; names.
        $this->assertS3Error($this->putObject('images', 'fake.png', self::PDF, ['Content-Type' => 'image/png'], $key), 400, 'InvalidRequest');
        $this->assertS3Error($this->putObject('images', 'big.png', $this->png().str_repeat('x', 4096), key: $key), 400, 'EntityTooLarge');
        $this->assertS3Error($this->putObject('docs', 'page.html', '<html><body><script>alert(1)</script></body></html>'), 400, 'InvalidRequest');
        $this->assertS3Error($this->putObject('docs', 'a/../b.txt', 'x'), 400, 'InvalidArgument');
        $this->assertSame(1, StorageObject::query()->count());
    }

    public function test_list_buckets_and_objects_with_prefix_delimiter_and_continuation(): void
    {
        foreach (['a.txt', 'b/1.txt', 'b/2.txt', 'b/c/3.txt', 'd.txt', 'e/4.txt'] as $name) {
            $this->putObject('docs', $name, "content of {$name}")->assertOk();
        }
        $this->putObject('media', 'other.txt', 'x')->assertOk();

        // Only the buckets of the key.
        $buckets = $this->xml($this->s3('GET', '/')->assertOk());
        $this->assertSame(['docs', 'media'], $this->texts($buckets, 'Buckets/Bucket/Name'));

        $all = $this->xml($this->s3('GET', '/docs', ['list-type' => '2'])->assertOk());
        $this->assertSame(['a.txt', 'b/1.txt', 'b/2.txt', 'b/c/3.txt', 'd.txt', 'e/4.txt'], $this->texts($all, 'Contents/Key'));
        $this->assertSame('false', (string) $all->IsTruncated);
        $this->assertSame('6', (string) $all->KeyCount);
        $this->assertSame('"'.md5('content of a.txt').'"', (string) $all->Contents[0]->ETag);
        $this->assertSame((string) strlen('content of a.txt'), (string) $all->Contents[0]->Size);

        // Folders at the root.
        $root = $this->xml($this->s3('GET', '/docs', ['list-type' => '2', 'delimiter' => '/'])->assertOk());
        $this->assertSame(['a.txt', 'd.txt'], $this->texts($root, 'Contents/Key'));
        $this->assertSame(['b/', 'e/'], $this->texts($root, 'CommonPrefixes/Prefix'));

        $folder = $this->xml($this->s3('GET', '/docs', ['list-type' => '2', 'delimiter' => '/', 'prefix' => 'b/'])->assertOk());
        $this->assertSame(['b/1.txt', 'b/2.txt'], $this->texts($folder, 'Contents/Key'));
        $this->assertSame(['b/c/'], $this->texts($folder, 'CommonPrefixes/Prefix'));

        // Pages of two entries, objects and common prefixes counted alike.
        $seen = [];
        $token = null;
        $pages = 0;

        do {
            $page = $this->xml($this->s3('GET', '/docs', ['list-type' => '2', 'delimiter' => '/', 'max-keys' => '2'] + ($token !== null ? ['continuation-token' => $token] : []))->assertOk());
            $seen = array_merge($seen, $this->texts($page, 'Contents/Key'), $this->texts($page, 'CommonPrefixes/Prefix'));
            $token = (string) $page->IsTruncated === 'true' ? (string) $page->NextContinuationToken : null;
            $pages++;
        } while ($token !== null && $pages < 10);

        $this->assertSame(['a.txt', 'b/', 'd.txt', 'e/'], $seen);
        $this->assertSame(2, $pages);

        $after = $this->xml($this->s3('GET', '/docs', ['list-type' => '2', 'start-after' => 'b/2.txt'])->assertOk());
        $this->assertSame(['b/c/3.txt', 'd.txt', 'e/4.txt'], $this->texts($after, 'Contents/Key'));

        // Version 1 of the listing (marker).
        $v1 = $this->xml($this->s3('GET', '/docs', ['max-keys' => '4'])->assertOk());
        $this->assertSame(['a.txt', 'b/1.txt', 'b/2.txt', 'b/c/3.txt'], $this->texts($v1, 'Contents/Key'));
        $this->assertSame('b/c/3.txt', (string) $v1->NextMarker);

        $this->s3('HEAD', '/docs')->assertOk();
        $this->assertStringContainsString('us-east-1', (string) $this->s3('GET', '/docs', ['location' => ''])->assertOk()->getContent());
        $this->assertS3Error($this->s3('GET', '/docs', ['versioning' => '']), 501, 'NotImplemented');
        $this->assertS3Error($this->s3('PUT', '/newbucket'), 403, 'AccessDenied');
    }

    public function test_copy_and_batch_delete(): void
    {
        $this->putObject('docs', 'source.pdf', self::PDF)->assertOk();

        $copy = $this->s3('PUT', '/media/copies/target.pdf', headers: ['x-amz-copy-source' => '/docs/source.pdf'])->assertOk();
        $this->assertSame('"'.md5(self::PDF).'"', (string) $this->xml($copy)->ETag);
        $this->assertSame(self::PDF, $this->s3('GET', '/media/copies/target.pdf')->streamedContent());

        $this->assertS3Error($this->s3('PUT', '/media/x.pdf', headers: ['x-amz-copy-source' => 'docs/missing.pdf']), 404, 'NoSuchKey');

        $this->putObject('docs', 'one.txt', '1')->assertOk();
        $this->putObject('docs', 'two.txt', '2')->assertOk();
        $body = '<?xml version="1.0" encoding="UTF-8"?><Delete xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Object><Key>one.txt</Key></Object><Object><Key>two.txt</Key></Object><Object><Key>never-existed.txt</Key></Object><Object><Key>bad/../key</Key></Object></Delete>';
        $result = $this->xml($this->s3('POST', '/docs', ['delete' => ''], $body)->assertOk());
        $this->assertSame(['one.txt', 'two.txt', 'never-existed.txt'], $this->texts($result, 'Deleted/Key'));
        $this->assertSame(['bad/../key'], $this->texts($result, 'Error/Key'));
        $this->assertSame(['source.pdf'], StorageObject::query()->where('bucket_id', 'docs')->pluck('name')->all());

        // No DOCTYPE, no entity.
        $evil = '<?xml version="1.0"?><!DOCTYPE Delete [<!ENTITY x SYSTEM "file:///etc/passwd">]><Delete><Object><Key>&x;</Key></Object></Delete>';
        $this->assertS3Error($this->s3('POST', '/docs', ['delete' => ''], $evil), 400, 'MalformedXML');
    }

    public function test_a_multipart_upload_from_creation_to_completion(): void
    {
        $partOne = self::PDF.str_repeat('a', 3000);
        $partTwo = str_repeat('b', 2000);

        $created = $this->xml($this->s3('POST', '/docs/big/archive.pdf', ['uploads' => ''], headers: ['Content-Type' => 'application/pdf', 'x-amz-meta-run' => '42'])->assertOk());
        $uploadId = (string) $created->UploadId;
        $this->assertSame('big/archive.pdf', (string) $created->Key);

        // Parts in any order; a part sent again replaces the previous one.
        $two = $this->s3('PUT', '/docs/big/archive.pdf', ['partNumber' => '2', 'uploadId' => $uploadId], 'first try')->assertOk();
        $two = $this->s3('PUT', '/docs/big/archive.pdf', ['partNumber' => '2', 'uploadId' => $uploadId], $partTwo)->assertOk();
        $one = $this->s3('PUT', '/docs/big/archive.pdf', ['partNumber' => '1', 'uploadId' => $uploadId], $partOne)->assertOk();
        $this->assertSame('"'.md5($partTwo).'"', $two->headers->get('ETag'));

        $parts = $this->xml($this->s3('GET', '/docs/big/archive.pdf', ['uploadId' => $uploadId])->assertOk());
        $this->assertSame(['1', '2'], $this->texts($parts, 'Part/PartNumber'));
        $this->assertSame([(string) strlen($partOne), (string) strlen($partTwo)], $this->texts($parts, 'Part/Size'));

        // Nothing exists before the completion.
        $this->assertS3Error($this->s3('HEAD', '/docs/big/archive.pdf'), 404);

        $complete = static fn (array $list): string => '<CompleteMultipartUpload>'.implode('', array_map(static fn (array $part): string => "<Part><PartNumber>{$part[0]}</PartNumber><ETag>{$part[1]}</ETag></Part>", $list)).'</CompleteMultipartUpload>';
        $tagOne = (string) $one->headers->get('ETag');
        $tagTwo = (string) $two->headers->get('ETag');

        $this->assertS3Error($this->s3('POST', '/docs/big/archive.pdf', ['uploadId' => $uploadId], $complete([[2, $tagTwo], [1, $tagOne]])), 400, 'InvalidPartOrder');
        $this->assertS3Error($this->s3('POST', '/docs/big/archive.pdf', ['uploadId' => $uploadId], $complete([[1, $tagOne], [2, '"0000"']])), 400, 'InvalidPart');
        // The upload id of another object, of another key.
        $this->assertS3Error($this->s3('POST', '/docs/big/other.pdf', ['uploadId' => $uploadId], $complete([[1, $tagOne]])), 404, 'NoSuchUpload');
        $this->assertS3Error($this->s3('POST', '/docs/big/archive.pdf', ['uploadId' => $uploadId], $complete([[1, $tagOne]]), key: $this->makeKey(['docs'])), 404, 'NoSuchUpload');

        $done = $this->xml($this->s3('POST', '/docs/big/archive.pdf', ['uploadId' => $uploadId], $complete([[1, $tagOne], [2, $tagTwo]]))->assertOk());
        $this->assertSame('"'.md5($partOne.$partTwo).'"', (string) $done->ETag);

        $object = StorageObject::query()->where('name', 'big/archive.pdf')->firstOrFail();
        $this->assertSame('application/pdf', $object->mimeType());
        $this->assertSame(['run' => '42'], $object->user_metadata);
        $this->assertSame($partOne.$partTwo, $this->s3('GET', '/docs/big/archive.pdf')->streamedContent());

        // The parts and the upload are gone.
        $this->assertSame(0, S3MultipartUpload::query()->count());
        $this->assertSame([], $this->disk()->allFiles('s3-multipart'));
        $this->assertS3Error($this->s3('GET', '/docs/big/archive.pdf', ['uploadId' => $uploadId]), 404, 'NoSuchUpload');
    }

    public function test_a_multipart_upload_is_bounded_aborted_and_pruned(): void
    {
        $this->bucket('small', false, ['file_size_limit' => 1000]);
        $key = $this->makeKey(['small']);
        $start = fn (string $name): string => (string) $this->xml($this->s3('POST', "/small/{$name}", ['uploads' => ''], key: $key)->assertOk())->UploadId;

        // The parts together never weigh more than the bucket accepts.
        $uploadId = $start('a.bin');
        $this->s3('PUT', '/small/a.bin', ['partNumber' => '1', 'uploadId' => $uploadId], str_repeat('a', 600), key: $key)->assertOk();
        $this->assertS3Error($this->s3('PUT', '/small/a.bin', ['partNumber' => '2', 'uploadId' => $uploadId], str_repeat('b', 600), key: $key), 400, 'EntityTooLarge');
        $this->assertS3Error($this->s3('PUT', '/small/a.bin', ['partNumber' => '0', 'uploadId' => $uploadId], 'x', key: $key), 400, 'InvalidArgument');

        $this->s3('DELETE', '/small/a.bin', ['uploadId' => $uploadId], key: $key)->assertNoContent();
        $this->assertSame([], $this->disk()->allFiles('s3-multipart'));
        $this->assertS3Error($this->s3('PUT', '/small/a.bin', ['partNumber' => '1', 'uploadId' => $uploadId], 'x', key: $key), 404, 'NoSuchUpload');

        // A limit of pending uploads per key, and the purge of the forgotten ones.
        config(['supabase-storage.s3.multipart.max_pending' => 2]);
        $kept = $start('b.bin');
        $start('c.bin');
        $this->assertS3Error($this->s3('POST', '/small/d.bin', ['uploads' => ''], key: $key), 503, 'SlowDown');
        $this->s3('PUT', '/small/b.bin', ['partNumber' => '1', 'uploadId' => $kept], 'part', key: $key)->assertOk();

        $this->travel(25)->hours();
        $this->assertS3Error($this->s3('PUT', '/small/b.bin', ['partNumber' => '2', 'uploadId' => $kept], 'x', key: $key), 404, 'NoSuchUpload');
        $this->artisan('supabase-storage:prune-uploads')->assertSuccessful();
        $this->assertSame(0, S3MultipartUpload::query()->count());
        $this->assertSame([], $this->disk()->allFiles('s3-multipart'));
    }

    public function test_an_aws_chunked_body_is_stored_without_its_framing(): void
    {
        $content = self::PDF.str_repeat('z', 500);
        $chunks = str_split($content, 200);

        // What recent aws-cli versions send: unsigned chunks and a checksum trailer.
        $framed = '';
        foreach ($chunks as $chunk) {
            $framed .= dechex(strlen($chunk))."\r\n".$chunk."\r\n";
        }
        $framed .= "0\r\nx-amz-checksum-crc32:AAAAAA==\r\n\r\n";

        $this->s3('PUT', '/docs/chunked.pdf', body: $framed, headers: [
            'x-amz-content-sha256' => 'STREAMING-UNSIGNED-PAYLOAD-TRAILER',
            'x-amz-decoded-content-length' => (string) strlen($content),
            'x-amz-trailer' => 'x-amz-checksum-crc32',
            'Content-Encoding' => 'aws-chunked',
        ])->assertOk();
        $this->assertSame($content, $this->s3('GET', '/docs/chunked.pdf')->streamedContent());

        // Signed chunks: each one carries a signature chained to the previous one.
        $send = function (string $name, ?callable $tamper = null) use ($chunks, $content): TestResponse {
            return $this->s3('PUT', "/docs/{$name}", headers: [
                'x-amz-content-sha256' => 'STREAMING-AWS4-HMAC-SHA256-PAYLOAD',
                'x-amz-decoded-content-length' => (string) strlen($content),
            ], bodyFromSignature: function (string $seed, string $amzDate, string $scope, string $signingKey) use ($chunks, $tamper): string {
                $framed = '';
                $previous = $seed;

                foreach ([...$chunks, ''] as $index => $chunk) {
                    $previous = hash_hmac('sha256', implode("\n", ['AWS4-HMAC-SHA256-PAYLOAD', $amzDate, $scope, $previous, self::EMPTY, hash('sha256', $chunk)]), $signingKey);
                    $sent = $tamper !== null && $index === 1 ? $tamper($chunk) : $chunk;
                    $framed .= dechex(strlen($sent)).';chunk-signature='.$previous."\r\n".$sent."\r\n";
                }

                return $framed;
            });
        };

        $send('signed.pdf')->assertOk();
        $this->assertSame($content, $this->s3('GET', '/docs/signed.pdf')->streamedContent());
        $this->assertS3Error($send('tampered.pdf', static fn (string $chunk): string => str_repeat('y', strlen($chunk))), 403, 'SignatureDoesNotMatch');
        $this->assertNull(StorageObject::query()->where('name', 'tampered.pdf')->first());
    }

    // ---- Perimeter of a key -------------------------------------------------

    public function test_a_key_only_reaches_its_buckets(): void
    {
        $full = $this->makeKey(['docs', 'media', 'vault']);
        $this->putObject('vault', 'secret.pdf', self::PDF, key: $full)->assertOk();
        $this->putObject('docs', 'mine.txt', 'mine')->assertOk();

        // The same answer for a bucket out of reach and a bucket that does not exist.
        foreach (['vault', 'nowhere'] as $bucket) {
            $this->assertS3Error($this->s3('GET', "/{$bucket}/secret.pdf"), 403, 'AccessDenied');
            $this->assertS3Error($this->s3('HEAD', "/{$bucket}"), 403);
            $this->assertS3Error($this->s3('GET', "/{$bucket}", ['list-type' => '2']), 403, 'AccessDenied');
            $this->assertS3Error($this->putObject($bucket, 'x.txt', 'x'), 403, 'AccessDenied');
            $this->assertS3Error($this->s3('DELETE', "/{$bucket}/secret.pdf"), 403, 'AccessDenied');
            $this->assertS3Error($this->s3('POST', "/{$bucket}/x.bin", ['uploads' => '']), 403, 'AccessDenied');
            $this->assertS3Error($this->s3('POST', "/{$bucket}", ['delete' => ''], '<Delete><Object><Key>secret.pdf</Key></Object></Delete>'), 403, 'AccessDenied');
            // Neither as the source nor as the destination of a copy.
            $this->assertS3Error($this->s3('PUT', '/docs/stolen.pdf', headers: ['x-amz-copy-source' => "/{$bucket}/secret.pdf"]), 403, 'AccessDenied');
            $this->assertS3Error($this->s3('PUT', "/{$bucket}/pushed.txt", headers: ['x-amz-copy-source' => '/docs/mine.txt']), 403, 'AccessDenied');
        }

        $this->assertSame(['mine.txt'], StorageObject::query()->where('bucket_id', 'docs')->pluck('name')->all());
        $this->assertSame(['secret.pdf'], StorageObject::query()->where('bucket_id', 'vault')->pluck('name')->all());
    }

    public function test_a_read_only_key_reads_and_never_writes(): void
    {
        $this->putObject('docs', 'kept.txt', 'kept')->assertOk();
        $uploadId = (string) $this->xml($this->s3('POST', '/docs/pending.bin', ['uploads' => ''])->assertOk())->UploadId;
        $reader = $this->makeKey(['docs'], readOnly: true);

        $this->assertSame('kept', $this->s3('GET', '/docs/kept.txt', key: $reader)->assertOk()->streamedContent());
        $this->s3('GET', '/docs', ['list-type' => '2'], key: $reader)->assertOk();
        $this->s3('GET', '/', key: $reader)->assertOk();

        $this->assertS3Error($this->putObject('docs', 'new.txt', 'x', key: $reader), 403, 'AccessDenied');
        $this->assertS3Error($this->putObject('docs', 'kept.txt', 'overwritten', key: $reader), 403, 'AccessDenied');
        $this->assertS3Error($this->s3('DELETE', '/docs/kept.txt', key: $reader), 403, 'AccessDenied');
        $this->assertS3Error($this->s3('POST', '/docs', ['delete' => ''], '<Delete><Object><Key>kept.txt</Key></Object></Delete>', key: $reader), 403, 'AccessDenied');
        $this->assertS3Error($this->s3('PUT', '/docs/copy.txt', headers: ['x-amz-copy-source' => '/docs/kept.txt'], key: $reader), 403, 'AccessDenied');
        $this->assertS3Error($this->s3('POST', '/docs/multi.bin', ['uploads' => ''], key: $reader), 403, 'AccessDenied');
        $this->assertS3Error($this->s3('PUT', '/docs/pending.bin', ['partNumber' => '1', 'uploadId' => $uploadId], 'x', key: $reader), 403, 'AccessDenied');
        $this->assertS3Error($this->s3('DELETE', '/docs/pending.bin', ['uploadId' => $uploadId], key: $reader), 403, 'AccessDenied');
        $this->assertS3Error($this->presigned('PUT', '/docs/presigned.txt', 300, body: 'x', key: $reader), 403, 'AccessDenied');

        $this->assertSame('kept', $this->s3('GET', '/docs/kept.txt')->streamedContent());
        $this->assertSame(1, StorageObject::query()->where('bucket_id', 'docs')->count());
    }

    public function test_a_revoked_or_expired_key_is_refused_and_its_secret_is_never_stored_in_clear(): void
    {
        $this->putObject('docs', 'a.txt', 'hello')->assertOk();
        $this->assertNotNull(StorageS3Key::query()->where('access_key_id', $this->key['id'])->value('last_used_at'));

        // Encrypted in the vault, nowhere else.
        $this->assertStringNotContainsString($this->key['secret'], (string) json_encode([
            StorageS3Key::query()->get()->toArray(),
            DB::table('vault_secrets')->get(),
            DB::table('vault_secret_versions')->get(),
        ]));

        $expired = $this->makeKey(['docs']);
        StorageS3Key::query()->where('access_key_id', $expired['id'])->update(['expires_at' => now()->subMinute()]);
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', key: $expired), 403, 'InvalidAccessKeyId');

        StorageS3Key::query()->where('access_key_id', $this->key['id'])->update(['revoked_at' => now()]);
        $this->assertS3Error($this->s3('GET', '/docs/a.txt'), 403, 'InvalidAccessKeyId');
        $this->assertS3Error($this->presigned('GET', '/docs/a.txt', 300), 403, 'InvalidAccessKeyId');
    }

    public function test_an_unexpected_failure_says_nothing_of_the_inside(): void
    {
        $this->putObject('docs', 'a.txt', 'hello')->assertOk();
        $object = StorageObject::query()->firstOrFail();

        // The row cannot be written any more: the store fails for a reason of its own.
        DB::statement("alter table storage_objects add constraint s3_test_refuse check (name <> 'boom.txt')");
        $response = $this->putObject('docs', 'boom.txt', 'x');
        $this->assertS3Error($response, 500, 'InternalError');
        $this->assertStringNotContainsString('s3_test_refuse', (string) $response->getContent());
        $this->assertStringNotContainsString('objects/', (string) $response->getContent());
        $this->assertStringNotContainsString($object->version, (string) $response->getContent());
    }

    // ---- Security review ----------------------------------------------------

    public function test_an_xml_body_that_carries_a_dtd_is_refused_whatever_its_encoding(): void
    {
        $this->putObject('docs', 'one.txt', '1')->assertOk();
        $utf16 = static fn (string $xml): string => "\xFF\xFE".mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');

        // UTF-16 with a byte order mark: no `<!DOCTYPE` to find in the bytes.
        $bomb = $utf16('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE Delete [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;"><!ENTITY c "&b;&b;&b;&b;&b;&b;&b;&b;&b;&b;">]><Delete><Object><Key>&c;</Key></Object><Object><Key>one.txt</Key></Object></Delete>');
        $this->assertStringNotContainsString('<!DOCTYPE', $bomb);
        $this->assertS3Error($this->s3('POST', '/docs', ['delete' => ''], $bomb), 400, 'MalformedXML');
        $this->assertSame(['one.txt'], StorageObject::query()->where('bucket_id', 'docs')->pluck('name')->all());

        // A key longer than S3 allows, in a batch delete and in the URL of a completion.
        $long = str_repeat('k', 1025);
        $this->assertS3Error($this->s3('POST', '/docs', ['delete' => ''], "<Delete><Object><Key>one.txt</Key></Object><Object><Key>{$long}</Key></Object></Delete>"), 400, 'MalformedXML');
        $this->assertSame(['one.txt'], StorageObject::query()->where('bucket_id', 'docs')->pluck('name')->all());
        $this->assertS3Error($this->s3('POST', "/docs/{$long}", ['uploadId' => (string) Str::uuid()], '<CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>x</ETag></Part></CompleteMultipartUpload>'), 400, 'KeyTooLongError');

        // The same encoding without a DTD is read.
        $result = $this->xml($this->s3('POST', '/docs', ['delete' => ''], $utf16('<?xml version="1.0" encoding="UTF-16"?><Delete><Object><Key>one.txt</Key></Object></Delete>'))->assertOk());
        $this->assertSame(['one.txt'], $this->texts($result, 'Deleted/Key'));
        $this->assertSame(0, StorageObject::query()->where('bucket_id', 'docs')->count());
    }

    public function test_the_endpoint_has_its_own_rate_limit_per_access_key(): void
    {
        // Not the `api` limiter any more: its guest budget does not apply here.
        config(['app.guest_rate_limit' => 1, 'supabase-storage.s3.rate_limit.per_minute' => 3, 'supabase-storage.s3.rate_limit.unsigned_per_minute' => 2]);
        $other = $this->makeKey(['docs']);

        for ($i = 0; $i < 3; $i++) {
            $this->s3('GET', '/docs', ['list-type' => '2'])->assertOk();
        }

        $refused = $this->s3('GET', '/docs', ['list-type' => '2']);
        $this->assertS3Error($refused, 503, 'SlowDown');
        $this->assertStringContainsString('application/xml', (string) $refused->headers->get('Content-Type'));
        $this->assertNotEmpty($refused->headers->get('Retry-After'));
        $this->assertS3Error($this->presigned('GET', '/docs/a.txt', 300), 503, 'SlowDown');

        // The budget of a key is its own.
        $this->s3('GET', '/docs', ['list-type' => '2'], key: $other)->assertOk();
        $this->presigned('HEAD', '/docs', 300, key: $other)->assertOk();
    }

    public function test_requests_without_a_verified_signature_share_a_lower_budget_per_address(): void
    {
        config(['supabase-storage.s3.rate_limit.unsigned_per_minute' => 2]);

        // A key whose signature was verified is not held back by what follows.
        $this->s3('GET', '/docs', ['list-type' => '2'])->assertOk();

        $this->assertS3Error($this->get(self::ENDPOINT.'/docs/a.txt'), 403, 'AccessDenied');
        $this->assertS3Error($this->get(self::ENDPOINT.'/docs/a.txt'), 403, 'AccessDenied');
        $this->assertS3Error($this->get(self::ENDPOINT.'/docs/a.txt'), 503, 'SlowDown');

        // Naming another key id in each request buys no budget.
        foreach (['SLUNKNOWNKEY00000001', 'SLUNKNOWNKEY00000002'] as $id) {
            $this->assertS3Error($this->s3('GET', '/docs', key: ['id' => $id] + $this->key), 503, 'SlowDown');
        }

        $this->s3('GET', '/docs', ['list-type' => '2'])->assertOk();
    }

    public function test_a_verified_key_id_buys_no_budget_to_another_address_nor_to_a_bad_signature(): void
    {
        config(['supabase-storage.s3.rate_limit.unsigned_per_minute' => 2]);

        // Address A verifies a signature of the key.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);
        $this->s3('GET', '/docs', ['list-type' => '2'])->assertOk();

        // Address B names the same (public) key id with forged signatures: it
        // stays on the low budget of its own address.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2']);
        $forged = ['secret' => 'wrong'] + $this->key;
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', key: $forged), 403, 'SignatureDoesNotMatch');
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', key: $forged), 403, 'SignatureDoesNotMatch');
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', key: $forged), 503, 'SlowDown');

        // On address A, a refused signature takes the advantage back.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', key: $forged), 403, 'SignatureDoesNotMatch');
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', key: $forged), 403, 'SignatureDoesNotMatch');
        $this->assertS3Error($this->s3('GET', '/docs/a.txt', key: $forged), 503, 'SlowDown');
    }

    public function test_unknown_key_ids_are_counted_on_the_budget_of_the_address(): void
    {
        config(['supabase-storage.s3.rate_limit.unsigned_per_minute' => 2]);

        $this->assertS3Error($this->s3('GET', '/docs', key: ['id' => 'SLUNKNOWNKEY00000001'] + $this->key), 403, 'InvalidAccessKeyId');
        $this->assertS3Error($this->s3('GET', '/docs', key: ['id' => 'SLUNKNOWNKEY00000002'] + $this->key), 403, 'InvalidAccessKeyId');
        $this->assertS3Error($this->s3('GET', '/docs', key: ['id' => 'SLUNKNOWNKEY00000003'] + $this->key), 503, 'SlowDown');
    }

    public function test_an_object_is_served_with_the_protection_headers_of_the_storage_api(): void
    {
        $this->putObject('docs', 'notes/été "1".txt', 'hello')->assertOk();
        $this->putObject('docs', 'report.pdf', self::PDF)->assertOk();

        foreach (['GET', 'HEAD'] as $method) {
            $response = $this->s3($method, '/docs/notes/été "1".txt')->assertOk();
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
            $this->assertStringContainsString("default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
            $this->assertStringStartsWith('inline; filename=', (string) $response->headers->get('Content-Disposition'));
            $this->assertStringContainsString("filename*=utf-8''".rawurlencode('été "1".txt'), (string) $response->headers->get('Content-Disposition'));

            // A PDF keeps the viewer of the browser, as in the storage API.
            $pdf = $this->s3($method, '/docs/report.pdf')->assertOk();
            $this->assertSame('nosniff', $pdf->headers->get('X-Content-Type-Options'));
            $this->assertStringContainsString('report.pdf', (string) $pdf->headers->get('Content-Disposition'));
            $this->assertNull($pdf->headers->get('Content-Security-Policy'));
        }
    }

    public function test_a_listing_of_many_common_prefixes_is_cut_and_resumes_where_it_stopped(): void
    {
        config(['supabase-storage.s3.list_max_prefixes' => 3]);
        $expected = ['a.txt'];

        $this->putObject('docs', 'a.txt', 'a')->assertOk();
        for ($i = 1; $i <= 8; $i++) {
            $this->putObject('docs', "f{$i}/one.txt", '1')->assertOk();
            $this->putObject('docs', "f{$i}/two.txt", '2')->assertOk();
            $expected[] = "f{$i}/";
        }
        $this->putObject('docs', 'z.txt', 'z')->assertOk();
        $expected[] = 'z.txt';

        $pages = [];
        $token = null;

        do {
            $page = $this->xml($this->s3('GET', '/docs', ['list-type' => '2', 'delimiter' => '/'] + ($token !== null ? ['continuation-token' => $token] : []))->assertOk());
            $pages[] = array_merge($this->texts($page, 'Contents/Key'), $this->texts($page, 'CommonPrefixes/Prefix'));
            $token = (string) $page->IsTruncated === 'true' ? (string) $page->NextContinuationToken : null;
        } while ($token !== null && count($pages) < 10);

        // Three prefixes per call, nothing twice, nothing missing.
        $this->assertSame([['a.txt', 'f1/', 'f2/', 'f3/'], ['f4/', 'f5/', 'f6/'], ['z.txt', 'f7/', 'f8/']], $pages);
        $this->assertSame($expected, collect($pages)->flatten()->sort()->values()->all());

        // The last prefix of a bucket: not truncated, no empty page after it.
        StorageObject::query()->where('bucket_id', 'docs')->whereRaw("name > 'f7'")->delete();
        $first = $this->xml($this->s3('GET', '/docs', ['list-type' => '2', 'delimiter' => '/'])->assertOk());
        $this->assertSame('true', (string) $first->IsTruncated);
        $second = $this->xml($this->s3('GET', '/docs', ['list-type' => '2', 'delimiter' => '/', 'continuation-token' => (string) $first->NextContinuationToken])->assertOk());
        $this->assertSame(['f4/', 'f5/', 'f6/'], $this->texts($second, 'CommonPrefixes/Prefix'));
        $this->assertSame('false', (string) $second->IsTruncated);
    }

    public function test_the_path_is_signed_in_its_canonical_form_as_aws_does(): void
    {
        $credential = new S3Credential('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', ['examplebucket'], false);
        $find = static fn (string $id): ?S3Credential => $id === $credential->accessKeyId ? $credential : null;
        $verifier = new SignatureV4('us-east-1');
        $now = new DateTimeImmutable('2013-05-24T00:00:00Z');
        $scope = '20130524/us-east-1/s3/aws4_request';

        // What an SDK signs: the canonical path, whatever goes on the wire.
        $headers = function (string $canonicalPath) use ($credential, $scope): array {
            $canonical = implode("\n", ['GET', $canonicalPath, '', 'host:examplebucket.s3.amazonaws.com', 'x-amz-content-sha256:'.self::EMPTY, 'x-amz-date:20130524T000000Z', '', 'host;x-amz-content-sha256;x-amz-date', self::EMPTY]);
            $signature = hash_hmac('sha256', implode("\n", ['AWS4-HMAC-SHA256', '20130524T000000Z', $scope, hash('sha256', $canonical)]), $this->signingKey($credential->secret, '20130524', 'us-east-1'));

            return [
                'host' => 'examplebucket.s3.amazonaws.com',
                'x-amz-content-sha256' => self::EMPTY,
                'x-amz-date' => '20130524T000000Z',
                'authorization' => "AWS4-HMAC-SHA256 Credential={$credential->accessKeyId}/{$scope},SignedHeaders=host;x-amz-content-sha256;x-amz-date,Signature={$signature}",
            ];
        };

        foreach ([
            // Lower-case hex digits on the wire.
            ['/docs/caf%C3%A9.txt', '/docs/caf%c3%a9.txt'],
            // Characters a client leaves as they are.
            ['/docs/a%21%2A%27%28%29b.txt', "/docs/a!*'()b.txt"],
            // Already canonical: encoded once, never twice; an encoded slash stays in its segment.
            ['/docs/a%20b%2Fc%25d.txt', '/docs/a%20b%2Fc%25d.txt'],
            ['/docs//a/', '/docs//a/'],
        ] as [$canonicalPath, $rawPath]) {
            $this->assertSame($canonicalPath, SignatureV4::canonicalUri($rawPath));
            $verifier->verify('GET', $rawPath, '', $headers($canonicalPath), $find, $now);
        }

        // Another object than the one that was signed.
        try {
            $verifier->verify('GET', '/docs/cafe.txt', '', $headers('/docs/caf%C3%A9.txt'), $find, $now);
            $this->fail('The verifier accepted a path that was not signed.');
        } catch (S3Exception $exception) {
            $this->assertSame('SignatureDoesNotMatch', $exception->s3Code);
        }

        // End to end: an object whose name is sent with lower-case escapes.
        $this->putObject('docs', 'café.txt', 'hello')->assertOk();
        $this->assertSame('hello', $this->s3('GET', '/docs/café.txt', rawPath: self::ENDPOINT.'/docs/caf%c3%a9.txt')->assertOk()->streamedContent());
    }

    public function test_an_unknown_payload_marker_is_refused(): void
    {
        foreach (['STREAMING-AWS4-ECDSA-P256-SHA256-PAYLOAD', 'STREAMING-UNSIGNED-PAYLOAD', 'STREAMING-', 'not-a-digest', strtoupper(self::EMPTY)] as $marker) {
            $this->assertS3Error($this->s3('PUT', '/docs/marker.txt', body: "5\r\nhello\r\n0\r\n\r\n", headers: ['x-amz-content-sha256' => $marker]), 400, 'InvalidArgument');
        }

        $this->assertNull(StorageObject::query()->where('name', 'marker.txt')->first());
        $this->s3('PUT', '/docs/marker.txt', body: 'hello', headers: ['x-amz-content-sha256' => 'UNSIGNED-PAYLOAD'])->assertOk();
    }

    // ---- Helpers ------------------------------------------------------------

    /**
     * @param  list<string>  $buckets
     * @return array{id: string, secret: string}
     */
    private function makeKey(array $buckets, bool $readOnly = false): array
    {
        $id = 'SL'.strtoupper(Str::random(18));
        $secret = Str::random(40);

        app(Vault::class)->put(VaultS3Credentials::secretName($id), $secret);
        StorageS3Key::query()->create(['access_key_id' => $id, 'name' => 'test', 'buckets' => $buckets, 'read_only' => $readOnly]);

        return ['id' => $id, 'secret' => $secret];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array{id: string, secret: string}|null  $key
     */
    private function putObject(string $bucket, string $name, string $content, array $headers = [], ?array $key = null): TestResponse
    {
        return $this->s3('PUT', "/{$bucket}/{$name}", body: $content, headers: $headers, key: $key);
    }

    /**
     * A request signed in the Authorization header.
     *
     * @param  array<string, string>  $query
     * @param  array<string, string>  $headers  signed when their name starts with x-amz-, sent as they are otherwise
     * @param  array<string, string>  $unsigned  headers added after the signature
     * @param  array{id: string, secret: string}|null  $key
     * @param  string|null  $rawPath  the full path put on the wire as it is, instead of the encoded $path
     */
    private function s3(
        string $method,
        string $path,
        array $query = [],
        string $body = '',
        array $headers = [],
        ?array $key = null,
        ?Carbon $at = null,
        string $region = 'us-east-1',
        ?string $sendPath = null,
        array $unsigned = [],
        ?callable $bodyFromSignature = null,
        ?string $rawPath = null,
    ): TestResponse {
        $key ??= $this->key;
        $at ??= Carbon::now();
        $amzDate = $at->copy()->utc()->format('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $scope = "{$date}/{$region}/s3/aws4_request";

        $signedHeaders = ['host' => $this->host(), 'x-amz-date' => $amzDate, 'x-amz-content-sha256' => hash('sha256', $body)];
        foreach ($headers as $name => $value) {
            if (str_starts_with(strtolower($name), 'x-amz-') || strtolower($name) === 'range') {
                $signedHeaders[strtolower($name)] = $value;
            }
        }
        ksort($signedHeaders);

        $canonicalHeaders = '';
        foreach ($signedHeaders as $name => $value) {
            $canonicalHeaders .= "{$name}:{$value}\n";
        }

        $canonical = implode("\n", [
            $method,
            $this->encodePath($path),
            $this->canonicalQuery($query),
            $canonicalHeaders,
            implode(';', array_keys($signedHeaders)),
            $signedHeaders['x-amz-content-sha256'],
        ]);
        $signingKey = $this->signingKey($key['secret'], $date, $region);
        $signature = hash_hmac('sha256', implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]), $signingKey);

        if ($bodyFromSignature !== null) {
            $body = $bodyFromSignature($signature, $amzDate, $scope, $signingKey);
        }

        $sent = array_merge($headers, $unsigned, $signedHeaders, [
            'Authorization' => "AWS4-HMAC-SHA256 Credential={$key['id']}/{$scope},SignedHeaders=".implode(';', array_keys($signedHeaders)).",Signature={$signature}",
        ]);
        $uri = ($rawPath ?? $this->encodePath($sendPath ?? $path)).($query === [] ? '' : '?'.$this->canonicalQuery($query));

        return $this->call($method, $uri, [], [], [], $this->server($sent), $body);
    }

    /**
     * @param  array{id: string, secret: string}|null  $key
     */
    private function presignedUrl(string $method, string $path, int $expires, ?array $key = null, ?Carbon $at = null): string
    {
        $key ??= $this->key;
        $amzDate = ($at ?? Carbon::now())->copy()->utc()->format('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $scope = "{$date}/us-east-1/s3/aws4_request";
        $query = $this->canonicalQuery([
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => "{$key['id']}/{$scope}",
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $expires,
            'X-Amz-SignedHeaders' => 'host',
        ]);
        $canonical = implode("\n", [$method, $this->encodePath($path), $query, 'host:'.$this->host()."\n", 'host', 'UNSIGNED-PAYLOAD']);
        $signature = hash_hmac('sha256', implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]), $this->signingKey($key['secret'], $date, 'us-east-1'));

        return $this->encodePath($path).'?'.$query.'&X-Amz-Signature='.$signature;
    }

    /**
     * @param  array{id: string, secret: string}|null  $key
     */
    private function presigned(string $method, string $path, int $expires, string $body = '', ?array $key = null, ?Carbon $at = null): TestResponse
    {
        return $this->call($method, $this->presignedUrl($method, $path, $expires, $key, $at), [], [], [], ['HTTP_HOST' => $this->host()], $body);
    }

    /**
     * The Host header the test client sends: the one of the application URL.
     */
    private function host(): string
    {
        $url = parse_url(url('/'));
        $port = $url['port'] ?? null;

        return ($url['host'] ?? 'localhost').($port === null || in_array($port, [80, 443], true) ? '' : ':'.$port);
    }

    private function signingKey(string $secret, string $date, string $region): string
    {
        $key = 'AWS4'.$secret;

        foreach ([$date, $region, 's3', 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }

        return $key;
    }

    private function encodePath(string $path): string
    {
        // The test client drops a trailing slash: the service root is signed without it.
        return self::ENDPOINT.($path === '/' ? '' : implode('/', array_map('rawurlencode', explode('/', $path))));
    }

    /**
     * @param  array<string, string>  $query
     */
    private function canonicalQuery(array $query): string
    {
        ksort($query);

        return implode('&', array_map(static fn (string $name, string $value): string => rawurlencode($name).'='.rawurlencode($value), array_keys($query), $query));
    }

    private function xml(TestResponse $response): SimpleXMLElement
    {
        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertInstanceOf(SimpleXMLElement::class, $xml, (string) $response->getContent());

        return $xml;
    }

    /**
     * @return list<string>
     */
    private function texts(SimpleXMLElement $xml, string $path): array
    {
        $nodes = [$xml];

        foreach (explode('/', $path) as $name) {
            $next = [];
            foreach ($nodes as $node) {
                foreach ($node->{$name} as $child) {
                    $next[] = $child;
                }
            }
            $nodes = $next;
        }

        return array_map(static fn (SimpleXMLElement $node): string => (string) $node, $nodes);
    }

    private function assertS3Error(TestResponse $response, int $status, ?string $code = null): void
    {
        $content = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $this->assertSame($status, $response->getStatusCode(), $content);

        if ($code !== null) {
            $this->assertStringContainsString("<Code>{$code}</Code>", $content);
        }
    }
}
