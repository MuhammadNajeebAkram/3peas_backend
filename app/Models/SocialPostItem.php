<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SocialPostItem extends Model
{
    use HasFactory;

    public const SLIDE_QUESTION = 'question';
    public const SLIDE_ANSWER_OPTIONS = 'answer_options';
    public const SLIDE_CORRECT_ANSWER = 'correct_answer';
    public const SLIDE_ANSWER_REVEAL = 'answer_reveal';
    public const SLIDE_EXPLANATION = 'explanation';
    public const SLIDE_SCENARIO = 'scenario';
    public const SLIDE_COVER = 'cover';
    public const SLIDE_CUSTOM_MEDIA = 'custom_media';

    public const SLIDE_TYPES = [
        self::SLIDE_COVER,
        self::SLIDE_SCENARIO,
        self::SLIDE_QUESTION,
        self::SLIDE_ANSWER_OPTIONS,
        self::SLIDE_CORRECT_ANSWER,
        self::SLIDE_ANSWER_REVEAL,
        self::SLIDE_EXPLANATION,
        self::SLIDE_CUSTOM_MEDIA,
    ];

    protected $fillable = [
        'social_post_id',
        'slide_order',
        'slide_type',
        'exam_question_id',
        'scenario_group_id',
        'content_snapshot',
        'rendered_s3_key',
        'rendered_cdn_url',
        'width',
        'height',
    ];

    protected $casts = [
        'slide_order' => 'integer',
        'content_snapshot' => 'array',
        'width' => 'integer',
        'height' => 'integer',
    ];

    public function post()
    {
        return $this->belongsTo(SocialPost::class, 'social_post_id');
    }

    public function examQuestion()
    {
        return $this->belongsTo(ExamQuestion::class, 'exam_question_id');
    }

    public function scenarioGroup()
    {
        return $this->belongsTo(QuestionScenarioGroup::class, 'scenario_group_id');
    }
}
