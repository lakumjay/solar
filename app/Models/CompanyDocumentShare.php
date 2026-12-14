<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyDocumentShare extends Model
{
    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function document()
    {
        return $this->belongsTo(CompanyDocument::class, 'company_document_id')->withTrashed();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
