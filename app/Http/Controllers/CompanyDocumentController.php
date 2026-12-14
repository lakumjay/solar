<?php

namespace App\Http\Controllers;

use App\Models\CompanyDocument;
use App\Models\CompanyDocumentShare;
use App\Models\CompanyDocumentUserFlag;
use App\Models\CompanyDocumentVersion;
use App\Services\CompanyDocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CompanyDocumentController extends Controller
{
    public function __construct(private CompanyDocumentService $documents) {}

    public function bootstrap(Request $request)
    {
        $user = $request->user();
        $canView = $user->hasPermission('view_documents');

        return response()->json([
            'companies' => $this->documents->accessibleCompanies($user)
                ->map(fn ($company) => ['id' => (int) $company->id, 'name' => $company->name])
                ->values(),
            'categories' => CompanyDocumentService::CATEGORIES,
            'permissions' => $this->documents->permissionsFor($user),
            'limits' => $this->documents->limits(),
            // A user without view access still gets the shape, with no data.
            'storage' => $this->documents->storageSummary($user, $canView),
        ]);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'view_documents');
        $companyId = $this->documents->resolveCompanyId($user, $request->input('company_id'));
        [$documents, $matches, $flags] = $this->documents->listDocuments($user, $companyId, [
            'q' => $request->input('q'),
            'category' => $request->input('category'),
            'financial_year' => $request->input('financial_year'),
            'type' => $request->input('type'),
            'scope' => $request->input('scope', 'active'),
        ]);
        $reminders = $this->documents->reminders($user, $companyId);
        $reminderFlags = $this->documents->flagsFor($user, $reminders->pluck('id')->all());

        return response()->json([
            'documents' => $documents->map(fn ($document) => $this->documents->present(
                $document,
                $flags[(int) $document->id] ?? null,
                $matches[(int) $document->id] ?? null
            ))->values(),
            'storage' => $this->documents->storageSummary($user),
            'checklist' => $this->documents->checklist($user, $companyId),
            'reminders' => $reminders->map(fn ($document) => $this->documents->present(
                $document,
                $reminderFlags[(int) $document->id] ?? null
            ))->values(),
        ]);
    }

    public function suggestions(Request $request)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'view_documents');
        $q = trim((string) $request->input('q', ''));
        if ($q === '') {
            return response()->json(['suggestions' => []]);
        }
        $companyId = $this->documents->resolveCompanyId($user, $request->input('company_id'));
        [$documents, $matches] = $this->documents->listDocuments($user, $companyId, ['q' => $q, 'scope' => 'active']);

        return response()->json([
            'suggestions' => $documents->take(8)->map(function ($document) use ($matches, $q) {
                $match = $matches[(int) $document->id] ?? null;
                $fallback = implode(' ', array_filter([
                    $document->title,
                    $document->currentVersion?->original_filename,
                    $document->category,
                    implode(' ', $document->tags ?? []),
                    $document->notes,
                ]));

                return [
                    'id' => (int) $document->id,
                    'title' => $document->title,
                    'company_name' => $document->company?->name,
                    'category' => $document->category,
                    'page_number' => $match['page_number'] ?? null,
                    'snippet' => $match['snippet'] ?? $this->documents->makeSnippet($fallback, $q),
                ];
            })->values(),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'upload_documents');
        $companyId = $this->documents->resolveCompanyId($user, $request->input('company_id'), true);
        $this->validateMetadata($request);
        $info = $this->documents->inspectUpload($request);

        if ($info['original_sha256'] && ! $request->boolean('allow_duplicate')) {
            $existing = CompanyDocumentVersion::where('original_sha256', $info['original_sha256'])
                ->whereHas('document', fn ($query) => $query->where('company_id', $companyId))
                ->with('document.company')
                ->first();
            if ($existing?->document) {
                return response()->json([
                    'message' => 'This exact file is already saved for this company as "'.$existing->document->title.'".',
                    'duplicate' => [
                        'id' => (int) $existing->document->id,
                        'title' => $existing->document->title,
                        'company_name' => $existing->document->company?->name,
                    ],
                ], 409);
            }
        }

        $document = CompanyDocument::create([
            'company_id' => $companyId,
            'title' => trim((string) $request->input('title', ''))
                ?: pathinfo($info['original_filename'], PATHINFO_FILENAME),
            'category' => $request->input('category') ?: 'Other',
            'tags' => $this->documents->parseTags($request->input('tags')),
            'financial_year' => trim((string) $request->input('financial_year', '')) ?: null,
            'notes' => trim((string) $request->input('notes', '')) ?: null,
            'expiry_date' => $request->input('expiry_date') ?: null,
            'created_by' => $user->id,
        ]);

        try {
            $this->documents->createVersion($document, $info, $request, $user, 1);
        } catch (\Throwable $e) {
            $document->forceDelete();
            throw $e;
        }
        $this->documents->audit($document, $user, 'uploaded', $info['original_filename']);

        return response()->json([
            'document' => $this->documents->present($this->documents->reload($document)),
        ], 201);
    }

    public function storeVersion(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'upload_documents');
        $document = $this->documents->findDocument($user, $document);
        abort_if($document->trashed(), 422, 'Restore this document from trash before uploading a new version.');
        $info = $this->documents->inspectUpload($request);
        $versionNumber = (int) $document->versions()->max('version_number') + 1;
        $this->documents->createVersion($document, $info, $request, $user, $versionNumber);
        $document->touch();
        $this->documents->audit($document, $user, 'version_uploaded', 'Version '.$versionNumber.': '.$info['original_filename']);

        return response()->json(['document' => $this->presentFor($request, $document)]);
    }

    public function show(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'view_documents');
        $document = $this->documents->findDocument($user, $document);
        $presented = $this->presentFor($request, $document);
        $presented['versions'] = $document->versions()->with('uploader')->get()
            ->map(fn ($version) => $this->documents->presentVersion($version))->values();
        $presented['audits'] = $document->audits()->with('user')->limit(100)->get()
            ->map(fn ($audit) => [
                'id' => (int) $audit->id,
                'action' => $audit->action,
                'user_name' => $audit->user?->name,
                'details' => $audit->details,
                'created_at' => $audit->created_at?->toIso8601String(),
            ])->values();
        $presented['shares'] = $document->shares()->with('creator')->get()
            ->map(fn ($share) => [
                'id' => (int) $share->id,
                'expires_at' => $share->expires_at?->toIso8601String(),
                'revoked_at' => $share->revoked_at?->toIso8601String(),
                'created_at' => $share->created_at?->toIso8601String(),
                'created_by_name' => $share->creator?->name,
            ])->values();

        return response()->json(['document' => $presented]);
    }

    public function update(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'edit_documents');
        $document = $this->documents->findDocument($user, $document);
        $this->validateMetadata($request);

        if ($request->filled('title')) {
            $document->title = trim((string) $request->input('title'));
        }
        if ($request->filled('category')) {
            $document->category = $request->input('category');
        }
        if ($request->has('tags')) {
            $document->tags = $this->documents->parseTags($request->input('tags'));
        }
        if ($request->has('financial_year')) {
            $document->financial_year = trim((string) $request->input('financial_year', '')) ?: null;
        }
        if ($request->has('notes')) {
            $document->notes = trim((string) $request->input('notes', '')) ?: null;
        }
        if ($request->has('expiry_date')) {
            $document->expiry_date = $request->input('expiry_date') ?: null;
        }
        $document->save();
        $this->documents->audit($document, $user, 'edited');

        return response()->json(['document' => $this->presentFor($request, $document)]);
    }

    public function toggle(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'view_documents');
        $document = $this->documents->findDocument($user, $document);
        $request->validate([
            'field' => ['required', Rule::in(['pinned', 'favourite'])],
            'value' => ['nullable', 'boolean'],
        ]);
        $field = $request->input('field');
        $flag = CompanyDocumentUserFlag::firstOrNew([
            'company_document_id' => $document->id,
            'user_id' => $user->id,
        ]);
        $flag->{$field} = $request->has('value') && $request->input('value') !== null
            ? $request->boolean('value')
            : ! (bool) $flag->{$field};
        $flag->save();

        return response()->json([
            'document' => $this->documents->present($this->documents->reload($document), $flag),
        ]);
    }

    public function destroy(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'delete_documents');
        $document = $this->documents->findDocument($user, $document);
        if (! $document->trashed()) {
            $document->delete();
            $this->documents->audit($document, $user, 'deleted');
        }

        return response()->json(['document' => $this->presentFor($request, $document)]);
    }

    public function restore(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'delete_documents');
        $document = $this->documents->findDocument($user, $document);
        if ($document->trashed()) {
            $document->restore();
            $this->documents->audit($document, $user, 'restored');
        }

        return response()->json(['document' => $this->presentFor($request, $document)]);
    }

    public function permanentDelete(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'delete_documents');
        $document = $this->documents->findDocument($user, $document);
        abort_unless($document->trashed(), 422, 'Only a document in trash can be deleted permanently.');
        $paths = [];
        foreach ($document->versions as $version) {
            $paths[] = $version->stored_path;
            $paths[] = $version->thumbnail_path;
        }
        $id = (int) $document->id;
        // The audit row keeps the title snapshot; its document link is
        // nulled by the foreign key when the document row goes away.
        $this->documents->audit($document, $user, 'permanent_deleted');
        $document->forceDelete();
        Storage::disk('local')->delete(array_filter($paths));

        return response()->json(['message' => 'Document deleted permanently.', 'id' => $id]);
    }

    public function file(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'view_documents');
        $document = $this->documents->findDocument($user, $document);
        $version = $this->documents->resolveVersion($document, $request->input('version_id'));
        $download = $request->boolean('download');
        $response = $this->documents->fileResponse($version, $download);
        $this->documents->audit($document, $user, $download ? 'downloaded' : 'viewed', 'Version '.$version->version_number);
        $this->markViewed($request, $document);

        return $response;
    }

    public function thumbnail(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'view_documents');
        $document = $this->documents->findDocument($user, $document);
        $version = $this->documents->resolveVersion($document, $request->input('version_id'));
        abort_unless(
            $version->thumbnail_path && Storage::disk('local')->exists($version->thumbnail_path),
            404,
            'This document has no thumbnail.'
        );

        return response(Storage::disk('local')->get($version->thumbnail_path), 200, [
            'Content-Type' => $version->thumbnail_mime ?: 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function text(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'view_documents');
        $document = $this->documents->findDocument($user, $document);
        $version = $this->documents->resolveVersion($document, $request->input('version_id'));

        return response()->json([
            'pages' => $version->pages()->get()
                ->map(fn ($page) => ['page_number' => (int) $page->page_number, 'text' => (string) $page->text])
                ->values(),
            'processing_status' => $version->processing_status,
            'processing_error' => $version->processing_error,
        ]);
    }

    public function pages(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->requireUploadOrEdit($request);
        $document = $this->documents->findDocument($user, $document);
        $version = $this->documents->resolveVersion($document, $request->input('version_id'));
        $pages = $this->documents->parsePages($request->input('pages_json'));
        if ($pages === []) {
            $pages = $this->documents->parsePages($request->input('pages'));
        }
        $status = $this->documents->normalizeProcessingStatus($request->input('processing_status'))
            ?? ($pages === [] ? 'failed' : 'completed');
        $error = trim((string) $request->input('processing_error', '')) ?: null;
        $this->documents->replacePages($version, $pages, $status, $status === 'completed' ? null : $error);
        $this->documents->audit($document, $user, 'edited', 'Text pages updated from the browser.');

        return response()->json(['document' => $this->presentFor($request, $document)]);
    }

    public function retryProcessing(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->requireUploadOrEdit($request);
        $document = $this->documents->findDocument($user, $document);
        $version = $this->documents->resolveVersion($document, $request->input('version_id'));

        if (! $this->documents->isServerExtractable($version->extension)) {
            return response()->json([
                'status' => 'needs_browser',
                'processing_status' => $version->processing_status,
                'processing_error' => $version->processing_error,
                'message' => 'PDF and image text is extracted in the browser. Keep this tab open while it runs.',
                'document' => $this->presentFor($request, $document),
            ]);
        }

        $content = $this->documents->versionContent($version);
        abort_if($content === null, 404, 'The stored document file is missing.');
        $temp = tempnam(sys_get_temp_dir(), 'solar-doc-');
        $tempPath = $temp.'.'.$version->extension;
        rename($temp, $tempPath);
        try {
            file_put_contents($tempPath, $content);
            [$pages, $status, $error] = $this->documents->extractText($tempPath, $version->extension);
        } finally {
            @unlink($tempPath);
        }
        $this->documents->replacePages($version, $pages, $status, $error);
        $this->documents->audit($document, $user, 'edited', 'Server text extraction retried.');

        return response()->json([
            'status' => $status,
            'processing_status' => $status,
            'processing_error' => $error,
            'message' => $status === 'completed' ? 'Text extraction completed.' : ($error ?: 'Text extraction failed.'),
            'document' => $this->presentFor($request, $document),
        ]);
    }

    public function createShare(Request $request, int|string $document)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'share_documents');
        $document = $this->documents->findDocument($user, $document);
        abort_if($document->trashed(), 422, 'A document in trash cannot be shared.');
        $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:30']]);
        $days = (int) $request->input('days', 7);
        $token = Str::random(64);
        $share = CompanyDocumentShare::create([
            'company_document_id' => $document->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays($days),
            'created_by' => $user->id,
        ]);
        $this->documents->audit($document, $user, 'shared', 'Share link for '.$days.' days.');

        return response()->json([
            'url' => url('/api/shared-documents/'.$token),
            'expires_at' => $share->expires_at->toIso8601String(),
            'share_id' => (int) $share->id,
        ]);
    }

    public function revokeShare(Request $request, int|string $share)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'share_documents');
        $share = CompanyDocumentShare::findOrFail($share);
        $document = $this->documents->findDocument($user, $share->company_document_id);
        if (! $share->revoked_at) {
            $share->update(['revoked_at' => now()]);
            $this->documents->audit($document, $user, 'share_revoked');
        }

        return response()->json(['message' => 'Share link revoked.', 'share_id' => (int) $share->id]);
    }

    public function shared(Request $request, string $token)
    {
        if (strlen($token) < 20) {
            return response('This share link was not found.', 404);
        }
        $share = CompanyDocumentShare::where('token_hash', hash('sha256', $token))->first();
        if (! $share) {
            return response('This share link was not found.', 404);
        }
        $document = $share->document;
        if ($share->revoked_at || $share->expires_at->isPast() || ! $document || $document->trashed()) {
            return response('This share link has expired or was revoked.', 410);
        }
        $version = $document->currentVersion;
        abort_unless($version, 404, 'Document version not found.');
        $response = $this->documents->fileResponse($version, $request->boolean('download'));
        $this->documents->audit($document, null, 'shared_download', 'Version '.$version->version_number);

        return $response;
    }

    public function downloadZip(Request $request)
    {
        $user = $request->user();
        $this->documents->requirePermission($user, 'view_documents');
        if (! class_exists('ZipArchive')) {
            return response()->json(['message' => 'ZIP download is not available because the zip extension is missing on the server.'], 503);
        }
        $companyId = $this->documents->resolveCompanyId($user, $request->input('company_id'));
        [$documents] = $this->documents->listDocuments($user, $companyId, [
            'category' => $request->input('category'),
            'financial_year' => $request->input('financial_year'),
            'scope' => 'active',
        ]);
        if ($documents->isEmpty()) {
            return response()->json(['message' => 'No documents match this ZIP download.'], 404);
        }

        $temp = tempnam(sys_get_temp_dir(), 'solar-documents-');
        $zip = new \ZipArchive;
        if ($zip->open($temp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($temp);

            return response()->json(['message' => 'The ZIP file could not be created.'], 503);
        }
        $used = [];
        $added = [];
        foreach ($documents as $document) {
            $version = $document->currentVersion;
            $content = $version ? $this->documents->versionContent($version) : null;
            if ($content === null) {
                continue;
            }
            $base = $this->documents->safeZipName($document->title, 'document-'.$document->id);
            $folder = $this->documents->safeZipName($document->category, 'Other');
            $name = $folder.'/'.$base.'.'.$version->extension;
            if (isset($used[$name])) {
                $name = $folder.'/'.$base.' ('.$document->id.').'.$version->extension;
            }
            $used[$name] = true;
            $zip->addFromString($name, $content);
            $added[] = $document;
        }
        $zip->close();
        if ($added === []) {
            @unlink($temp);

            return response()->json(['message' => 'The stored files for these documents are missing.'], 404);
        }
        foreach ($added as $document) {
            $this->documents->audit($document, $user, 'zip_download');
        }

        $parts = ['documents'];
        if ($companyId) {
            $company = $this->documents->accessibleCompanies($user)->firstWhere('id', $companyId);
            if ($company) {
                $parts[] = $this->documents->safeZipName($company->name, 'company');
            }
        }
        if ($request->filled('financial_year')) {
            $parts[] = $this->documents->safeZipName((string) $request->input('financial_year'), 'year');
        }

        return response()->download($temp, implode('-', $parts).'.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }

    private function validateMetadata(Request $request): void
    {
        $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', Rule::in(CompanyDocumentService::CATEGORIES)],
            'tags' => ['nullable'],
            'financial_year' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'expiry_date' => ['nullable', 'date'],
        ]);
    }

    private function requireUploadOrEdit(Request $request): void
    {
        $user = $request->user();
        abort_unless(
            $user->hasPermission('upload_documents') || $user->hasPermission('edit_documents'),
            403,
            'You do not have permission for this document action.'
        );
    }

    private function presentFor(Request $request, CompanyDocument $document): array
    {
        $flags = $this->documents->flagsFor($request->user(), [$document->id]);

        return $this->documents->present($this->documents->reload($document), $flags[(int) $document->id] ?? null);
    }

    private function markViewed(Request $request, CompanyDocument $document): void
    {
        CompanyDocumentUserFlag::updateOrCreate(
            ['company_document_id' => $document->id, 'user_id' => $request->user()->id],
            ['last_viewed_at' => now()]
        );
        $document->timestamps = false;
        $document->last_viewed_at = now();
        $document->save();
        $document->timestamps = true;
    }
}
