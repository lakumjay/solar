<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentShare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CompanyDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function company(string $name): Company
    {
        return Company::create(['name' => $name]);
    }

    private function companyAdmin(Company $company): User
    {
        return User::factory()->create(['role' => 'company_admin', 'company_id' => $company->id]);
    }

    private function pdfFile(string $name = 'document.pdf', string $marker = 'one'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            "%PDF-1.4\n% synthetic {$marker}\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"
        );
    }

    private function txtFile(string $content, string $name = 'notes.txt'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function pngBytes(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    private function zipContent(array $files): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'doc-test-');
        $zip = new \ZipArchive;
        $zip->open($temp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = (string) file_get_contents($temp);
        @unlink($temp);

        return $content;
    }

    private function upload(User $user, Company $company, UploadedFile $file, array $extra = [])
    {
        return $this->actingAs($user)->withHeader('Accept', 'application/json')->post('/api/documents', array_merge([
            'company_id' => $company->id,
            'file' => $file,
            'title' => 'Synthetic document',
            'category' => 'Other',
        ], $extra));
    }

    public function test_company_isolation_and_a_new_company_works_without_code_changes(): void
    {
        $first = $this->company('First Solar');
        $second = $this->company('Second Solar');
        $firstAdmin = $this->companyAdmin($first);
        $secondAdmin = $this->companyAdmin($second);
        $super = User::factory()->create(['role' => 'super_admin']);

        $id = $this->upload($firstAdmin, $first, $this->txtFile('First company secret note'))
            ->assertCreated()->json('document.id');

        $this->actingAs($secondAdmin)->getJson("/api/documents?company_id={$second->id}")
            ->assertOk()->assertJsonCount(0, 'documents');
        $this->actingAs($secondAdmin)->getJson("/api/documents?company_id={$first->id}")->assertForbidden();
        $this->actingAs($secondAdmin)->getJson("/api/documents/{$id}")->assertForbidden();
        $this->actingAs($secondAdmin)->getJson("/api/documents/{$id}/file")->assertForbidden();
        $this->actingAs($secondAdmin)->getJson('/api/documents/bootstrap')
            ->assertOk()->assertJsonCount(1, 'companies')->assertJsonPath('companies.0.id', $second->id);

        $this->actingAs($super)->getJson("/api/documents/{$id}")->assertOk();

        $new = $this->company('Brand New Solar');
        $this->actingAs($super)->getJson('/api/documents/bootstrap')->assertOk()->assertJsonCount(3, 'companies');
        $this->upload($super, $new, $this->txtFile('New company first document'), ['category' => 'PAN'])
            ->assertCreated()->assertJsonPath('document.company_name', 'Brand New Solar');
    }

    public function test_permissions_defaults_and_employee_has_no_document_access(): void
    {
        $company = $this->company('Permission Solar');
        $admin = $this->companyAdmin($company);
        $id = $this->upload($admin, $company, $this->txtFile('Permission test note'))->assertCreated()->json('document.id');

        // Company admin with null permissions gets all five by default.
        $this->actingAs($admin)->getJson('/api/documents/bootstrap')->assertOk()
            ->assertJsonPath('permissions.view', true)
            ->assertJsonPath('permissions.upload', true)
            ->assertJsonPath('permissions.edit', true)
            ->assertJsonPath('permissions.delete', true)
            ->assertJsonPath('permissions.share', true)
            ->assertJsonPath('limits.allowed_extensions.0', 'pdf');

        $employee = User::factory()->create(['role' => 'employee', 'company_id' => $company->id]);
        $this->actingAs($employee)->getJson('/api/documents/bootstrap')->assertOk()
            ->assertJsonPath('permissions.view', false)
            ->assertJsonPath('storage.total_bytes', 0);
        $this->actingAs($employee)->getJson('/api/documents')->assertForbidden();
        $this->upload($employee, $company, $this->txtFile('Employee attempt'))->assertForbidden();

        // Explicit permissions are never widened by the new defaults.
        $explicitAdmin = User::factory()->create([
            'role' => 'company_admin', 'company_id' => $company->id, 'permissions' => ['view_dashboard'],
        ]);
        $this->actingAs($explicitAdmin)->getJson('/api/documents')->assertForbidden();

        $viewer = User::factory()->create([
            'role' => 'viewer', 'company_id' => $company->id, 'permissions' => ['view_documents'],
        ]);
        $this->actingAs($viewer)->getJson('/api/documents')->assertOk()->assertJsonCount(1, 'documents');
        $this->upload($viewer, $company, $this->txtFile('Viewer attempt'))->assertForbidden();
        $this->actingAs($viewer)->postJson("/api/documents/{$id}", ['title' => 'Changed'])->assertForbidden();
        $this->actingAs($viewer)->postJson("/api/documents/{$id}/delete")->assertForbidden();
        $this->actingAs($viewer)->postJson("/api/documents/{$id}/shares", ['days' => 7])->assertForbidden();

        // A user without a company gets no document company at all.
        $homeless = User::factory()->create([
            'role' => 'data_entry', 'company_id' => null,
            'permissions' => ['view_documents', 'upload_documents'],
        ]);
        $this->actingAs($homeless)->getJson('/api/documents/bootstrap')->assertOk()->assertJsonCount(0, 'companies');
        $this->actingAs($homeless)->getJson('/api/documents')->assertOk()->assertJsonCount(0, 'documents');
        $this->upload($homeless, $company, $this->txtFile('No company attempt'))->assertForbidden();
    }

    public function test_files_are_private_and_executables_are_blocked(): void
    {
        $this->getJson('/api/documents/1/file')->assertUnauthorized();

        $company = $this->company('Private Solar');
        $admin = $this->companyAdmin($company);
        $id = $this->upload($admin, $company, $this->txtFile('Private stored note'))->assertCreated()->json('document.id');
        $version = CompanyDocument::findOrFail($id)->currentVersion;
        $this->assertStringStartsWith('company-documents/'.$company->id.'/', $version->stored_path);
        Storage::disk('local')->assertExists($version->stored_path);
        $this->actingAs($admin)->get("/api/documents/{$id}/file")
            ->assertOk()->assertSee('Private stored note', false);

        // The local disk has serve=true for billing logos. An unsigned
        // storage URL must never serve a company document.
        $unsigned = $this->get('/storage/'.$version->stored_path);
        $this->assertNotSame(200, $unsigned->getStatusCode(), 'Unsigned storage URL served a private document');

        $this->upload($admin, $company, UploadedFile::fake()->createWithContent('tool.exe', 'MZ fake program'))
            ->assertUnprocessable();
        $this->upload($admin, $company, UploadedFile::fake()->createWithContent('fake.pdf', 'MZ fake program in pdf clothes'))
            ->assertUnprocessable();
        $this->upload($admin, $company, UploadedFile::fake()->createWithContent('shell.txt', '<?php echo 1;'))
            ->assertUnprocessable();
        $this->upload($admin, $company, UploadedFile::fake()->createWithContent('photo.png', 'plain text, not a png'))
            ->assertUnprocessable();
    }

    public function test_pdf_page_search_snippet_suggestions_filters_and_fuzzy(): void
    {
        $company = $this->company('Search Solar');
        $admin = $this->companyAdmin($company);
        $this->upload($admin, $company, $this->pdfFile('gst.pdf', 'search'), [
            'title' => 'GST certificate',
            'category' => 'GST',
            'tags' => json_encode(['tax', 'registration']),
            'financial_year' => '2025-26',
            'pages_json' => json_encode([
                ['page_number' => 1, 'text' => 'Goods and services tax registration certificate'],
                ['page_number' => 2, 'text' => 'PGVCL consumer details with sanctioned load of 900 kW at Sarva'],
                ['page_number' => 3, 'text' => 'Terms and conditions page'],
            ]),
            'processing_status' => 'completed',
        ])->assertCreated()
            ->assertJsonPath('document.current_version.page_count', 3)
            ->assertJsonPath('document.tags.0', 'tax');
        $this->upload($admin, $company, $this->txtFile('Unrelated bank note'), [
            'title' => 'Bank note', 'category' => 'Bank', 'financial_year' => '2024-25',
        ])->assertCreated();

        $found = $this->actingAs($admin)
            ->getJson("/api/documents?company_id={$company->id}&q=".urlencode('sanctioned load'))
            ->assertOk()->assertJsonCount(1, 'documents');
        $this->assertSame(2, $found->json('documents.0.match.page_number'));
        $this->assertStringContainsString('sanctioned load', $found->json('documents.0.match.snippet'));

        $this->actingAs($admin)->getJson("/api/documents/suggestions?company_id={$company->id}&q=sanctioned")
            ->assertOk()->assertJsonCount(1, 'suggestions')
            ->assertJsonPath('suggestions.0.page_number', 2);

        // One small typing mistake still finds it.
        $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}&q=sanctined")
            ->assertOk()->assertJsonCount(1, 'documents');

        $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}&category=GST&financial_year=2025-26&type=pdf")
            ->assertOk()->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.title', 'GST certificate');
        $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}&type=image")
            ->assertOk()->assertJsonCount(0, 'documents');
    }

    public function test_duplicate_file_returns_409_until_allowed(): void
    {
        $company = $this->company('Duplicate Solar');
        $other = $this->company('Other Duplicate Solar');
        $admin = $this->companyAdmin($company);
        $super = User::factory()->create(['role' => 'super_admin']);
        $id = $this->upload($admin, $company, $this->txtFile('Exact same content'), ['title' => 'Original copy'])
            ->assertCreated()->json('document.id');

        $this->upload($admin, $company, $this->txtFile('Exact same content'), ['title' => 'Second copy'])
            ->assertStatus(409)
            ->assertJsonPath('duplicate.id', $id)
            ->assertJsonPath('duplicate.title', 'Original copy');
        $this->upload($admin, $company, $this->txtFile('Exact same content'), [
            'title' => 'Second copy', 'allow_duplicate' => 1,
        ])->assertCreated();
        // The same file in another company is not a duplicate.
        $this->upload($super, $other, $this->txtFile('Exact same content'))->assertCreated();
    }

    public function test_version_history_keeps_old_file_and_text(): void
    {
        $company = $this->company('Version Solar');
        $admin = $this->companyAdmin($company);
        $id = $this->upload($admin, $company, $this->txtFile('Agreement version one text'))
            ->assertCreated()->json('document.id');

        $this->actingAs($admin)->withHeader('Accept', 'application/json')
            ->post("/api/documents/{$id}/versions", ['file' => $this->txtFile('Agreement version two text')])
            ->assertOk()->assertJsonPath('document.current_version.version_number', 2);

        $show = $this->actingAs($admin)->getJson("/api/documents/{$id}")->assertOk()
            ->assertJsonCount(2, 'document.versions')
            ->assertJsonPath('document.versions.0.version_number', 2);
        $oldVersionId = $show->json('document.versions.1.id');
        $this->actingAs($admin)->get("/api/documents/{$id}/file?version_id={$oldVersionId}")
            ->assertOk()->assertSee('version one', false);
        $this->actingAs($admin)->getJson("/api/documents/{$id}/text")->assertOk()
            ->assertJsonPath('pages.0.text', 'Agreement version two text');
        // Search uses the current version only.
        $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}&q=".urlencode('version one'))
            ->assertOk()->assertJsonCount(0, 'documents');
    }

    public function test_trash_restore_and_permanent_delete(): void
    {
        $company = $this->company('Trash Solar');
        $admin = $this->companyAdmin($company);
        $id = $this->upload($admin, $company, $this->txtFile('Trash cycle note'))->assertCreated()->json('document.id');
        $path = CompanyDocument::findOrFail($id)->currentVersion->stored_path;

        $this->actingAs($admin)->postJson("/api/documents/{$id}/permanent-delete")->assertUnprocessable();
        $this->actingAs($admin)->postJson("/api/documents/{$id}/delete")->assertOk();
        $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}")->assertOk()->assertJsonCount(0, 'documents');
        $trash = $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}&scope=trash")
            ->assertOk()->assertJsonCount(1, 'documents');
        $this->assertGreaterThan(0, $trash->json('storage.trash_bytes'));

        $this->actingAs($admin)->postJson("/api/documents/{$id}/restore")->assertOk()
            ->assertJsonPath('document.deleted_at', null);
        $this->actingAs($admin)->postJson("/api/documents/{$id}/delete")->assertOk();
        $this->actingAs($admin)->postJson("/api/documents/{$id}/permanent-delete")->assertOk();

        $this->assertSame(0, CompanyDocument::withTrashed()->whereKey($id)->count());
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(1, DB::table('company_document_audits')->where('action', 'permanent_deleted')->count());
    }

    public function test_expiry_reminders_and_required_checklist(): void
    {
        $company = $this->company('Expiry Solar');
        $admin = $this->companyAdmin($company);
        $this->upload($admin, $company, $this->txtFile('GST expiry note'), [
            'title' => 'GST paper', 'category' => 'GST', 'expiry_date' => now()->addDays(10)->toDateString(),
        ])->assertCreated();
        $this->upload($admin, $company, $this->txtFile('Insurance expiry note'), [
            'title' => 'Insurance paper', 'category' => 'Insurance', 'expiry_date' => now()->subDay()->toDateString(),
        ])->assertCreated();
        $this->upload($admin, $company, $this->txtFile('PAN far note'), [
            'title' => 'PAN paper', 'category' => 'PAN', 'expiry_date' => now()->addDays(90)->toDateString(),
        ])->assertCreated();

        $index = $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}")
            ->assertOk()->assertJsonCount(2, 'reminders')->assertJsonCount(7, 'checklist');
        $checklist = collect($index->json('checklist'))->keyBy('category');
        $this->assertTrue($checklist['GST']['present']);
        $this->assertSame(1, $checklist['Insurance']['count']);
        $this->assertFalse($checklist['Bank']['present']);
    }

    public function test_zip_download_is_company_and_year_scoped(): void
    {
        if (! class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension is not available.');
        }
        $company = $this->company('Zip Solar');
        $other = $this->company('Zip Other Solar');
        $admin = $this->companyAdmin($company);
        $this->upload($admin, $company, $this->txtFile('Zip year one'), [
            'title' => 'Year GST', 'category' => 'GST', 'financial_year' => '2025-26',
        ])->assertCreated();
        $this->upload($admin, $company, $this->txtFile('Zip year two'), [
            'title' => 'Year Bill', 'category' => 'Bill', 'financial_year' => '2025-26',
        ])->assertCreated();
        $this->upload($admin, $company, $this->txtFile('Zip old year'), [
            'title' => 'Old Bill', 'category' => 'Bill', 'financial_year' => '2024-25',
        ])->assertCreated();

        $this->actingAs($admin)->getJson("/api/documents/download-zip?company_id={$other->id}")->assertForbidden();
        $response = $this->actingAs($admin)
            ->get("/api/documents/download-zip?company_id={$company->id}&financial_year=2025-26")
            ->assertOk();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);
        $this->assertSame(['Bill/Year Bill.txt', 'GST/Year GST.txt'], $names);
        $this->assertSame(2, DB::table('company_document_audits')->where('action', 'zip_download')->count());
    }

    public function test_share_link_is_hashed_expiring_and_revocable(): void
    {
        $company = $this->company('Share Solar');
        $admin = $this->companyAdmin($company);
        $id = $this->upload($admin, $company, $this->txtFile('Shared agreement text'))->assertCreated()->json('document.id');

        $share = $this->actingAs($admin)->postJson("/api/documents/{$id}/shares", ['days' => 7])->assertOk();
        $path = parse_url($share->json('url'), PHP_URL_PATH);
        $token = basename($path);
        $this->assertNotSame($token, CompanyDocumentShare::findOrFail($share->json('share_id'))->token_hash);

        auth()->logout();
        $this->get($path)->assertOk()->assertSee('Shared agreement text', false);

        $this->actingAs($admin)->postJson('/api/documents/shares/'.$share->json('share_id').'/revoke')->assertOk();
        $this->get($path)->assertStatus(410);

        $second = $this->actingAs($admin)->postJson("/api/documents/{$id}/shares", ['days' => 1])->assertOk();
        CompanyDocumentShare::whereKey($second->json('share_id'))->update(['expires_at' => now()->subMinute()]);
        $this->get(parse_url($second->json('url'), PHP_URL_PATH))->assertStatus(410);
        $this->assertSame(1, DB::table('company_document_audits')->where('action', 'shared_download')->whereNull('user_id')->count());
    }

    public function test_audit_trail_pins_favourites_and_browser_retry_flow(): void
    {
        $company = $this->company('Audit Solar');
        $admin = $this->companyAdmin($company);
        $id = $this->upload($admin, $company, $this->pdfFile('scan.pdf', 'audit'), ['title' => 'Scanned land paper'])
            ->assertCreated()
            ->assertJsonPath('document.current_version.processing_status', 'failed')
            ->json('document.id');

        $this->actingAs($admin)->postJson("/api/documents/{$id}/retry-processing")->assertOk()
            ->assertJsonPath('status', 'needs_browser');
        $this->actingAs($admin)->postJson("/api/documents/{$id}/pages", [
            'pages_json' => json_encode([['page_number' => 1, 'text' => 'Survey number 42 land at Sarva']]),
            'processing_status' => 'completed',
        ])->assertOk()->assertJsonPath('document.current_version.processing_status', 'completed');

        $this->actingAs($admin)->get("/api/documents/{$id}/file")->assertOk();
        $this->actingAs($admin)->get("/api/documents/{$id}/file?download=1")->assertOk();
        $this->actingAs($admin)->postJson("/api/documents/{$id}", ['category' => 'Land'])->assertOk();
        $this->actingAs($admin)->postJson("/api/documents/{$id}/toggle", ['field' => 'pinned', 'value' => true])
            ->assertOk()->assertJsonPath('document.pinned', true);
        $this->actingAs($admin)->postJson("/api/documents/{$id}/toggle", ['field' => 'favourite', 'value' => true])
            ->assertOk()->assertJsonPath('document.favourite', true);

        $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}&scope=pinned")
            ->assertOk()->assertJsonCount(1, 'documents');
        $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}&scope=recent")
            ->assertOk()->assertJsonCount(1, 'documents');
        $actions = collect($this->actingAs($admin)->getJson("/api/documents/{$id}")->assertOk()->json('document.audits'))
            ->pluck('action')->all();
        foreach (['uploaded', 'viewed', 'downloaded', 'edited'] as $action) {
            $this->assertContains($action, $actions);
        }
    }

    public function test_txt_is_gzipped_smaller_and_downloads_as_the_original(): void
    {
        if (! function_exists('gzencode')) {
            $this->markTestSkipped('zlib extension is not available.');
        }
        $company = $this->company('Gzip Solar');
        $admin = $this->companyAdmin($company);
        $content = str_repeat("Solar generation note for the Sarva plant.\n", 400);
        $created = $this->upload($admin, $company, $this->txtFile($content))->assertCreated()
            ->assertJsonPath('document.current_version.compression_status', 'compressed');
        $this->assertLessThan(
            $created->json('document.current_version.original_size'),
            $created->json('document.current_version.stored_size')
        );
        $id = $created->json('document.id');
        $this->assertSame($content, $this->actingAs($admin)->get("/api/documents/{$id}/file?download=1")->assertOk()->getContent());
    }

    public function test_already_compressed_zip_is_not_bloated_and_docx_text_is_read(): void
    {
        if (! class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension is not available.');
        }
        $company = $this->company('Archive Solar');
        $admin = $this->companyAdmin($company);
        $zip = $this->zipContent(['random.bin' => random_bytes(5000), 'readme.txt' => 'hello']);
        $created = $this->upload($admin, $company, UploadedFile::fake()->createWithContent('bundle.zip', $zip))
            ->assertCreated()
            ->assertJsonPath('document.current_version.compression_status', 'already_compressed');
        $this->assertSame(strlen($zip), $created->json('document.current_version.stored_size'));
        $this->assertSame(strlen($zip), $created->json('document.current_version.original_size'));
        // ZIP search knows the file names inside, without extracting them.
        $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}&q=random.bin")
            ->assertOk()->assertJsonCount(1, 'documents');

        $docx = $this->zipContent([
            'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="urn:x"><w:body>'
                .'<w:p><w:r><w:t>Land agreement survey number 42</w:t></w:r></w:p></w:body></w:document>',
        ]);
        $this->upload($admin, $company, UploadedFile::fake()->createWithContent('agreement.docx', $docx), [
            'title' => 'Agreement file', 'category' => 'Agreement',
        ])->assertCreated()->assertJsonPath('document.current_version.processing_status', 'completed');
        $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}&q=".urlencode('survey number 42'))
            ->assertOk()->assertJsonCount(1, 'documents');
    }

    public function test_browser_compressed_image_keeps_original_and_stored_sizes(): void
    {
        $company = $this->company('Image Solar');
        $admin = $this->companyAdmin($company);
        $created = $this->upload($admin, $company, UploadedFile::fake()->createWithContent('pan.png', $this->pngBytes()), [
            'title' => 'PAN card photo',
            'category' => 'PAN',
            'original_size' => 2000000,
            'original_sha256' => hash('sha256', 'synthetic original image'),
            'client_compression_status' => 'compressed',
            'client_compression_note' => 'Compressed in the browser.',
            'pages_json' => json_encode([['page_number' => 1, 'text' => 'Permanent account number card']]),
            'processing_status' => 'completed',
            'thumbnail' => UploadedFile::fake()->createWithContent('thumb.png', $this->pngBytes()),
        ])->assertCreated()
            ->assertJsonPath('document.current_version.original_size', 2000000)
            ->assertJsonPath('document.current_version.compression_status', 'compressed')
            ->assertJsonPath('document.current_version.has_thumbnail', true);
        $this->assertLessThan(2000000, $created->json('document.current_version.stored_size'));
        $this->assertGreaterThan(90, $created->json('document.current_version.saving_percent'));
        $id = $created->json('document.id');
        $this->actingAs($admin)->get("/api/documents/{$id}/thumbnail")->assertOk();
        $this->actingAs($admin)->getJson("/api/documents?company_id={$company->id}&q=".urlencode('permanent account'))
            ->assertOk()->assertJsonCount(1, 'documents');
    }
}
