<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SocialOauthSession extends Model
{
    use HasFactory;

    public const SCOPE_ALL = 'all';
    public const SCOPE_FACEBOOK_PAGE = 'facebook_page';
    public const SCOPE_INSTAGRAM_BUSINESS = 'instagram_business';

    public const SCOPES = [
        self::SCOPE_ALL,
        self::SCOPE_FACEBOOK_PAGE,
        self::SCOPE_INSTAGRAM_BUSINESS,
    ];

    protected $fillable = [
        'state_hash',
        'admin_user_id',
        'platform_scope',
        'redirect_uri',
        'expires_at',
        'used_at',
        'discovered_accounts_encrypted',
        'selection_expires_at',
        'completed_at',
    ];

    protected $hidden = [
        'state_hash',
        'discovered_accounts_encrypted',
    ];

    protected $casts = [
        'discovered_accounts_encrypted' => 'encrypted:array',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'selection_expires_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function adminUser()
    {
        return $this->belongsTo(User::class, 'admin_user_id');
    }
}
