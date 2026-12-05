<?php

namespace Database\Seeders;

use App\Models\SocialPostTemplate;
use Illuminate\Database\Seeder;

class SocialPostTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $templates = [
            [
                'name' => 'TST Purple Classic MCQ (1:1)',
                'code' => 'tst_purple_single_mcq_1_1',
                'format' => SocialPostTemplate::FORMAT_SINGLE,
                'aspect_ratio' => '1:1',
                'width' => 1080,
                'height' => 1080,
                'theme_config' => [
                    'primary_color' => '#5b21b6',
                    'accent_color' => '#7c3aed',
                    'background_color' => '#ffffff',
                    'text_color' => '#1e1b4b',
                ],
                'layout_schema' => [
                    'show_header_badge' => true,
                    'show_options' => true,
                    'show_footer_cta' => true,
                ],
                'is_active' => true,
            ],
            [
                'name' => 'TST Purple Quiz Carousel (1:1)',
                'code' => 'tst_purple_carousel_quiz_1_1',
                'format' => SocialPostTemplate::FORMAT_CAROUSEL,
                'aspect_ratio' => '1:1',
                'width' => 1080,
                'height' => 1080,
                'theme_config' => [
                    'primary_color' => '#5b21b6',
                    'accent_color' => '#7c3aed',
                    'background_color' => '#ffffff',
                    'text_color' => '#1e1b4b',
                ],
                'layout_schema' => [
                    'supports_cover' => true,
                    'supports_answer_reveal' => true,
                    'max_slides' => 10,
                ],
                'is_active' => true,
            ],
            [
                'name' => 'TST Purple Portrait Carousel (4:5)',
                'code' => 'tst_purple_carousel_portrait_4_5',
                'format' => SocialPostTemplate::FORMAT_CAROUSEL,
                'aspect_ratio' => '4:5',
                'width' => 1080,
                'height' => 1350,
                'theme_config' => [
                    'primary_color' => '#5b21b6',
                    'accent_color' => '#7c3aed',
                    'background_color' => '#ffffff',
                    'text_color' => '#1e1b4b',
                ],
                'layout_schema' => [
                    'supports_cover' => true,
                    'supports_answer_reveal' => true,
                    'max_slides' => 10,
                ],
                'is_active' => true,
            ],
        ];

        foreach ($templates as $template) {
            SocialPostTemplate::firstOrCreate(
                ['code' => $template['code']],
                $template
            );
        }
    }
}
