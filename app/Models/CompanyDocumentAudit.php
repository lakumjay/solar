<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyDocumentAudit extends Model
{
    protected $guarded = [];

    public function document()
    {
        return $this->belongsTo(CompanyDocument::class, 'company_document_id')->withTrashed();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
