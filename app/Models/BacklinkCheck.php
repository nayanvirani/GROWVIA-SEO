<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWebsite;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class BacklinkCheck extends Model
{
    use BelongsToWebsite, HasUlids;

    protected $table = 'backlink_checks';

    protected $guarded = ['id', 'workspace_id'];
}
