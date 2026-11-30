<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWebsite;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class DomainSuppression extends Model
{
    use BelongsToWebsite, HasUlids;

    protected $table = 'domain_suppressions';

    protected $guarded = ['id', 'workspace_id'];
}
