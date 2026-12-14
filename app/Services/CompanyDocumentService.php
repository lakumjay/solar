<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentAudit;
use App\Models\CompanyDocumentUserFlag;
use App\Models\CompanyDocumentVersion;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Company document management.
 *
 * Access is strict: a super admin may use any active company, every other
 * user may use only their own company_id, and a user without a company_id
 * gets no document access at all. This deliberately does not reuse the
 * looser employee logic in SolarAccessService::requireCompany.
 *
 * Files live on the private local disk under company-documents/{company}/
 * with random names and are only ever served through permission checked
 * controller actions (or a hashed, expiring share token). Search looks at
 * the current version pages only, so an old version never produces a
 * confusing hit for text that was replaced.
 */
class CompanyDocumentService
{
    public const CATEGORIES = ['GST', 'PAN', 'Bank', 'PGVCL', 'Agreement', 'Bill', 'Insurance', 'Land', 'Other'];

    public const REQUIRED_CATEGORIES = ['GST', 'PAN', 'Bank', 'PGVCL', 'Agreement', 'Insurance', 'Land'];

    public const ALLOWED_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'zip'];

    public const MIME_TYPES = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv' => 'text/csv',
        'txt' => 'text/plain',
        'zip' => 'application/zip',
    ];

    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    private const SERVER_EXTRACTABLE = ['txt', 'csv', 'doc', 'docx', 'xls', 'xlsx', 'zip'];

    private const GZIP_EXTENSIONS = ['txt', 'csv', 'doc', 'xls'];

    private const COMPRESSION_STATUSES = ['compressed', 'already_compressed', 'original_kept', 'failed'];

    private const MAX_FILE_CAP_BYTES = 50 * 1024 * 1024;

    public function accessibleCompanies(User $user): Collection
    {
        if ($user->role === 'super_admin') {
            return Company::where('active', true)->orderBy('name')->orderBy('id')->get();
        }

        if (! $user->company_id) {
            return collect();
        }

        return Company::whereKey($user->company_id)->where('active', true)->get();
    }

    public function accessibleCompanyIds(User $user): array
    {
        return $this->accessibleCompanies($user)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function requirePermission(User $user, string $permission): void
    {
        abort_unless($user->hasPermission($permission), 403, 'You do not have permission for this document action.');
    }

    public function permissionsFor(User $user): array
    {
        return [
            'view' => $user->hasPermission('view_documents'),
            'upload' => $user->hasPermission('upload_documents'),
            'edit' => $user->hasPermission('edit_documents'),
            'delete' => $user->hasPermission('delete_documents'),
            'share' => $user->hasPermission('share_documents'),
        ];
    }

    /**
     * Resolve a requested company_id against the strict scope.
     * Returns null for "all accessible" when the company is not required.
     */
    public function resolveCompanyId(User $user, mixed $input, bool $required = false): ?int
    {
        $accessible = $this->accessibleCompanyIds($user);

        if ($input === null || $input === '' || $input === 'all') {
            if ($required) {
                // A single company user never has to spell it out.
                if (count($accessible) === 1) {
                    return $accessible[0];
                }
                abort(422, 'Company is required.');
            }

            return count($accessible) === 1 ? $accessible[0] : null;
        }

        $companyId = (int) $input;
        abort_unless(in_array($companyId, $accessible, true), 403, 'This company is outside your document access.');

        return $companyId;
    }

    public function findDocument(User $user, int|string $id): CompanyDocument
    {
        $document = CompanyDocument::withTrashed()->with(['company', 'currentVersion.uploader'])->findOrFail($id);
        abort_unless(
            in_array((int) $document->company_id, $this->accessibleCompanyIds($user), true),
            403,
            'This document belongs to another company.'
        );

        return $document;
    }

    public function maxFileBytes(): int
    {
        $candidates = [self::MAX_FILE_CAP_BYTES];
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $bytes = $this->iniBytes($key);
            if ($bytes !== null && $bytes > 0) {
                $candidates[] = $bytes;
            }
        }

        return min($candidates);
    }

    private function iniBytes(string $key): ?int
    {
        $value = ini_get($key);
        if ($value === false || trim((string) $value) === '') {
            return null;
        }
        $value = trim((string) $value);
        $number = (float) $value;
        if ($number <= 0) {
            return null; // 0 or -1 means no PHP limit for post_max_size.
        }
        $unit = strtolower(substr($value, -1));
        $multiplier = match ($unit) {
            'g' => 1024 * 1024 * 1024,
            'm' => 1024 * 1024,
            'k' => 1024,
            default => 1,
        };

        return (int) round($number * $multiplier);
    }

    public function limits(): array
    {
        $bytes = $this->maxFileBytes();

        return [
            'max_file_bytes' => $bytes,
            'max_file_mb' => round($bytes / 1048576, 2),
            'allowed_extensions' => self::ALLOWED_EXTENSIONS,
        ];
    }

    public function storageSummary(User $user, bool $includeData = true): array
    {
        $companies = $this->accessibleCompanies($user);
        $byCompany = [];
        $total = 0;
        $trash = 0;

        foreach ($companies as $company) {
            $byCompany[(int) $company->id] = [
                'company_id' => (int) $company->id,
                'company_name' => $company->name,
                'bytes' => 0,
                'documents' => 0,
            ];
        }

        if ($includeData && $companies->isNotEmpty()) {
            $documents = CompanyDocument::withTrashed()
                ->whereIn('company_id', $companies->pluck('id')->all())
                ->with('versions')
                ->get();
            foreach ($documents as $document) {
                // Every stored byte counts: current and old versions,
                // thumbnails, and trash (trash is also reported alone).
                $bytes = 0;
                foreach ($document->versions as $version) {
                    $bytes += (int) $version->stored_size + (int) $version->thumbnail_size;
                }
                $total += $bytes;
                if ($document->trashed()) {
                    $trash += $bytes;
                }
                if (isset($byCompany[(int) $document->company_id])) {
                    $byCompany[(int) $document->company_id]['bytes'] += $bytes;
                    $byCompany[(int) $document->company_id]['documents']++;
                }
            }
        }

        $root = Storage::disk('local')->path('');
        if (! is_dir($root)) {
            $root = storage_path('app');
        }
        $free = is_dir($root) ? @disk_free_space($root) : false;
        $space = is_dir($root) ? @disk_total_space($root) : false;

        return [
            'total_bytes' => $total,
            'trash_bytes' => $trash,
            'free_bytes' => $free === false ? null : (int) $free,
            'total_space_bytes' => $space === false ? null : (int) $space,
            'by_company' => array_values($byCompany),
        ];
    }

    public function audit(CompanyDocument $document, ?User $user, string $action, ?string $details = null): void
    {
        CompanyDocumentAudit::create([
            'company_document_id' => $document->id,
            'company_id' => $document->company_id,
            'user_id' => $user?->id,
            'document_title' => $document->title,
            'action' => $action,
            'details' => $details,
        ]);
    }

    public function parseTags(mixed $input): array
    {
        if ($input === null || $input === '') {
            return [];
        }
        if (is_string($input)) {
            $decoded = json_decode($input, true);
            $input = is_array($decoded) ? $decoded : explode(',', $input);
        }
        if (! is_array($input)) {
            return [];
        }
        $tags = [];
        foreach ($input as $tag) {
            $tag = trim((string) $tag);
            if ($tag !== '' && ! in_array($tag, $tags, true)) {
                $tags[] = mb_substr($tag, 0, 60);
            }
        }

        return array_slice($tags, 0, 30);
    }

    public function parsePages(mixed $input): array
    {
        if (is_string($input) && trim($input) !== '') {
            $decoded = json_decode($input, true);
            $input = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($input)) {
            return [];
        }
        $pages = [];
        foreach ($input as $item) {
            if (! is_array($item)) {
                continue;
            }
            $number = (int) ($item['page_number'] ?? 0);
            if ($number < 1 || $number > 5000) {
                continue;
            }
            $pages[$number] = [
                'page_number' => $number,
                'text' => mb_substr((string) ($item['text'] ?? ''), 0, 200000),
            ];
        }
        ksort($pages);

        return array_slice(array_values($pages), 0, 2000);
    }

    public function flagsFor(User $user, iterable $documentIds): array
    {
        $ids = collect($documentIds)->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        return CompanyDocumentUserFlag::where('user_id', $user->id)
            ->whereIn('company_document_id', $ids)
            ->get()
            ->keyBy(fn ($flag) => (int) $flag->company_document_id)
            ->all();
    }

    public function reload(CompanyDocument $document): CompanyDocument
    {
        return CompanyDocument::withTrashed()
            ->with(['company', 'currentVersion.uploader'])
            ->findOrFail($document->id);
    }

    public function present(CompanyDocument $document, ?CompanyDocumentUserFlag $flag = null, ?array $match = null): array
    {
        return [
            'id' => (int) $document->id,
            'company_id' => (int) $document->company_id,
            'company_name' => $document->company?->name,
            'title' => $document->title,
            'category' => $document->category,
            'tags' => array_values($document->tags ?? []),
            'financial_year' => $document->financial_year,
            'notes' => $document->notes,
            'expiry_date' => $document->expiry_date?->format('Y-m-d'),
            'pinned' => (bool) ($flag?->pinned ?? false),
            'favourite' => (bool) ($flag?->favourite ?? false),
            'deleted_at' => $document->deleted_at?->toIso8601String(),
            'created_at' => $document->created_at?->toIso8601String(),
            'updated_at' => $document->updated_at?->toIso8601String(),
            'match' => $match,
            'current_version' => $this->presentVersion($document->currentVersion),
        ];
    }

    public function presentVersion(?CompanyDocumentVersion $version): ?array
    {
        if (! $version) {
            return null;
        }
        $original = (int) $version->original_size;
        $stored = (int) $version->stored_size;

        return [
            'id' => (int) $version->id,
            'version_number' => (int) $version->version_number,
            'original_filename' => $version->original_filename,
            'extension' => $version->extension,
            'mime_type' => $version->mime_type,
            'original_size' => $original,
            'stored_size' => $stored,
            'saving_percent' => $original > 0 ? max(0.0, round((1 - $stored / $original) * 100, 1)) : 0.0,
            'compression_status' => $version->compression_status,
            'compression_note' => $version->compression_note,
            'processing_status' => $version->processing_status,
            'processing_error' => $version->processing_error,
            'page_count' => (int) $version->page_count,
            'has_thumbnail' => (bool) $version->thumbnail_path,
            'created_at' => $version->created_at?->toIso8601String(),
            'uploader_name' => $version->uploader?->name,
        ];
    }

    /**
     * List documents for the index and suggestions endpoints.
     * Filters: q, category, financial_year, type, scope.
     * Returns [documents, matches by document id, flags by document id].
     */
    public function listDocuments(User $user, ?int $companyId, array $filters = []): array
    {
        $requestedScope = $filters['scope'] ?? 'active';
        $scope = in_array($requestedScope, ['active', 'trash', 'recent', 'favourites', 'pinned'], true)
            ? $requestedScope
            : 'active';
        $q = trim((string) ($filters['q'] ?? ''));

        $query = $scope === 'trash' ? CompanyDocument::onlyTrashed() : CompanyDocument::query();
        $query->whereIn('company_id', $companyId ? [$companyId] : $this->accessibleCompanyIds($user));
        if (! empty($filters['category']) && $filters['category'] !== 'all') {
            $query->where('category', $filters['category']);
        }
        if (! empty($filters['financial_year']) && $filters['financial_year'] !== 'all') {
            $query->where('financial_year', $filters['financial_year']);
        }
        $with = ['company', 'currentVersion.uploader'];
        if ($q !== '') {
            $with[] = 'currentVersion.pages';
        }
        $documents = $query->with($with)->get();

        $extensions = $this->typeExtensions($filters['type'] ?? null);
        if ($extensions !== null) {
            $documents = $documents->filter(
                fn ($document) => in_array($document->currentVersion?->extension, $extensions, true)
            )->values();
        }

        $flags = $this->flagsFor($user, $documents->pluck('id')->all());
        if ($scope === 'pinned') {
            $documents = $documents->filter(fn ($d) => (bool) ($flags[(int) $d->id]?->pinned ?? false))->values();
        }
        if ($scope === 'favourites') {
            $documents = $documents->filter(fn ($d) => (bool) ($flags[(int) $d->id]?->favourite ?? false))->values();
        }

        $matches = [];
        if ($q !== '') {
            [$documents, $matches] = $this->searchDocuments($documents, $q);
        }

        $documents = $documents->sort(function ($a, $b) use ($scope, $flags) {
            if ($scope === 'trash') {
                return ($b->deleted_at?->timestamp ?? 0) <=> ($a->deleted_at?->timestamp ?? 0)
                    ?: $b->id <=> $a->id;
            }
            if ($scope === 'recent') {
                $seenA = $flags[(int) $a->id]?->last_viewed_at?->timestamp ?? 0;
                $seenB = $flags[(int) $b->id]?->last_viewed_at?->timestamp ?? 0;

                return $seenB <=> $seenA
                    ?: ($b->updated_at?->timestamp ?? 0) <=> ($a->updated_at?->timestamp ?? 0)
                    ?: $b->id <=> $a->id;
            }
            $pinnedA = (bool) ($flags[(int) $a->id]?->pinned ?? false);
            $pinnedB = (bool) ($flags[(int) $b->id]?->pinned ?? false);

            return $pinnedB <=> $pinnedA
                ?: ($b->updated_at?->timestamp ?? 0) <=> ($a->updated_at?->timestamp ?? 0)
                ?: $b->id <=> $a->id;
        })->values();

        return [$documents, $matches, $flags];
    }

    private function typeExtensions(mixed $type): ?array
    {
        $type = strtolower(trim((string) ($type ?? '')));
        if ($type === '' || $type === 'all') {
            return null;
        }
        if (in_array($type, self::ALLOWED_EXTENSIONS, true)) {
            return $type === 'jpg' || $type === 'jpeg' ? ['jpg', 'jpeg'] : [$type];
        }

        return match ($type) {
            'image', 'images', 'photo', 'photos' => self::IMAGE_EXTENSIONS,
            'document', 'documents', 'doc_file' => ['pdf', 'doc', 'docx', 'txt'],
            'spreadsheet', 'spreadsheets', 'excel', 'sheet' => ['xls', 'xlsx', 'csv'],
            'archive', 'archives' => ['zip'],
            default => [$type],
        };
    }

    private function metadataText(CompanyDocument $document): string
    {
        return implode(' ', array_filter([
            $document->title,
            $document->currentVersion?->original_filename,
            $document->company?->name,
            $document->category,
            implode(' ', $document->tags ?? []),
            $document->notes,
            $document->financial_year,
        ]));
    }

    private function searchDocuments(Collection $documents, string $q): array
    {
        $terms = array_values(array_filter(preg_split('/\s+/', $q) ?: []));
        $found = collect();
        $matches = [];

        foreach ($documents as $document) {
            $metadata = $this->metadataText($document);
            $pages = $document->currentVersion?->pages ?? collect();
            $combined = $metadata.' '.$pages->pluck('text')->implode(' ');
            $phraseHit = mb_stripos($combined, $q) !== false;
            $termsHit = $terms !== [] && collect($terms)->every(fn ($term) => mb_stripos($combined, $term) !== false);
            if (! $phraseHit && ! $termsHit) {
                continue;
            }
            $found->push($document);
            $matches[(int) $document->id] = $this->pageMatch($pages, $phraseHit ? [$q, ...$terms] : $terms);
        }

        if ($found->isNotEmpty()) {
            return [$found, $matches];
        }

        // No exact hit: one fuzzy pass so a small typing mistake still
        // finds the document. Metadata words first, then page words.
        foreach ($documents as $document) {
            $match = $this->fuzzyMatch($document, $terms);
            if ($match !== false) {
                $found->push($document);
                $matches[(int) $document->id] = $match;
            }
        }

        return [$found, $matches];
    }

    private function pageMatch(Collection $pages, array $needles): ?array
    {
        foreach ($needles as $needle) {
            if ($needle === '') {
                continue;
            }
            foreach ($pages as $page) {
                if (mb_stripos((string) $page->text, $needle) !== false) {
                    return [
                        'page_number' => (int) $page->page_number,
                        'snippet' => $this->makeSnippet((string) $page->text, $needle),
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Returns false for no fuzzy hit, a page match array, or null when
     * only the metadata matched.
     */
    private function fuzzyMatch(CompanyDocument $document, array $terms): array|null|false
    {
        $terms = array_values(array_filter(array_map(fn ($t) => strtolower($t), $terms), fn ($t) => strlen($t) >= 3));
        if ($terms === []) {
            return false;
        }
        $metadataWords = $this->words($this->metadataText($document));
        $pages = $document->currentVersion?->pages ?? collect();
        $pageWords = [];
        foreach ($pages as $page) {
            foreach ($this->words((string) $page->text) as $word) {
                $pageWords[$word] ??= $page;
                if (count($pageWords) >= 4000) {
                    break 2;
                }
            }
        }

        $pageMatch = null;
        foreach ($terms as $term) {
            $limit = strlen($term) <= 4 ? 1 : (strlen($term) <= 7 ? 2 : 3);
            $hit = false;
            foreach ($metadataWords as $word) {
                if (abs(strlen($word) - strlen($term)) <= $limit && levenshtein($term, $word) <= $limit) {
                    $hit = true;
                    break;
                }
            }
            if (! $hit) {
                foreach ($pageWords as $word => $page) {
                    if (abs(strlen($word) - strlen($term)) <= $limit && levenshtein($term, (string) $word) <= $limit) {
                        $hit = true;
                        $pageMatch ??= [
                            'page_number' => (int) $page->page_number,
                            'snippet' => $this->makeSnippet((string) $page->text, (string) $word),
                        ];
                        break;
                    }
                }
            }
            if (! $hit) {
                return false;
            }
        }

        return $pageMatch;
    }

    private function words(string $text): array
    {
        $words = preg_split('/[^A-Za-z0-9]+/', strtolower($text)) ?: [];

        return array_values(array_unique(array_filter($words, fn ($w) => strlen($w) >= 3 && strlen($w) <= 60)));
    }

    public function makeSnippet(string $text, string $needle): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        $position = mb_stripos($text, $needle);
        if ($position === false) {
            return mb_substr($text, 0, 180);
        }
        $start = max(0, $position - 80);
        $snippet = mb_substr($text, $start, mb_strlen($needle) + 160);

        return ($start > 0 ? '... ' : '').$snippet
            .($start + mb_strlen($snippet) < mb_strlen($text) ? ' ...' : '');
    }

    public function checklist(User $user, ?int $companyId): array
    {
        $counts = CompanyDocument::query()
            ->whereIn('company_id', $companyId ? [$companyId] : $this->accessibleCompanyIds($user))
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        return array_map(fn ($category) => [
            'category' => $category,
            'present' => (int) ($counts[$category] ?? 0) > 0,
            'count' => (int) ($counts[$category] ?? 0),
        ], self::REQUIRED_CATEGORIES);
    }

    public function reminders(User $user, ?int $companyId): Collection
    {
        return CompanyDocument::query()
            ->whereIn('company_id', $companyId ? [$companyId] : $this->accessibleCompanyIds($user))
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', now()->addDays(30)->toDateString())
            ->with(['company', 'currentVersion.uploader'])
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Validate the uploaded file before anything is written.
     * Extension allow list, size limit, executable and script blocking,
     * and magic byte checks for PDF, images and zip family files. Legacy
     * doc and xls stay lenient because real exports are often OLE, XML or
     * HTML in disguise; they are still stored private and served nosniff
     * with a canonical mime type.
     */
    public function inspectUpload(Request $request): array
    {
        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            throw ValidationException::withMessages(['file' => 'Please choose a valid file to upload.']);
        }
        $path = $file->getRealPath();
        $size = (int) ($file->getSize() ?: ($path ? filesize($path) : 0));
        if (! $path || $size <= 0) {
            throw ValidationException::withMessages(['file' => 'The uploaded file is empty.']);
        }
        if ($size > $this->maxFileBytes()) {
            throw ValidationException::withMessages([
                'file' => 'This file is larger than the '.round($this->maxFileBytes() / 1048576, 2).' MB upload limit.',
            ]);
        }

        $filename = mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 220);
        $extension = strtolower($file->getClientOriginalExtension() ?: pathinfo($filename, PATHINFO_EXTENSION));
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                'file' => 'This file type is not allowed. Allowed types: '.implode(', ', self::ALLOWED_EXTENSIONS).'.',
            ]);
        }

        $head = (string) file_get_contents($path, false, null, 0, 8192);
        $this->validateFileContent($extension, $head, $path, (string) $file->getMimeType());

        $clientHash = strtolower(trim((string) $request->input('original_sha256', '')));
        $hash = preg_match('/^[a-f0-9]{64}$/', $clientHash) ? $clientHash : hash_file('sha256', $path);
        $clientSize = (int) $request->input('original_size', 0);

        return [
            'file' => $file,
            'path' => $path,
            'extension' => $extension,
            'mime_type' => self::MIME_TYPES[$extension],
            'original_filename' => $filename !== '' ? $filename : 'document.'.$extension,
            'uploaded_size' => $size,
            'original_size' => $clientSize >= $size && $clientSize <= 2147483648 ? $clientSize : $size,
            'original_sha256' => $hash ?: null,
        ];
    }

    private function validateFileContent(string $extension, string $head, string $path, string $detectedMime): void
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['file' => $message]);

        foreach (['x-dosexec', 'x-executable', 'x-mach-binary', 'x-shellscript', 'x-php', 'x-msdownload'] as $dangerous) {
            if (str_contains(strtolower($detectedMime), $dangerous)) {
                $fail('Executable and script files are not allowed.');
            }
        }
        if (str_starts_with($head, 'MZ') || str_starts_with($head, "\x7FELF") || str_starts_with($head, '#!')
            || str_starts_with(ltrim($head), '<?php')) {
            $fail('Executable and script files are not allowed.');
        }

        $zipMagic = str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06") || str_starts_with($head, "PK\x07\x08");
        $ok = match ($extension) {
            'pdf' => str_contains(substr($head, 0, 1024), '%PDF-'),
            'jpg', 'jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'png' => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
            'gif' => str_starts_with($head, 'GIF8'),
            'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            'docx', 'xlsx', 'zip' => $zipMagic,
            'txt', 'csv' => ! str_contains($head, "\0")
                || str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF"),
            default => true, // doc and xls, see inspectUpload note.
        };
        if (! $ok) {
            $fail('The file content does not match its .'.$extension.' extension.');
        }

        if (in_array($extension, ['docx', 'xlsx', 'zip'], true) && class_exists('ZipArchive')) {
            $zip = new \ZipArchive;
            if ($zip->open($path) !== true) {
                $fail('This archive file is damaged and cannot be opened.');
            }
            $expected = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml'][$extension] ?? null;
            $mismatch = $expected !== null && $zip->locateName($expected) === false;
            $zip->close();
            if ($mismatch) {
                $fail('The file content does not match its .'.$extension.' extension.');
            }
        }
    }

    public function normalizeProcessingStatus(mixed $status): ?string
    {
        $status = strtolower(trim((string) ($status ?? '')));

        return match ($status) {
            'completed', 'complete', 'done', 'success', 'ready', 'ok' => 'completed',
            'failed', 'error' => 'failed',
            'pending', 'processing', 'needs_browser' => $status,
            default => null,
        };
    }

    /**
     * Store one uploaded version: text pages, compression, thumbnail and
     * the database row. Only one stored copy is kept, the smaller valid
     * one. Text files and legacy office files are gzipped on the server
     * when that is smaller; PDF, docx, xlsx, zip and images are stored as
     * uploaded because the browser already compressed what it safely can
     * and those formats are compressed inside.
     */
    public function createVersion(CompanyDocument $document, array $info, Request $request, User $user, int $versionNumber): CompanyDocumentVersion
    {
        $extension = $info['extension'];
        $pages = $this->parsePages($request->input('pages_json'));
        if ($pages === []) {
            $pages = $this->parsePages($request->input('pages'));
        }
        $clientStatus = $this->normalizeProcessingStatus($request->input('processing_status'));
        $clientError = trim((string) $request->input('processing_error', '')) ?: null;

        if ($pages !== []) {
            $status = $clientStatus ?? 'completed';
            $error = $status === 'completed' ? null : $clientError;
        } elseif (in_array($extension, self::SERVER_EXTRACTABLE, true)) {
            [$pages, $status, $error] = $this->extractText($info['path'], $extension);
        } elseif ($clientStatus === 'completed') {
            [$status, $error] = ['completed', null];
        } else {
            $status = $clientStatus === 'pending' ? 'pending' : 'failed';
            $error = $clientError ?: 'Text could not be extracted in the browser. The file is saved; open the document and retry text extraction.';
        }

        $encoding = 'none';
        $gzipContent = null;
        if (in_array($extension, self::GZIP_EXTENSIONS, true) && function_exists('gzencode')) {
            $content = (string) file_get_contents($info['path']);
            $gzipped = gzencode($content, 9);
            if ($gzipped !== false && strlen($gzipped) < $info['uploaded_size']) {
                $encoding = 'gzip';
                $gzipContent = $gzipped;
            }
        }

        $directory = 'company-documents/'.(int) $document->company_id;
        $storedName = Str::uuid().'.'.$extension.($encoding === 'gzip' ? '.gz' : '');
        $storedPath = $directory.'/'.$storedName;
        $stored = $gzipContent !== null
            ? Storage::disk('local')->put($storedPath, $gzipContent)
            : Storage::disk('local')->putFileAs($directory, $info['file'], $storedName);
        if ($stored === false) {
            throw new \RuntimeException('The document file could not be stored.');
        }
        $storedSize = $gzipContent !== null ? strlen($gzipContent) : $info['uploaded_size'];

        [$thumbnailPath, $thumbnailSize, $thumbnailMime] = $this->storeThumbnail($document, $request);

        $clientCompression = strtolower(trim((string) $request->input('client_compression_status', '')));
        $clientNote = trim((string) $request->input('client_compression_note', '')) ?: null;
        if ($encoding === 'gzip') {
            [$compressionStatus, $compressionNote] = ['compressed', 'Compressed on the server with gzip. Download always gives the original file.'];
        } elseif (in_array($clientCompression, self::COMPRESSION_STATUSES, true)) {
            [$compressionStatus, $compressionNote] = [$clientCompression, $clientNote];
        } elseif (in_array($extension, ['docx', 'xlsx', 'zip', ...self::IMAGE_EXTENSIONS], true)) {
            [$compressionStatus, $compressionNote] = ['already_compressed', 'This file type is already compressed, so it was stored as uploaded.'];
        } else {
            [$compressionStatus, $compressionNote] = ['original_kept', 'Compression did not make this file smaller, so the original was kept.'];
        }

        $pageCount = $pages === [] ? 0 : max(array_column($pages, 'page_number'));
        $clientPageCount = (int) $request->input('page_count', 0);
        if ($clientPageCount > $pageCount && $clientPageCount <= 5000) {
            $pageCount = $clientPageCount;
        }

        try {
            $version = CompanyDocumentVersion::create([
                'company_document_id' => $document->id,
                'version_number' => $versionNumber,
                'original_filename' => $info['original_filename'],
                'extension' => $extension,
                'mime_type' => $info['mime_type'],
                'stored_path' => $storedPath,
                'storage_encoding' => $encoding,
                'original_size' => $info['original_size'],
                'stored_size' => $storedSize,
                'original_sha256' => $info['original_sha256'],
                'compression_status' => $compressionStatus,
                'compression_note' => $compressionNote,
                'processing_status' => $status,
                'processing_error' => $error ? mb_substr($error, 0, 1000) : null,
                'page_count' => $pageCount,
                'thumbnail_path' => $thumbnailPath,
                'thumbnail_size' => $thumbnailSize,
                'thumbnail_mime' => $thumbnailMime,
                'uploaded_by' => $user->id,
            ]);
            $this->insertPages($version, $pages);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete(array_filter([$storedPath, $thumbnailPath]));
            throw $e;
        }

        return $version;
    }

    private function storeThumbnail(CompanyDocument $document, Request $request): array
    {
        $thumbnail = $request->file('thumbnail');
        if (! $thumbnail instanceof UploadedFile || ! $thumbnail->isValid() || ! $thumbnail->getRealPath()) {
            return [null, 0, null];
        }
        $extension = strtolower($thumbnail->getClientOriginalExtension());
        $size = (int) $thumbnail->getSize();
        if (! in_array($extension, self::IMAGE_EXTENSIONS, true) || $size <= 0 || $size > 5 * 1024 * 1024) {
            return [null, 0, null]; // A bad thumbnail never blocks the document.
        }
        try {
            $head = (string) file_get_contents($thumbnail->getRealPath(), false, null, 0, 8192);
            $this->validateFileContent($extension, $head, $thumbnail->getRealPath(), (string) $thumbnail->getMimeType());
        } catch (ValidationException) {
            return [null, 0, null];
        }
        $directory = 'company-documents/'.(int) $document->company_id.'/thumbnails';
        $name = Str::uuid().'.'.$extension;
        if (Storage::disk('local')->putFileAs($directory, $thumbnail, $name) === false) {
            return [null, 0, null];
        }

        return [$directory.'/'.$name, $size, self::MIME_TYPES[$extension]];
    }

    private function insertPages(CompanyDocumentVersion $version, array $pages): void
    {
        foreach ($pages as $page) {
            $version->pages()->create($page);
        }
    }

    public function replacePages(CompanyDocumentVersion $version, array $pages, string $status, ?string $error): void
    {
        $version->pages()->delete();
        $this->insertPages($version, $pages);
        $version->update([
            'processing_status' => $status,
            'processing_error' => $error ? mb_substr($error, 0, 1000) : null,
            'page_count' => $pages === [] ? (int) $version->page_count : max(array_column($pages, 'page_number')),
        ]);
    }

    public function isServerExtractable(string $extension): bool
    {
        return in_array($extension, self::SERVER_EXTRACTABLE, true);
    }

    /**
     * Server text extraction. Returns [pages, status, error].
     * PDF and image text comes from the browser, never from here.
     */
    public function extractText(string $path, string $extension): array
    {
        try {
            $pages = match ($extension) {
                'txt', 'csv' => $this->textPages($this->decodeText((string) file_get_contents($path))),
                'docx' => $this->docxPages($path),
                'xlsx', 'xls' => $this->spreadsheetPages($path, $extension),
                'zip' => $this->zipPages($path),
                'doc' => $this->legacyDocPages($path),
                default => null,
            };
        } catch (\Throwable $e) {
            return [[], 'failed', 'Server text extraction failed: '.mb_substr($e->getMessage(), 0, 300)];
        }

        if ($pages === null) {
            return [[], 'failed', 'Text for this file type is extracted in the browser, not on the server.'];
        }
        if (isset($pages['error'])) {
            return [[], 'failed', $pages['error']];
        }

        return [$pages, 'completed', null];
    }

    private function textPages(string $text): array
    {
        return trim($text) === '' ? [] : [['page_number' => 1, 'text' => mb_substr($text, 0, 200000)]];
    }

    private function decodeText(string $content): string
    {
        if (str_starts_with($content, "\xFF\xFE")) {
            return (string) mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($content, "\xFE\xFF")) {
            return (string) mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE');
        }
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        return mb_check_encoding($content, 'UTF-8')
            ? $content
            : (string) mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    private function docxPages(string $path): array
    {
        if (! class_exists('ZipArchive')) {
            return ['error' => 'The zip extension is not available on the server, so DOCX text could not be read.'];
        }
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return ['error' => 'This DOCX file could not be opened.'];
        }
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        if ($xml === '') {
            return ['error' => 'This DOCX file has no readable document text.'];
        }
        $xml = str_replace(['</w:p>', '</w:tr>'], "\n", $xml);
        $xml = preg_replace('/<w:tab[^>]*\/>/', ' ', $xml) ?? $xml;
        $xml = preg_replace('/<\/w:tc>/', ' | ', $xml) ?? $xml;
        $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');

        return $this->textPages(trim((string) preg_replace("/\n{3,}/", "\n\n", $text)));
    }

    private function spreadsheetPages(string $path, string $extension): array
    {
        if (! class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
            return ['error' => 'The spreadsheet reader is not available on the server.'];
        }
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader($extension === 'xlsx' ? 'Xlsx' : 'Xls');
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(true);
        }
        $book = $reader->load($path);
        $pages = [];
        foreach ($book->getWorksheetIterator() as $sheet) {
            $lines = [$sheet->getTitle()];
            $rowCount = 0;
            foreach ($sheet->getRowIterator() as $row) {
                if (++$rowCount > 5000) {
                    break;
                }
                $cells = $row->getCellIterator();
                $cells->setIterateOnlyExistingCells(true);
                $values = [];
                foreach ($cells as $cell) {
                    $value = trim((string) $cell->getFormattedValue());
                    if ($value !== '') {
                        $values[] = $value;
                    }
                }
                if ($values !== []) {
                    $lines[] = implode(' | ', $values);
                }
            }
            $pages[] = [
                'page_number' => count($pages) + 1,
                'text' => mb_substr(implode("\n", $lines), 0, 200000),
            ];
            if (count($pages) >= 100) {
                break;
            }
        }
        $book->disconnectWorksheets();

        return $pages;
    }

    private function zipPages(string $path): array
    {
        if (! class_exists('ZipArchive')) {
            return ['error' => 'The zip extension is not available on the server, so the ZIP file list could not be read.'];
        }
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return ['error' => 'This ZIP file could not be opened.'];
        }
        $names = [];
        // Names only. Nothing inside an uploaded ZIP is ever extracted.
        for ($i = 0; $i < min($zip->numFiles, 1000); $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }
        $zip->close();

        return $this->textPages(implode("\n", $names));
    }

    private function legacyDocPages(string $path): array
    {
        $content = (string) file_get_contents($path);
        $chunks = [];
        if (preg_match_all('/(?:[\x20-\x7E]\x00){4,}/', $content, $utf16)) {
            foreach ($utf16[0] as $chunk) {
                $chunks[] = (string) mb_convert_encoding($chunk, 'UTF-8', 'UTF-16LE');
            }
        }
        if (preg_match_all('/[\x20-\x7E]{4,}/', $content, $ascii)) {
            $chunks = [...$chunks, ...$ascii[0]];
        }
        $text = trim(implode("\n", array_unique($chunks)));
        if (mb_strlen($text) < 20) {
            return ['error' => 'Text could not be read from this legacy DOC file on the server. The file is saved and can be downloaded.'];
        }

        return $this->textPages($text);
    }

    public function resolveVersion(CompanyDocument $document, mixed $versionId): CompanyDocumentVersion
    {
        $version = $versionId
            ? $document->versions()->with('uploader')->whereKey((int) $versionId)->first()
            : $document->currentVersion;
        abort_unless($version, 404, 'Document version not found.');

        return $version;
    }

    public function versionContent(CompanyDocumentVersion $version): ?string
    {
        if (! Storage::disk('local')->exists($version->stored_path)) {
            return null;
        }
        $content = Storage::disk('local')->get($version->stored_path);
        if ($content === null) {
            return null;
        }
        if ($version->storage_encoding === 'gzip') {
            $decoded = function_exists('gzdecode') ? gzdecode($content) : false;

            return $decoded === false ? null : $decoded;
        }

        return $content;
    }

    public function fileResponse(CompanyDocumentVersion $version, bool $download): Response
    {
        $content = $this->versionContent($version);
        abort_if($content === null, 404, 'The stored document file is missing.');

        return response($content, 200, [
            'Content-Type' => $version->mime_type,
            'Content-Length' => strlen($content),
            'Content-Disposition' => $this->contentDisposition($version->original_filename, $download),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function contentDisposition(string $filename, bool $download): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F"\/\\\\]/', '_', $filename)) ?: 'document';
        $ascii = trim((string) preg_replace('/[^\x20-\x7E]/', '_', $clean)) ?: 'document';

        return ($download ? 'attachment' : 'inline')
            .'; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($clean);
    }

    public function safeZipName(string $name, string $fallback): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/', '_', $name), " .");

        return $clean !== '' ? mb_substr($clean, 0, 160) : $fallback;
    }
}
