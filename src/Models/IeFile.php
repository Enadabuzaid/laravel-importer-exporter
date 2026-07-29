<?php

namespace Enadstack\ImporterExporter\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IeFile extends Model
{
    protected $table = 'ie_files';

    protected $fillable = [
        'type','direction','status','disk','path','original_name','mimetype','size',
        'total_rows','success_rows','failed_rows','error_message','options','user_id',
    ];

    protected $casts = [
        'options' => 'array',
    ];

    public function rows(): HasMany
    {
        return $this->hasMany(IeRow::class, 'file_id');
    }
}