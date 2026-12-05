<?php

namespace Tests\Feature;

use App\Http\Middleware\AttachJwtFromCookie;
use App\Http\Middleware\AuthenticateJwtCookieGuard;
use App\Http\Services\AwsUploadService;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SocialPost;
use App\Models\SocialPostItem;
use App\Models\SocialPostTemplate;
use App\Models\User;
use Database\Seeders\SocialPostTemplateSeeder;
use Database\Seeders\SocialStudioPermissionsSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SocialMediaStudioPhase2Test extends TestCase
{
    private const BASE = '/api/admin/auth/social-studio';

    private User $studioUser;

    private User $noPermUser;

    private SocialPostTemplate $carouselTemplate;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'social_studio_p2_test',
            'database.connections.social_studio_p2_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'filesystems.cdn_url' => 'https://cdn.thestudentstimes.com',
        ]);
        DB::purge('social_studio_p2_test');

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->timestamps();
        });
        Schema::create('curriculum_board_tbl', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('activate')->default(true);
        });
        Schema::create('class_tbl', function (Blueprint $table) {
            $table->id();
            $table->string('class_name');
            $table->string('class_name_um')->nullable();
            $table->boolean('activate')->default(true);
        });
        Schema::create('subject_tbl', function (Blueprint $table) {
            $table->id();
            $table->string('subject_name');
            $table->string('subject_name_um')->nullable();
            $table->boolean('activate')->default(true);
        });
        Schema::create('book_tbl', function (Blueprint $table) {
            $table->id();
            $table->string('book_name');
            $table->unsignedBigInteger('class_id')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedBigInteger('curriculum_board_id')->nullable();
            $table->boolean('activate')->default(true);
        });
        Schema::create('book_unit_tbl', function (Blueprint $table) {
            $table->id();
            $table->string('unit_name');
            $table->integer('unit_no')->default(1);
            $table->unsignedBigInteger('book_id')->nullable();
            $table->boolean('activate')->default(true);
        });
        Schema::create('book_unit_topic_tbl', function (Blueprint $table) {
            $table->id();
            $table->string('topic_name');
            $table->string('topic_name_um')->nullable();
            $table->integer('topic_no')->default(1);
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->boolean('activate')->default(true);
        });
        Schema::create('slo_topic_tbl', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('class_id')->nullable();
            $table->string('slo_code');
            $table->string('slo_title');
            $table->string('slo_title_um')->nullable();
            $table->integer('sort_order')->default(1);
            $table->boolean('activate')->default(true);
        });
        Schema::create('question_presentation_type_tbl', function (Blueprint $table) {
            $table->id();
            $table->string('type_name');
            $table->string('code');
            $table->boolean('allows_multiple_mcqs')->default(false);
            $table->integer('sort_order')->default(1);
            $table->boolean('activate')->default(true);
        });
        Schema::create('question_scenario_groups_tbl', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->text('scenario_text')->nullable();
            $table->text('scenario_text_um')->nullable();
            $table->string('scenario_image')->nullable();
            $table->timestamps();
        });
        Schema::create('exam_question_tbl', function (Blueprint $table) {
            $table->id();
            $table->text('question')->nullable();
            $table->text('question_um')->nullable();
            $table->text('explanation')->nullable();
            $table->text('explanation_um')->nullable();
            $table->integer('is_mcq')->default(1);
            $table->integer('has_diagram')->default(0);
            $table->integer('difficulty')->default(3);
            $table->decimal('marks', 6, 2)->default(1.00);
            $table->string('status')->default('published');
            $table->integer('activate')->default(1);
            $table->unsignedBigInteger('topic_id')->nullable();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->unsignedBigInteger('book_id')->nullable();
            $table->unsignedBigInteger('question_presentation_type_id')->nullable();
            $table->unsignedBigInteger('scenario_group_id')->nullable();
            $table->integer('scenario_question_order')->default(0);
            $table->unsignedBigInteger('slo_topic_id')->nullable();
            $table->timestamps();
        });
        Schema::create('exam_question_options_tbl', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('question_id');
            $table->text('option')->nullable();
            $table->text('option_um')->nullable();
            $table->integer('is_answer')->default(0);
        });

        foreach ([
            '2026_04_01_191541_create_permissions_table.php',
            '2026_04_01_191631_create_role_permissions_table.php',
            '2026_12_04_000001_create_social_media_accounts_table.php',
            '2026_12_04_000002_create_social_post_templates_table.php',
            '2026_12_04_000003_create_social_posts_table.php',
            '2026_12_04_000004_create_social_post_items_table.php',
            '2026_12_04_000005_create_social_post_publications_table.php',
            '2026_12_04_000006_add_meta_oauth_fields_to_social_media_accounts_table.php',
            '2026_12_04_000007_create_social_oauth_sessions_table.php',
            '2026_12_04_000008_add_approval_and_audit_fields_to_social_posts_table.php',
            '2026_12_04_000009_create_social_post_status_logs_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        $this->seed(SocialStudioPermissionsSeeder::class);
        $this->seed(SocialPostTemplateSeeder::class);

        $studioRole = Role::create(['name' => 'social_editor']);
        $studioRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view', 'social-studio.create', 'social-studio.update'])->pluck('id')
        );
        $plainRole = Role::create(['name' => 'plain_user']);

        $this->studioUser = User::create(['name' => 'Studio Editor', 'email' => 'editor@test.local', 'role_id' => $studioRole->id]);
        $this->noPermUser = User::create(['name' => 'Plain User', 'email' => 'plain@test.local', 'role_id' => $plainRole->id]);
        $this->carouselTemplate = SocialPostTemplate::where('format', SocialPostTemplate::FORMAT_CAROUSEL)->firstOrFail();

        // Academic Seed Data
        DB::table('curriculum_board_tbl')->insert(['id' => 1, 'name' => 'Federal Board', 'activate' => 1]);
        DB::table('class_tbl')->insert(['id' => 1, 'class_name' => '9th', 'class_name_um' => 'نہم', 'activate' => 1]);
        DB::table('subject_tbl')->insert([
            ['id' => 1, 'subject_name' => 'Biology', 'subject_name_um' => 'حیاتیات', 'activate' => 1],
            ['id' => 2, 'subject_name' => 'Mathematics', 'subject_name_um' => 'ریاضی', 'activate' => 1],
        ]);
        DB::table('book_tbl')->insert([
            ['id' => 1, 'book_name' => 'Biology 9', 'class_id' => 1, 'subject_id' => 1, 'curriculum_board_id' => 1, 'activate' => 1],
            ['id' => 2, 'book_name' => 'Math 9', 'class_id' => 1, 'subject_id' => 2, 'curriculum_board_id' => 1, 'activate' => 1],
        ]);
        DB::table('book_unit_tbl')->insert([
            ['id' => 1, 'unit_name' => 'Cell Biology', 'unit_no' => 1, 'book_id' => 1, 'activate' => 1],
            ['id' => 2, 'unit_name' => 'Logarithms', 'unit_no' => 3, 'book_id' => 2, 'activate' => 1],
        ]);
        DB::table('book_unit_topic_tbl')->insert([
            ['id' => 1, 'topic_name' => 'Organelles', 'topic_name_um' => 'آرگنیلز', 'topic_no' => 1, 'unit_id' => 1, 'activate' => 1],
            ['id' => 2, 'topic_name' => 'Laws of Logarithms', 'topic_name_um' => 'لوگارتھم کے قوانین', 'topic_no' => 1, 'unit_id' => 2, 'activate' => 1],
        ]);
        DB::table('slo_topic_tbl')->insert([
            ['id' => 1, 'class_id' => 1, 'slo_code' => 'B-09-A-01', 'slo_title' => 'Identify cell organelles', 'activate' => 1],
        ]);
        DB::table('question_presentation_type_tbl')->insert([
            ['id' => 1, 'type_name' => 'Straight', 'code' => 'straight', 'allows_multiple_mcqs' => 0, 'sort_order' => 1, 'activate' => 1],
            ['id' => 2, 'type_name' => 'Scenario Based', 'code' => 'scenario', 'allows_multiple_mcqs' => 1, 'sort_order' => 2, 'activate' => 1],
        ]);
        DB::table('question_scenario_groups_tbl')->insert([
            ['id' => 10, 'title' => 'Osmosis Passage', 'scenario_text' => '<p>A plant cell is placed in hypertonic solution.</p>', 'scenario_text_um' => '<p>ایک پودے کے خلیے کو ہائپرٹونک محلول میں رکھا گیا ہے۔</p>', 'scenario_image' => 'https://cdn.thestudentstimes.com/prod/scenarios/osmosis.png'],
        ]);

        // Q1: Legacy NULL presentation_type_id (Straight Biology MCQ)
        DB::table('exam_question_tbl')->insert([
            'id' => 101,
            'question' => '<p>Which organelle is the powerhouse of the cell?</p>',
            'question_um' => '<p>خلیے کا پاور ہاؤس کون سا آرگنیل ہے؟</p>',
            'explanation' => '<p>Mitochondria generate ATP.</p>',
            'explanation_um' => '<p>مائٹوکونڈریا توانائی پیدا کرتے ہیں۔</p>',
            'is_mcq' => 1,
            'has_diagram' => 0,
            'difficulty' => 2,
            'topic_id' => 1,
            'question_presentation_type_id' => null,
            'slo_topic_id' => 1,
            'activate' => 1,
        ]);
        DB::table('exam_question_options_tbl')->insert([
            ['question_id' => 101, 'option' => 'Mitochondria', 'option_um' => 'مائٹوکونڈریا', 'is_answer' => 1],
            ['question_id' => 101, 'option' => 'Ribosome', 'option_um' => 'رائبوسوم', 'is_answer' => 0],
        ]);

        // Q2 & Q3: Scenario MCQs ordered 2 then 1 to test scenario_question_order
        DB::table('exam_question_tbl')->insert([
            [
                'id' => 102,
                'question' => '<p>Second scenario question</p>',
                'question_um' => null,
                'explanation' => '<p>Water moves out.</p>',
                'explanation_um' => null,
                'is_mcq' => 1,
                'has_diagram' => 1,
                'difficulty' => 4,
                'topic_id' => 1,
                'question_presentation_type_id' => 2,
                'scenario_group_id' => 10,
                'scenario_question_order' => 2,
                'slo_topic_id' => null,
                'activate' => 1,
            ],
            [
                'id' => 103,
                'question' => '<p>First scenario question with math <span data-type="inline-math" data-latex="\\log(2^5)"></span></p>',
                'question_um' => null,
                'explanation' => '<p>Use power rule.</p>',
                'explanation_um' => null,
                'is_mcq' => 1,
                'has_diagram' => 0,
                'difficulty' => 3,
                'topic_id' => 2,
                'question_presentation_type_id' => 2,
                'scenario_group_id' => 10,
                'scenario_question_order' => 1,
                'slo_topic_id' => null,
                'activate' => 1,
            ],
        ]);
        DB::table('exam_question_options_tbl')->insert([
            ['question_id' => 102, 'option' => 'Plasmolysis', 'option_um' => null, 'is_answer' => 1],
            ['question_id' => 102, 'option' => 'Turgidity', 'option_um' => null, 'is_answer' => 0],
            ['question_id' => 103, 'option' => '5 log 2', 'option_um' => null, 'is_answer' => 1],
            ['question_id' => 103, 'option' => '2 log 5', 'option_um' => null, 'is_answer' => 0],
        ]);

        $this->withoutMiddleware([AttachJwtFromCookie::class, AuthenticateJwtCookieGuard::class]);
        $this->actingAs($this->studioUser, 'api');
    }

    public function test_unauthorized_users_cannot_access_phase2_endpoints(): void
    {
        $this->withMiddleware([AttachJwtFromCookie::class, AuthenticateJwtCookieGuard::class]);
        $this->getJson(self::BASE.'/questions')->assertUnauthorized();

        $this->withoutMiddleware([AttachJwtFromCookie::class, AuthenticateJwtCookieGuard::class]);
        $this->actingAs($this->noPermUser, 'api');

        $this->getJson(self::BASE.'/question-filters')->assertForbidden();
        $this->getJson(self::BASE.'/questions')->assertForbidden();
        $this->getJson(self::BASE.'/questions/101')->assertForbidden();
        $this->getJson(self::BASE.'/templates/'.$this->carouselTemplate->id)->assertForbidden();
        $this->postJson(self::BASE.'/media/presign', [])->assertForbidden();
    }

    public function test_question_filters_and_academic_filtering_handle_legacy_null_and_scenario_mcqs(): void
    {
        $this->getJson(self::BASE.'/question-filters')
            ->assertOk()
            ->assertJsonPath('data.subjects.0.subject_name', 'Biology')
            ->assertJsonCount(2, 'data.presentation_types');

        // Legacy NULL presentation type must appear under straight filter
        $straightRes = $this->getJson(self::BASE.'/questions?question_presentation_type_id=straight&subject_id=1&slo_topic_id=1&language=both')
            ->assertOk();
        $straightRes->assertJsonCount(1, 'data.data');
        $straightRes->assertJsonPath('data.data.0.id', 101);
        $straightRes->assertJsonPath('data.data.0.presentation_type.is_scenario', false);
        $straightRes->assertJsonPath('data.data.0.correct_option.text', 'Mitochondria');

        // Scenario detail preserves scenario_question_order (103 before 102)
        $detailRes = $this->getJson(self::BASE.'/questions/102')->assertOk();
        $detailRes->assertJsonPath('data.scenario.id', 10);
        $detailRes->assertJsonPath('data.scenario_questions.0.id', 103);
        $detailRes->assertJsonPath('data.scenario_questions.1.id', 102);

        // Template show endpoint
        $this->getJson(self::BASE.'/templates/'.$this->carouselTemplate->id)
            ->assertOk()
            ->assertJsonPath('data.code', 'tst_purple_carousel_quiz_1_1');
    }

    public function test_presign_media_validates_jpeg_and_uses_social_media_s3_prefix_and_draft_persists_media(): void
    {
        $mockAws = $this->createMock(AwsUploadService::class);
        $mockAws->expects($this->once())
            ->method('getPresignedUploadUrl')
            ->with(
                'jpg',
                $this->matchesRegularExpression('/^social-media\/posts\/\d{4}\/\d{2}$/'),
                $this->isType('string'),
                5,
                ['ContentType' => 'image/jpeg']
            )
            ->willReturn([
                'key' => 'prod/social-media/posts/2026/12/slide-1-abc.jpg',
                'upload_url' => 'https://thestudentstimes.s3.ap-southeast-1.amazonaws.com/presigned',
                'public_url' => 'https://cdn.thestudentstimes.com/prod/social-media/posts/2026/12/slide-1-abc.jpg',
                'headers' => ['Content-Type' => ['image/jpeg']],
                'expires_at' => now()->addMinutes(5)->toIso8601String(),
            ]);
        $this->app->instance(AwsUploadService::class, $mockAws);

        // Rejects non-JPEG
        $this->postJson(self::BASE.'/media/presign', [
            'fileName' => 'slide.png',
            'contentType' => 'image/png',
            'size' => 12000,
        ])->assertUnprocessable();

        // Accepts JPEG
        $presign = $this->postJson(self::BASE.'/media/presign', [
            'fileName' => 'slide-1.jpg',
            'contentType' => 'image/jpeg',
            'size' => 54321,
        ])->assertOk();
        $presign->assertJsonPath('key', 'prod/social-media/posts/2026/12/slide-1-abc.jpg');
        $presign->assertJsonPath('cdnUrl', 'https://cdn.thestudentstimes.com/prod/social-media/posts/2026/12/slide-1-abc.jpg');

        // Rejects untrusted proxy host
        $this->getJson(self::BASE.'/media/image-proxy?url='.urlencode('https://evil.example.com/a.jpg'))
            ->assertForbidden();

        // Rejects HTTP, localhost, direct IP, cloud metadata IP, SVG, and redirects
        $this->getJson(self::BASE.'/media/image-proxy?url='.urlencode('http://cdn.thestudentstimes.com/a.jpg'))
            ->assertUnprocessable();
        $this->getJson(self::BASE.'/media/image-proxy?url='.urlencode('https://localhost/a.jpg'))
            ->assertForbidden();
        $this->getJson(self::BASE.'/media/image-proxy?url='.urlencode('https://169.254.169.254/latest/meta-data/'))
            ->assertForbidden();
        $this->getJson(self::BASE.'/media/image-proxy?url='.urlencode('https://127.0.0.1/a.jpg'))
            ->assertForbidden();

        \Illuminate\Support\Facades\Http::fake([
            'cdn.thestudentstimes.com/redirect.jpg' => \Illuminate\Support\Facades\Http::response('', 302, ['Location' => 'http://169.254.169.254/']),
            'cdn.thestudentstimes.com/bad.svg' => \Illuminate\Support\Facades\Http::response('<svg/>', 200, ['Content-Type' => 'image/svg+xml']),
        ]);
        $this->getJson(self::BASE.'/media/image-proxy?url='.urlencode('https://cdn.thestudentstimes.com/redirect.jpg'))
            ->assertUnprocessable();
        $this->getJson(self::BASE.'/media/image-proxy?url='.urlencode('https://cdn.thestudentstimes.com/bad.svg'))
            ->assertUnprocessable();

        // Save draft with rendered S3 key, CDN URL, and snapshot
        $draftRes = $this->postJson(self::BASE.'/posts', [
            'title' => 'Biology Carousel Draft',
            'format' => 'carousel',
            'template_id' => $this->carouselTemplate->id,
            'language_mode' => 'both',
            'items' => [[
                'slide_order' => 1,
                'slide_type' => SocialPostItem::SLIDE_QUESTION,
                'exam_question_id' => 101,
                'content_snapshot' => [
                    'question_id' => 101,
                    'question' => '<p>Which organelle is the powerhouse of the cell?</p>',
                    'question_um' => '<p>خلیے کا پاور ہاؤس کون سا آرگنیل ہے؟</p>',
                ],
                'rendered_s3_key' => $presign->json('key'),
                'rendered_cdn_url' => $presign->json('cdnUrl'),
                'width' => 1080,
                'height' => 1080,
            ]],
        ])->assertCreated();

        $draftRes->assertJsonPath('data.status', SocialPost::STATUS_DRAFT);
        $draftRes->assertJsonPath('data.items.0.rendered_s3_key', 'prod/social-media/posts/2026/12/slide-1-abc.jpg');
        $draftRes->assertJsonPath('data.items.0.rendered_cdn_url', 'https://cdn.thestudentstimes.com/prod/social-media/posts/2026/12/slide-1-abc.jpg');

        // Verify original Question Bank record remains untouched
        $this->assertSame('<p>Which organelle is the powerhouse of the cell?</p>', DB::table('exam_question_tbl')->where('id', 101)->value('question'));
    }
}
