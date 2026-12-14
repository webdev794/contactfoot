<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A user's starred offer (unique per user and offer). */
class SavedOffer extends Model
{
    /** @use HasFactory<\Database\Factories\SavedOfferFactory> */
    use HasFactory;

    protected $fillable = ['user_id', 'offer_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }
}
