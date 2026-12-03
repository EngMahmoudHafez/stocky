<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\DocumentStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Sale / purchase / expense attachments used to keep the uploader's file
 * name and extension under public/images with no type check (x.php ran on
 * the server).
 */
class DocumentUploadSafetyTest extends TestCase
{
    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/documents/test-folder'));
        parent::tearDown();
    }

    public function test_scripts_and_unknown_types_are_rejected(): void
    {
        $php = UploadedFile::fake()->createWithContent('shell.php', "<?php system(\$_GET['c']); ?>");
        $fakePdf = UploadedFile::fake()->createWithContent('invoice.pdf.php', "<?php echo 1; ?>");
        $exe = UploadedFile::fake()->create('tool.exe', 10, 'application/x-msdownload');

        foreach ([$php, $fakePdf, $exe] as $file) {
            $this->assertTrue(
                Validator::make(['f' => $file], ['f' => DocumentStorage::rules()])->fails(),
                $file->getClientOriginalName().' must be rejected'
            );
        }
    }

    public function test_documents_and_images_are_accepted(): void
    {
        $pdf = UploadedFile::fake()->createWithContent('فاتورة مورد.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $png = UploadedFile::fake()->image('receipt.png', 40, 40);

        foreach ([$pdf, $png] as $file) {
            $this->assertTrue(Validator::make(['f' => $file], ['f' => DocumentStorage::rules()])->passes());
        }
    }

    public function test_stored_file_gets_a_random_name_in_private_storage(): void
    {
        $png = UploadedFile::fake()->image('../../evil name.png', 20, 20);

        $relative = DocumentStorage::store($png, 'test-folder');

        $this->assertMatchesRegularExpression('#^documents/test-folder/\d{4}/\d{2}/[A-Za-z0-9]{40}\.png$#', $relative);
        $this->assertFileExists(storage_path('app/'.$relative));
        $this->assertSame(storage_path('app/'.$relative), DocumentStorage::absolutePath($relative));
        $this->assertStringNotContainsString(public_path(), DocumentStorage::absolutePath($relative));
    }

    public function test_path_resolution_keeps_legacy_files_and_refuses_anything_else(): void
    {
        $this->assertSame(public_path('images/sale_documents/1_x_old.pdf'), DocumentStorage::absolutePath('images/sale_documents/1_x_old.pdf'));
        $this->assertNull(DocumentStorage::absolutePath('../.env'));
        $this->assertNull(DocumentStorage::absolutePath('documents/../../.env'));
        $this->assertNull(DocumentStorage::absolutePath('images/products/logo.png'));
        $this->assertNull(DocumentStorage::absolutePath('/etc/passwd'));
    }

    public function test_public_images_folder_refuses_to_run_scripts(): void
    {
        $rules = file_get_contents(public_path('images/.htaccess'));

        $this->assertStringContainsString('Require all denied', $rules);
        $this->assertMatchesRegularExpression('/php/i', $rules);
    }

    public function test_document_endpoints_require_login(): void
    {
        $this->postJson('/api/sales/1/documents')->assertStatus(401);
        $this->postJson('/api/purchases/1/documents')->assertStatus(401);
        $this->getJson('/api/sales/documents/1/download')->assertStatus(401);
    }
}
