<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyDocumentVersion extends Model
{
    protected $guarded = [];

    protected $casts = [
        'version_number' => 'integer',
        'original_size' => 'integer',
        'stored_size' => 'integer',
        'thumbnail_size' => 'integer',
        'page_count' => 'integer',
    ];

    public function document()
    {
        return $this->belongsTo(CompanyDocument::class, 'company_document_id')->withTrashed();
    }

    public function pages()
    {
        return $this->hasMany(CompanyDocumentPage::class)->orderBy('page_number');
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
