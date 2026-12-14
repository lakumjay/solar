<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CompanyDocument extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'tags' => 'array',
        'expiry_date' => 'date:Y-m-d',
        'last_viewed_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function versions()
    {
        return $this->hasMany(CompanyDocumentVersion::class)
            ->orderByDesc('version_number')
            ->orderByDesc('id');
    }

    public function currentVersion()
    {
        return $this->hasOne(CompanyDocumentVersion::class)
            ->ofMany(['version_number' => 'max', 'id' => 'max']);
    }

    public function audits()
    {
        return $this->hasMany(CompanyDocumentAudit::class)
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function shares()
    {
        return $this->hasMany(CompanyDocumentShare::class)
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function flags()
    {
        return $this->hasMany(CompanyDocumentUserFlag::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
