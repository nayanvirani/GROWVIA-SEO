<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWebsite;
use App\Support\Url;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Backlink extends Model
{
    use BelongsToWebsite, HasUlids;

    protected $table = 'backlinks';

    protected $guarded = ['id', 'workspace_id'];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'missing_since' => 'datetime',
        'last_checked_at' => 'datetime',
    ];

    public function checks(): HasMany
    {
        return $this->hasMany(BacklinkCheck::class)->latest();
    }

    /** Record a link seen on a page. Keeps the original first_seen_at when it is seen again. */
    public static function recordSeen(Website $website, string $sourceUrl, string $targetUrl, array $attributes): self
    {
        $link = static::firstOrNew(['website_id' => $website->id, 'source_url' => $sourceUrl, 'target_url' => $targetUrl]);
        $link->fill($attributes + ['source_domain' => Url::host($sourceUrl)]);
        $link->fill(['first_seen_at' => $link->first_seen_at ?? now(), 'last_seen_at' => now(), 'missing_since' => null, 'status' => 'active']);
        $link->save();

        return $link;
    }

    public function competitor(): BelongsTo
    {
        return $this->belongsTo(Competitor::class);
    }
}
