<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SocialPost extends Model
{
    use HasFactory;

    public const FORMAT_SINGLE = 'single';
    public const FORMAT_CAROUSEL = 'carousel';

    public const FORMATS = [
        self::FORMAT_SINGLE,
        self::FORMAT_CAROUSEL,
    ];

    public const LANG_EN = 'en';
    public const LANG_UR = 'ur';
    public const LANG_BOTH = 'both';

    public const LANGUAGE_MODES = [
        self::LANG_EN,
        self::LANG_UR,
        self::LANG_BOTH,
    ];

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING_APPROVAL = 'pending_approval';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_PUBLISHING = 'publishing';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_PARTIALLY_PUBLISHED = 'partially_published';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING_APPROVAL,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_SCHEDULED,
        self::STATUS_PUBLISHING,
        self::STATUS_PUBLISHED,
        self::STATUS_PARTIALLY_PUBLISHED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
    ];

    public const EDITABLE_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING_APPROVAL,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    protected $fillable = [
        'title',
        'format',
        'template_id',
        'language_mode',
        'caption_fb',
        'caption_ig',
        'hashtags',
        'status',
        'scheduled_at_utc',
        'scheduled_timezone',
        'created_by',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'approved_content_hash',
        'cancelled_at',
        'cancelled_by',
    ];

    protected $appends = [
        'scheduled_at_local',
    ];

    protected $casts = [
        'scheduled_at_utc' => 'datetime',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function template()
    {
        return $this->belongsTo(SocialPostTemplate::class, 'template_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function canceller()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function getScheduledAtLocalAttribute(): ?string
    {
        if (!$this->scheduled_at_utc) {
            return null;
        }
        $tz = $this->scheduled_timezone ?: 'Asia/Karachi';
        try {
            return $this->scheduled_at_utc->copy()->setTimezone($tz)->toIso8601String();
        } catch (\Throwable) {
            return $this->scheduled_at_utc->copy()->setTimezone('Asia/Karachi')->toIso8601String();
        }
    }

    public function items()
    {
        return $this->hasMany(SocialPostItem::class, 'social_post_id')
            ->orderBy('slide_order')
            ->orderBy('id');
    }

    public function publications()
    {
        return $this->hasMany(SocialPostPublication::class, 'social_post_id');
    }

    public function statusLogs()
    {
        return $this->hasMany(SocialPostStatusLog::class, 'social_post_id')
            ->orderByDesc('id');
    }
}
