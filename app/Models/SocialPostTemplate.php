<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SocialPostTemplate extends Model
{
    use HasFactory;

    public const FORMAT_SINGLE = 'single';
    public const FORMAT_CAROUSEL = 'carousel';

    public const FORMATS = [
        self::FORMAT_SINGLE,
        self::FORMAT_CAROUSEL,
    ];

    protected $fillable = [
        'name',
        'code',
        'format',
        'aspect_ratio',
        'width',
        'height',
        'theme_config',
        'layout_schema',
        'is_active',
    ];

    protected $casts = [
        'theme_config' => 'array',
        'layout_schema' => 'array',
        'is_active' => 'boolean',
        'width' => 'integer',
        'height' => 'integer',
    ];

    public function posts()
    {
        return $this->hasMany(SocialPost::class, 'template_id');
    }
}
