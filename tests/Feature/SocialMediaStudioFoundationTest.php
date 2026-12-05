<?php

namespace Tests\Feature;

use App\Http\Middleware\AttachJwtFromCookie;
use App\Http\Middleware\AuthenticateJwtCookieGuard;
use App\Models\AdminActivityLog;
use App\Models\ExamQuestion;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SocialMediaAccount;
use App\Models\SocialPost;
use App\Models\SocialPostItem;
use App\Models\SocialPostPublication;
use App\Models\SocialPostTemplate;
use App\Models\User;
use Database\Seeders\SocialPostTemplateSeeder;
use Database\Seeders\SocialStudioPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SocialMediaStudioFoundationTest extends TestCase
{
    private const BASE = '/api/admin/auth/social-studio';

    private User $superAdmin;

    private User $creatorUser;

    private User $approverUser;

    private User $noPermUser;

    private SocialPostTemplate $singleTemplate;

    private SocialMediaAccount $fbAccount;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'social_studio_test',
            'database.connections.social_studio_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('social_studio_test');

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
        Schema::create('exam_question_tbl', function (Blueprint $table) {
            $table->id();
            $table->text('question')->nullable();
            $table->timestamps();
        });
        Schema::create('question_scenario_groups_tbl', function (Blueprint $table) {
            $table->id();
            $table->text('scenario_text')->nullable();
            $table->timestamps();
        });
        Schema::create('admin_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_user_id')->nullable();
            $table->string('action')->nullable();
            $table->string('module')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->nullable();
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

        $superRole = Role::where('name', 'super_admin')->firstOrFail();
        $creatorRole = Role::create(['name' => 'social_creator']);
        $approverRole = Role::create(['name' => 'social_approver']);
        $viewerRole = Role::create(['name' => 'plain_viewer']);

        $creatorRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view', 'social-studio.create', 'social-studio.update', 'social-studio.approve'])->pluck('id')
        );
        $approverRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view', 'social-studio.approve'])->pluck('id')
        );

        $this->superAdmin = User::create(['name' => 'Super Admin', 'email' => 'super@test.local', 'role_id' => $superRole->id]);
        $this->creatorUser = User::create(['name' => 'Creator', 'email' => 'creator@test.local', 'role_id' => $creatorRole->id]);
        $this->approverUser = User::create(['name' => 'Approver', 'email' => 'approver@test.local', 'role_id' => $approverRole->id]);
        $this->noPermUser = User::create(['name' => 'No Perm', 'email' => 'viewer@test.local', 'role_id' => $viewerRole->id]);

        $this->singleTemplate = SocialPostTemplate::where('format', SocialPostTemplate::FORMAT_SINGLE)->firstOrFail();
        $this->fbAccount = SocialMediaAccount::create([
            'platform' => SocialMediaAccount::PLATFORM_FACEBOOK_PAGE,
            'account_name' => 'TST Official Page',
            'external_account_id' => 'fb_page_12345',
            'access_token_encrypted' => 'super-secret-meta-token-xyz',
            'token_type' => 'page',
            'status' => SocialMediaAccount::STATUS_ACTIVE,
            'connected_by' => $this->superAdmin->id,
        ]);

        DB::table('exam_question_tbl')->insert([
            'id' => 1,
            'question' => 'What is the SI unit of force?',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withoutMiddleware([AttachJwtFromCookie::class, AuthenticateJwtCookieGuard::class]);
        $this->actingAs($this->superAdmin, 'api');
    }

    public function test_migrations_can_roll_back_cleanly(): void
    {
        foreach ([
            '2026_12_04_000005_create_social_post_publications_table.php',
            '2026_12_04_000004_create_social_post_items_table.php',
            '2026_12_04_000003_create_social_posts_table.php',
            '2026_12_04_000002_create_social_post_templates_table.php',
            '2026_12_04_000001_create_social_media_accounts_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->down();
        }

        $this->assertFalse(Schema::hasTable('social_post_publications'));
        $this->assertFalse(Schema::hasTable('social_post_items'));
        $this->assertFalse(Schema::hasTable('social_posts'));
        $this->assertFalse(Schema::hasTable('social_post_templates'));
        $this->assertFalse(Schema::hasTable('social_media_accounts'));
    }

    public function test_unauthenticated_and_unauthorized_users_are_blocked(): void
    {
        $this->withMiddleware([AttachJwtFromCookie::class, AuthenticateJwtCookieGuard::class]);
        $this->getJson(self::BASE.'/posts')->assertUnauthorized();

        $this->withoutMiddleware([AttachJwtFromCookie::class, AuthenticateJwtCookieGuard::class]);
        $this->actingAs($this->noPermUser, 'api');

        $this->getJson(self::BASE.'/posts')->assertForbidden();
        $this->getJson(self::BASE.'/templates')->assertForbidden();
        $this->getJson(self::BASE.'/accounts')->assertForbidden();
        $this->postJson(self::BASE.'/posts', [])->assertForbidden();
    }

    public function test_token_is_encrypted_at_rest_and_never_serialized(): void
    {
        $rawToken = DB::table('social_media_accounts')->where('id', $this->fbAccount->id)->value('access_token_encrypted');
        $this->assertNotSame('super-secret-meta-token-xyz', $rawToken);
        $this->assertSame('super-secret-meta-token-xyz', $this->fbAccount->fresh()->access_token_encrypted);

        $response = $this->getJson(self::BASE.'/accounts')->assertOk();
        $response->assertJsonPath('data.0.has_token', true);
        $response->assertJsonMissingPath('data.0.access_token_encrypted');
        $this->assertStringNotContainsString('super-secret-meta-token-xyz', $response->getContent());
    }

    public function test_draft_persistence_snapshot_independence_and_activity_logging(): void
    {
        $this->actingAs($this->creatorUser, 'api');

        $payload = [
            'title' => 'Force Unit MCQ Draft',
            'format' => 'single',
            'template_id' => $this->singleTemplate->id,
            'language_mode' => 'en',
            'caption_fb' => 'Test your Physics basics!',
            'caption_ig' => 'Test your Physics basics! #TST',
            'hashtags' => '#Physics #TST',
            'scheduled_at' => '2026-12-10 14:30:00',
            'scheduled_timezone' => 'Asia/Karachi',
            'target_account_ids' => [$this->fbAccount->id],
            'items' => [[
                'slide_order' => 1,
                'slide_type' => 'question',
                'exam_question_id' => 1,
                'content_snapshot' => [
                    'question' => 'What is the SI unit of force?',
                    'options' => ['Newton', 'Joule'],
                ],
            ]],
        ];

        $res = $this->postJson(self::BASE.'/posts', $payload)->assertCreated();
        $postId = $res->json('data.id');

        $res->assertJsonPath('data.status', SocialPost::STATUS_DRAFT);
        $res->assertJsonPath('data.created_by', $this->creatorUser->id);
        $res->assertJsonPath('data.items.0.exam_question_id', 1);
        $res->assertJsonPath('data.publications.0.platform', 'facebook');
        $this->assertStringNotContainsString('super-secret-meta-token-xyz', $res->getContent());

        // Verify Asia/Karachi 14:30 converted to 09:30 UTC
        $post = SocialPost::with(['items', 'publications', 'template', 'creator'])->findOrFail($postId);
        $this->assertSame('2026-12-10 09:30:00', $post->scheduled_at_utc->copy()->utc()->format('Y-m-d H:i:s'));

        // Modifying Question Bank afterward does not alter the saved snapshot
        DB::table('exam_question_tbl')->where('id', 1)->update(['question' => 'Edited question in bank']);
        $this->assertSame('What is the SI unit of force?', $post->fresh()->items->first()->content_snapshot['question']);

        // Update draft
        $this->putJson(self::BASE."/posts/{$postId}", ['title' => 'Updated Force MCQ Draft'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Updated Force MCQ Draft');

        // Verify AdminActivityLog recorded mutations
        $this->assertGreaterThanOrEqual(2, AdminActivityLog::where('admin_user_id', $this->creatorUser->id)->count());
    }

    public function test_independent_approval_and_publication_uniqueness(): void
    {
        $this->actingAs($this->creatorUser, 'api');
        $postId = $this->postJson(self::BASE.'/posts', [
            'title' => 'Approval Flow Post',
            'format' => 'single',
            'template_id' => $this->singleTemplate->id,
            'target_account_ids' => [$this->fbAccount->id],
            'items' => [[
                'slide_order' => 1,
                'slide_type' => 'question',
                'exam_question_id' => 1,
                'rendered_s3_key' => 'dev/social-media/posts/2026/12/approval-flow.jpg',
                'rendered_cdn_url' => 'https://cdn.thestudentstimes.com/dev/social-media/posts/2026/12/approval-flow.jpg',
                'content_snapshot' => ['question' => 'What is the SI unit of force?'],
            ]],
        ])->assertCreated()->json('data.id');

        // Creator cannot approve their own post even if role has social-studio.approve
        $this->postJson(self::BASE."/posts/{$postId}/approve")->assertForbidden();

        // Different approver can approve
        $this->actingAs($this->approverUser, 'api');
        $this->postJson(self::BASE."/posts/{$postId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', SocialPost::STATUS_APPROVED)
            ->assertJsonPath('data.approved_by', $this->approverUser->id);

        // Unique constraint prevents duplicate publication per (post, account)
        $this->expectException(QueryException::class);
        SocialPostPublication::create([
            'social_post_id' => $postId,
            'social_media_account_id' => $this->fbAccount->id,
            'platform' => 'facebook',
            'idempotency_key' => 'duplicate-attempt-key',
            'status' => 'pending',
        ]);
    }
}
