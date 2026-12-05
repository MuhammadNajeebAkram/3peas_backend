<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SocialPostPublication extends Model
{
    use HasFactory;

    public const PLATFORM_FACEBOOK = 'facebook';
    public const PLATFORM_INSTAGRAM = 'instagram';

    public const PLATFORMS = [
        self::PLATFORM_FACEBOOK,
        self::PLATFORM_INSTAGRAM,
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_QUEUED,
        self::STATUS_PROCESSING,
        self::STATUS_PUBLISHED,
        self::STATUS_FAILED,
        self::STATUS_SKIPPED,
    ];

    protected $fillable = [
        'social_post_id',
        'social_media_account_id',
        'platform',
        'idempotency_key',
        'status',
        'scheduled_at_utc',
        'attempt_count',
        'last_attempt_at',
        'external_post_id',
        'external_container_id',
        'permalink',
        'error_code',
        'error_message',
        'is_permanent_failure',
        'execution_metadata',
        'published_at',
        'reconciled_at',
        'cancelled_at',
    ];

    protected $casts = [
        'attempt_count' => 'integer',
        'is_permanent_failure' => 'boolean',
        'execution_metadata' => 'array',
        'scheduled_at_utc' => 'datetime',
        'last_attempt_at' => 'datetime',
        'published_at' => 'datetime',
        'reconciled_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function post()
    {
        return $this->belongsTo(SocialPost::class, 'social_post_id');
    }

    public function account()
    {
        return $this->belongsTo(SocialMediaAccount::class, 'social_media_account_id');
    }

    public static function buildIdempotencyKey(int $postId, int $accountId): string
    {
        return hash('sha256', "social_post:{$postId}:account:{$accountId}");
    }
}
