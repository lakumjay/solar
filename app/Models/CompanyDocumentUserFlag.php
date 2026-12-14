<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyDocumentUserFlag extends Model
{
    protected $guarded = [];

    protected $casts = [
        'pinned' => 'boolean',
        'favourite' => 'boolean',
        'last_viewed_at' => 'datetime',
    ];

    public function document()
    {
        return $this->belongsTo(CompanyDocument::class, 'company_document_id')->withTrashed();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
