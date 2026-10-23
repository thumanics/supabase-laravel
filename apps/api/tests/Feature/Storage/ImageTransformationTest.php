<?php

namespace Tests\Feature\Storage;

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
        $this->assertSame([10, 10, 'image/png'], $this->dimensions($response->getContent()));
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{32}-[0-9a-f]{8}"$/', (string) $response->headers->get('ETag'));

        $response = $this->get('/storage/v1/render/image/public/images/wide.png?width=20')->assertOk();
        $this->assertSame([20, 10, 'image/png'], $this->dimensions($response->getContent()));
    }

    public function test_contain_and_fill_modes_on_authenticated_routes(): void
    {
        $contain = $this->get('/storage/v1/render/image/authenticated/private/wide.png?width=10&height=10&resize=contain')->assertOk();
        $this->assertSame([10, 5, 'image/png'], $this->dimensions($contain->getContent()));

        $fill = $this->get('/storage/v1/object/private/wide.png?width=10&height=10&resize=fill')->assertOk();
        $this->assertSame([10, 10, 'image/png'], $this->dimensions($fill->getContent()));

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
        $this->assertSame([8, 4, 'image/png'], $this->dimensions($response->getContent()));
    }

    public function test_invalid_parameters_and_non_images_are_refused(): void
    {
        $this->getJson('/storage/v1/object/private/wide.png?width=0')->assertStatus(400)->assertJsonPath('error', 'invalid_transformation');
        $this->getJson('/storage/v1/object/private/wide.png?width=99999')->assertStatus(400);
        $this->getJson('/storage/v1/object/private/wide.png?resize=crop')->assertStatus(400);
        $this->getJson('/storage/v1/object/private/wide.png?quality=5')->assertStatus(400);
        $this->getJson('/storage/v1/object/private/doc.pdf?width=10')->assertStatus(415);
    }
}
