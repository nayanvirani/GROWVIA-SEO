<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWebsite;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Submission extends Model
{
    use BelongsToWebsite, HasUlids;

    protected $table = 'submissions';

    protected $guarded = ['id', 'workspace_id'];

    protected $casts = ['publish' => 'boolean'];

    public function draft(): BelongsTo
    {
        return $this->belongsTo(ContentDraft::class, 'content_draft_id');
    }
}
