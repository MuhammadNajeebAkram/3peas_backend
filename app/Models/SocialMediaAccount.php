<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SocialMediaAccount extends Model
{
    use HasFactory;

    public const PLATFORM_FACEBOOK_PAGE = 'facebook_page';
    public const PLATFORM_INSTAGRAM_BUSINESS = 'instagram_business';

    public const PLATFORMS = [
        self::PLATFORM_FACEBOOK_PAGE,
        self::PLATFORM_INSTAGRAM_BUSINESS,
    ];

    public const AUTH_SOURCE_OAUTH = 'meta_oauth';
    public const AUTH_SOURCE_SYSTEM_USER = 'system_user';

    public const AUTH_SOURCES = [
        self::AUTH_SOURCE_OAUTH,
        self::AUTH_SOURCE_SYSTEM_USER,
    ];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_REVOKED = 'revoked';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_EXPIRED,
        self::STATUS_REVOKED,
    ];

    protected $fillable = [
        'platform',
        'auth_source',
        'account_name',
        'external_account_id',
        'linked_page_id',
        'access_token_encrypted',
        'token_type',
        'token_expires_at',
        'scopes',
        'status',
        'connected_by',
        'last_verified_at',
        'disconnected_at',
        'last_error',
        'meta_metadata',
    ];

    protected $hidden = [
        'access_token_encrypted',
    ];

    protected $appends = [
        'has_token',
        'masked_external_id',
        'token_status',
    ];

    protected $casts = [
        'access_token_encrypted' => 'encrypted',
        'scopes' => 'array',
        'token_expires_at' => 'datetime',
        'last_verified_at' => 'datetime',
        'disconnected_at' => 'datetime',
        'meta_metadata' => 'array',
    ];

    public function getHasTokenAttribute(): bool
    {
        return !empty($this->attributes['access_token_encrypted']);
    }

    public function getMaskedExternalIdAttribute(): string
    {
        $id = (string) ($this->attributes['external_account_id'] ?? '');
        $len = strlen($id);
        if ($len <= 4) {
            return str_repeat('•', $len);
        }
        return substr($id, 0, 2) . str_repeat('•', max(4, $len - 6)) . substr($id, -4);
    }

    public function getTokenStatusAttribute(): string
    {
        if (!$this->has_token || $this->status === self::STATUS_REVOKED) {
            return self::STATUS_REVOKED;
        }
        if ($this->status === self::STATUS_EXPIRED) {
            return self::STATUS_EXPIRED;
        }
        if ($this->token_expires_at && $this->token_expires_at->isPast()) {
            return self::STATUS_EXPIRED;
        }
        return self::STATUS_ACTIVE;
    }

    public function connectedBy()
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    public function publications()
    {
        return $this->hasMany(SocialPostPublication::class, 'social_media_account_id');
    }
}
