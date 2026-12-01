<?php

namespace App\Models;

use App\Support\YouTubeUrlHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Tutorial extends Model
{
    public const SUPPORTED_LANGUAGES = ['en', 'ur', 'bilingual'];

    protected $table = 'tutorials';

    protected $fillable = [
        'tutorial_category_id',
        'title',
        'short_description',
        'youtube_url',
        'youtube_video_id',
        'custom_thumbnail_url',
        'language',
        'duration',
        'is_featured',
        'is_published',
        'display_order',
        'published_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'tutorial_category_id' => 'integer',
        'is_featured' => 'boolean',
        'is_published' => 'boolean',
        'display_order' => 'integer',
        'published_at' => 'datetime',
    ];

    protected $appends = [
        'thumbnail_url',
        'embed_url',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(TutorialCategory::class, 'tutorial_category_id');
    }

    public function getThumbnailUrlAttribute(): ?string
    {
        if (filled($this->custom_thumbnail_url)) {
            return $this->custom_thumbnail_url;
        }

        return filled($this->youtube_video_id)
            ? YouTubeUrlHelper::defaultThumbnailUrl($this->youtube_video_id)
            : null;
    }

    public function getEmbedUrlAttribute(): ?string
    {
        return filled($this->youtube_video_id)
            ? YouTubeUrlHelper::privacyEnhancedEmbedUrl($this->youtube_video_id)
            : null;
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('display_order')->orderByDesc('id');
    }
}
