<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A person nominated from the floor for one round. votes = running total. */
class FloorNominee extends Model
{
    protected $fillable = ['round_id', 'name', 'normalized_name'];

    protected $casts = ['votes' => 'integer'];

    public function round(): BelongsTo
    {
        return $this->belongsTo(FloorRound::class, 'round_id');
    }

    /** "  Ada   OBI " → "ada obi": the same person however the name was typed. */
    public static function normalize(string $name): string
    {
        return Str::lower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /** Tidy a typed name for display: single spaces, no edges. */
    public static function clean(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }
}
