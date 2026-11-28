<?php

namespace Tests\Feature\Storage;

use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Storage\Models\StorageObject;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Resize on download (?width=&height=&resize=&quality=) and /render/image.
 */
class ImageTransformationTest extends StorageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is required for the built-in transformer.');
        }

        $this->openBucket('images', true);
        $this->openBucket('private');
        $this->actAs($this->owner);
        $this->rawUpload('images', 'wide.png', $this->png(40, 20), 'image/png')->assertOk();
        $this->rawUpload('private', 'wide.png', $this->png(40, 20), 'image/png')->assertOk();
        $this->rawUpload('private', 'doc.pdf', self::PDF, 'application/pdf')->assertOk();
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
    }

    /**
     * @return array{0: int, 1: int, 2: string}
     */
    private function dimensions(string $content): array
    {
        $info = getimagesizefromstring($content);
        $this->assertNotFalse($info);

        return [$info[0], $info[1], $info['mime']];
    }

    public function test_cover_resize_on_a_public_download(): void
    {
        $this->asGuest();

        $response = $this->get('/storage/v1/object/public/images/wide.png?width=10&height=10')->assertOk();
        $this->assertSame([10, 10, 'image/png'], $this->dimensions($this->body($response)));
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{32}-[0-9a-f]{8}"$/', (string) $response->headers->get('ETag'));

        $response = $this->get('/storage/v1/render/image/public/images/wide.png?width=20')->assertOk();
        $this->assertSame([20, 10, 'image/png'], $this->dimensions($this->body($response)));
    }

    public function test_contain_and_fill_modes_on_authenticated_routes(): void
    {
        $contain = $this->get('/storage/v1/render/image/authenticated/private/wide.png?width=10&height=10&resize=contain')->assertOk();
        $this->assertSame([10, 5, 'image/png'], $this->dimensions($this->body($contain)));

        $fill = $this->get('/storage/v1/object/private/wide.png?width=10&height=10&resize=fill')->assertOk();
        $this->assertSame([10, 10, 'image/png'], $this->dimensions($this->body($fill)));

        $this->actAs($this->other);
        $this->get('/storage/v1/render/image/authenticated/private/wide.png?width=10')->assertNotFound();
    }

    public function test_a_signed_url_can_carry_a_transformation(): void
    {
        $signed = $this->postJson('/storage/v1/object/sign/private/wide.png', ['expiresIn' => 60, 'transform' => ['width' => 8, 'height' => 4]])
            ->assertOk()
            ->json('signedURL');

        $this->assertStringStartsWith('/render/image/sign/private/wide.png?token=', $signed);

        $this->asGuest();
        $response = $this->get('/storage/v1'.$signed)->assertOk();
        $this->assertSame([8, 4, 'image/png'], $this->dimensions($this->body($response)));
    }

    public function test_invalid_parameters_and_non_images_are_refused(): void
    {
        $this->getJson('/storage/v1/object/private/wide.png?width=0')->assertStatus(400)->assertJsonPath('error', 'invalid_transformation');
        $this->getJson('/storage/v1/object/private/wide.png?width=99999')->assertStatus(400);
        $this->getJson('/storage/v1/object/private/wide.png?resize=crop')->assertStatus(400);
        $this->getJson('/storage/v1/object/private/wide.png?quality=5')->assertStatus(400);
        $this->getJson('/storage/v1/object/private/doc.pdf?width=10')->assertStatus(415);
    }

    /**
     * @return array<string, string>
     */
    private function accept(string $accept): array
    {
        return ['Accept' => $accept];
    }

    public function test_webp_is_negotiated_from_the_accept_header(): void
    {
        $url = '/storage/v1/render/image/authenticated/private/wide.png?width=10';

        $webp = $this->get($url, $this->accept('image/webp,image/*;q=0.8'))->assertOk();
        $this->assertStringContainsString('Accept', (string) $webp->headers->get('Vary'));
        $this->assertSame([10, 5, 'image/webp'], $this->dimensions($this->body($webp)));
        $this->assertStringContainsString('image/webp', (string) $webp->headers->get('Content-Type'));

        $plain = $this->get($url, $this->accept('image/png'))->assertOk();
        $this->assertStringContainsString('Accept', (string) $plain->headers->get('Vary'));
        $this->assertSame('image/png', $this->dimensions($this->body($plain))[2]);
        $this->assertNotSame($webp->headers->get('ETag'), $plain->headers->get('ETag'));

        $origin = $this->get($url.'&format=origin', $this->accept('image/webp'))->assertOk();
        $this->assertSame('image/png', $this->dimensions($this->body($origin))[2]);
    }

    public function test_avif_is_preferred_when_gd_can_encode_it(): void
    {
        if (! function_exists('imageavif')) {
            $this->markTestSkipped('GD without AVIF support.');
        }

        $response = $this->get('/storage/v1/render/image/authenticated/private/wide.png?width=10', $this->accept('image/avif,image/webp'))->assertOk();
        $this->assertStringContainsString('image/avif', (string) $response->headers->get('Content-Type'));
        $this->assertSame('image/avif', $this->dimensions($this->body($response))[2]);
    }

    public function test_an_explicit_format_and_an_invalid_one(): void
    {
        $jpeg = $this->get('/storage/v1/render/image/authenticated/private/wide.png?width=10&format=jpeg')->assertOk();
        $this->assertSame([10, 5, 'image/jpeg'], $this->dimensions($this->body($jpeg)));

        $this->getJson('/storage/v1/render/image/authenticated/private/wide.png?format=bmp')->assertStatus(400)->assertJsonPath('error', 'invalid_transformation');
    }

    public function test_transformations_are_cached_and_dropped_with_the_object(): void
    {
        $url = '/storage/v1/render/image/authenticated/private/wide.png?width=10&format=origin';
        $object = StorageObject::query()->where('name', 'wide.png')->where('bucket_id', 'private')->firstOrFail();
        $directory = StorageObject::transformDirectoryFor($object->version);

        $first = $this->body($this->get($url)->assertOk());
        $this->assertCount(1, $this->disk()->files($directory));

        // A hit is served from the disk: alter the cached copy to prove it.
        $cached = $this->disk()->files($directory)[0];
        $marker = $this->png(10, 5);
        $this->disk()->put($cached, $marker);
        $this->assertSame($marker, $this->body($this->get($url)->assertOk()));
        $this->assertNotSame($first, $marker);

        $this->get($url.'&download=thumb.png')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=thumb.png');
        $this->assertCount(1, $this->disk()->files($directory), 'download is not part of the cache key');

        $this->rawUpload('private', 'wide.png', $this->png(80, 40), 'image/png', ['x-upsert' => 'true'])->assertOk();
        $this->assertSame([], $this->disk()->files($directory));
        $this->assertSame([10, 5, 'image/png'], $this->dimensions($this->body($this->get($url)->assertOk())));

        $object = StorageObject::query()->where('name', 'wide.png')->where('bucket_id', 'private')->firstOrFail();
        $this->assertCount(1, $this->disk()->files(StorageObject::transformDirectoryFor($object->version)));

        $this->delete('/storage/v1/object/private/wide.png')->assertOk();
        $this->assertSame([], $this->disk()->files(StorageObject::transformDirectoryFor($object->version)));
    }

    public function test_the_cache_can_be_disabled(): void
    {
        config(['supabase-storage.image_transformation.cache' => false]);

        $this->get('/storage/v1/render/image/authenticated/private/wide.png?width=10')->assertOk();

        $this->assertSame([], $this->disk()->allFiles('transforms'));
    }

    public function test_download_disposition_is_consistent_on_transformed_images(): void
    {
        $this->get('/storage/v1/render/image/authenticated/private/wide.png?width=10&download')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=wide.png');

        $this->get('/storage/v1/render/image/authenticated/private/wide.png?width=10')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'inline; filename=wide.png');
    }

    public function test_gif_keeps_its_type_and_is_never_negotiated(): void
    {
        $image = imagecreatetruecolor(30, 20);
        ob_start();
        imagegif($image);
        $gif = (string) ob_get_clean();
        $this->rawUpload('private', 'anim.gif', $gif, 'image/gif')->assertOk();

        $resized = $this->get('/storage/v1/render/image/authenticated/private/anim.gif?width=15', $this->accept('image/webp'))->assertOk();
        $this->assertSame([15, 10, 'image/gif'], $this->dimensions($this->body($resized)));

        $passThrough = $this->get('/storage/v1/render/image/authenticated/private/anim.gif?quality=50', $this->accept('image/webp'))->assertOk();
        $this->assertSame($gif, $this->body($passThrough));
    }

    public function test_pixel_caps_still_apply(): void
    {
        config(['supabase-storage.image_transformation.max_source_pixels' => 100]);

        $this->getJson('/storage/v1/render/image/authenticated/private/wide.png?width=10')->assertStatus(422)->assertJsonPath('error', 'image_too_large');
    }
}
