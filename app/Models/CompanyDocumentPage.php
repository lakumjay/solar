<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyDocumentPage extends Model
{
    protected $guarded = [];

    protected $casts = [
        'page_number' => 'integer',
    ];

    public function version()
    {
        return $this->belongsTo(CompanyDocumentVersion::class, 'company_document_version_id');
    }
}
