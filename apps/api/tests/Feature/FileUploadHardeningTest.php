<?php

namespace Tests\Feature;

use App\Models\TemporyFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Temporary uploads (/api/files/*): extension allow-list, bounded chunks,
 * content sniffing, private disk with relative paths and owner-only deletion.
 */
class FileUploadHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private User $user;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = (string) config('uploads.disk', 'temporaryDirectory');
        Storage::fake($this->disk);

        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->user = User::factory()->create([
            'email_verified_at' => now(),
            'is_blocked' => false,
            'otp_enabled' => false,
        ]);
        $this->user->assignRole('user');
        Sanctum::actingAs($this->user);
    }

    private function chunk(int $index, int $total, string $content, string $name = 'report-2026.pdf', string $identifier = 'report-2026.pdf_123_456'): TestResponse
    {
        return $this->post('/api/files/upload-chunk', [
            'file' => UploadedFile::fake()->createWithContent("chunk_{$index}", $content),
            'chunkIndex' => $index,
            'totalChunks' => $total,
            'fileIdentifier' => $identifier,
            'originalName' => $name,
            'collection' => 'documents',
            'hashField' => 'document_hash',
        ], ['Accept' => 'application/json']);
    }

    public function test_a_chunked_pdf_is_assembled_on_the_private_disk(): void
    {
        $half = intdiv(strlen(self::PDF), 2);

        $this->chunk(0, 2, substr(self::PDF, 0, $half))
            ->assertOk()->assertJsonPath('completed', false);

        $response = $this->chunk(1, 2, substr(self::PDF, $half))
            ->assertOk()
            ->assertJsonPath('completed', true)
            ->assertJsonPath('data.original_name', 'report-2026.pdf')
            ->assertJsonPath('data.type', 'pdf');

        $temp = TemporyFile::findOrFail($response->json('data.id'));
        $this->assertStringStartsWith("uploads/{$this->user->id}/", $temp->path);
        $this->assertStringEndsWith('.pdf', $temp->path);
        $this->assertStringNotContainsString('http', $temp->path);

        $this->assertSame(self::PDF, Storage::disk($this->disk)->get($temp->path));
        $this->assertSame([], Storage::disk($this->disk)->allFiles('chunks'), 'chunks must be cleaned up');
    }

    public function test_a_php_extension_is_refused(): void
    {
        $this->chunk(0, 1, '<?php echo 1;', 'shell.php')->assertStatus(422);

        $this->assertSame([], Storage::disk($this->disk)->allFiles());
    }

    public function test_html_content_disguised_as_pdf_is_refused_after_assembly(): void
    {
        $this->chunk(0, 1, '<html><script>alert(1)</script></html>', 'invoice.pdf')->assertStatus(422);

        $this->assertSame([], Storage::disk($this->disk)->allFiles());
        $this->assertSame(0, TemporyFile::count());
    }

    public function test_the_file_identifier_cannot_traverse_directories(): void
    {
        $this->chunk(0, 2, self::PDF, 'a.pdf', '../../../../evil')->assertStatus(422);

        $this->assertSame([], Storage::disk($this->disk)->allFiles());
    }

    public function test_chunk_index_must_be_within_the_declared_count(): void
    {
        $this->chunk(2, 2, self::PDF)->assertStatus(422);
        $this->chunk(-1, 2, self::PDF)->assertStatus(422);
        $this->chunk(0, 999999, self::PDF)->assertStatus(422);
    }

    public function test_the_total_size_is_bounded(): void
    {
        config(['uploads.max_total_bytes' => 10]);

        $this->chunk(0, 1, self::PDF)->assertStatus(413);
        $this->assertSame(0, TemporyFile::count());
    }

    public function test_a_user_cannot_delete_another_users_temporary_file(): void
    {
        $other = User::factory()->create();
        $foreign = TemporyFile::create([
            'user_id' => $other->id,
            'original_name' => 'x.pdf',
            'path' => "uploads/{$other->id}/x.pdf",
            'type' => 'pdf',
            'collection' => 'documents',
            'uploaded_at' => now(),
            'confirmed' => false,
        ]);

        $this->deleteJson("/api/files/{$foreign->id}")->assertStatus(404);
        $this->assertNotNull($foreign->fresh());
    }
}
