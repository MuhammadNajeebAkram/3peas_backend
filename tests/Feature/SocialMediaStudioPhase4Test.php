<?php

namespace Tests\Feature;

use App\Http\Middleware\AttachJwtFromCookie;
use App\Http\Middleware\AuthenticateJwtCookieGuard;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SocialMediaAccount;
use App\Models\SocialPost;
use App\Models\SocialPostPublication;
use App\Models\SocialPostStatusLog;
use App\Models\SocialPostTemplate;
use App\Models\User;
use Database\Seeders\SocialPostTemplateSeeder;
use Database\Seeders\SocialStudioPermissionsSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SocialMediaStudioPhase4Test extends TestCase
{
    private const BASE = '/api/admin/auth/social-studio';

    private User $creator;
    private User $approver;
    private User $scheduler;
    private User $viewerOnly;
    private SocialPostTemplate $singleTemplate;
    private SocialPostTemplate $carouselTemplate;
    private SocialMediaAccount $fbAccount;
    private SocialMediaAccount $igAccount;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'social_studio_phase4_test',
            'database.connections.social_studio_phase4_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('social_studio_phase4_test');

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
            (require database_path('migrations/' . $file))->up();
        }

        $this->seed(SocialStudioPermissionsSeeder::class);
        $this->seed(SocialPostTemplateSeeder::class);

        $creatorRole = Role::create(['name' => 'creator_role']);
        $approverRole = Role::create(['name' => 'approver_role']);
        $schedulerRole = Role::create(['name' => 'scheduler_role']);
        $viewerRole = Role::create(['name' => 'viewer_role']);

        // Give creator approve perm as well to verify backend blocks self-approval even when role has perm
        $creatorRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view', 'social-studio.create', 'social-studio.update', 'social-studio.approve'])->pluck('id')
        );
        $approverRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view', 'social-studio.approve'])->pluck('id')
        );
        $schedulerRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view', 'social-studio.schedule'])->pluck('id')
        );
        $viewerRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view'])->pluck('id')
        );

        $this->creator = User::create(['name' => 'Creator', 'email' => 'creator@test.local', 'role_id' => $creatorRole->id]);
        $this->approver = User::create(['name' => 'Approver', 'email' => 'approver@test.local', 'role_id' => $approverRole->id]);
        $this->scheduler = User::create(['name' => 'Scheduler', 'email' => 'scheduler@test.local', 'role_id' => $schedulerRole->id]);
        $this->viewerOnly = User::create(['name' => 'Viewer', 'email' => 'viewer@test.local', 'role_id' => $viewerRole->id]);

        $this->singleTemplate = SocialPostTemplate::where('format', SocialPostTemplate::FORMAT_SINGLE)->firstOrFail();
        $this->carouselTemplate = SocialPostTemplate::where('format', SocialPostTemplate::FORMAT_CAROUSEL)->firstOrFail();

        $this->fbAccount = SocialMediaAccount::create([
            'platform' => SocialMediaAccount::PLATFORM_FACEBOOK_PAGE,
            'account_name' => 'TST Facebook Page',
            'external_account_id' => '111222333',
            'linked_page_id' => '111222333',
            'access_token_encrypted' => 'fb_secret_token',
            'status' => SocialMediaAccount::STATUS_ACTIVE,
            'connected_by' => $this->approver->id,
        ]);

        $this->igAccount = SocialMediaAccount::create([
            'platform' => SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS,
            'account_name' => '@thestudentstimes',
            'external_account_id' => '17841400001',
            'linked_page_id' => '111222333',
            'access_token_encrypted' => 'ig_secret_token',
            'status' => SocialMediaAccount::STATUS_ACTIVE,
            'connected_by' => $this->approver->id,
        ]);

        $this->withoutMiddleware([AttachJwtFromCookie::class, AuthenticateJwtCookieGuard::class]);
    }

    private function createValidDraft(array $overrides = []): SocialPost
    {
        $payload = array_merge([
            'title' => 'Phase 4 Biology MCQ',
            'format' => 'single',
            'template_id' => $this->singleTemplate->id,
            'language_mode' => 'en',
            'caption_fb' => 'FB Caption',
            'caption_ig' => 'IG Caption',
            'hashtags' => '#TST',
            'items' => [[
                'slide_order' => 1,
                'slide_type' => 'question',
                'rendered_s3_key' => 'dev/social-media/posts/2026/12/slide-1.jpg',
                'rendered_cdn_url' => 'https://cdn.thestudentstimes.com/dev/social-media/posts/2026/12/slide-1.jpg',
                'content_snapshot' => ['question' => 'What is ATP?'],
            ]],
        ], $overrides);

        $res = $this->actingAs($this->creator)->postJson(self::BASE . '/posts', $payload)->assertCreated();
        return SocialPost::findOrFail($res->json('data.id'));
    }

    public function test_approval_rbac_self_approval_block_rejection_reason_and_edit_invalidation(): void
    {
        $post = $this->createValidDraft();

        // Submit for approval
        $this->actingAs($this->creator)
            ->postJson(self::BASE . "/posts/{$post->id}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', SocialPost::STATUS_PENDING_APPROVAL)
            ->assertJsonPath('data.submitted_by', $this->creator->id);

        // Unauthorized viewer cannot approve or reject
        $this->actingAs($this->viewerOnly)->postJson(self::BASE . "/posts/{$post->id}/approve")->assertForbidden();
        $this->actingAs($this->viewerOnly)->postJson(self::BASE . "/posts/{$post->id}/reject", ['rejection_reason' => 'No'])->assertForbidden();

        // Creator cannot approve or reject own post
        $this->actingAs($this->creator)->postJson(self::BASE . "/posts/{$post->id}/approve")->assertForbidden();
        $this->actingAs($this->creator)->postJson(self::BASE . "/posts/{$post->id}/reject", ['rejection_reason' => 'Self'])->assertForbidden();

        // Rejection requires a reason
        $this->actingAs($this->approver)
            ->postJson(self::BASE . "/posts/{$post->id}/reject", ['rejection_reason' => ''])
            ->assertStatus(422);

        // Independent approver rejects with reason
        $this->actingAs($this->approver)
            ->postJson(self::BASE . "/posts/{$post->id}/reject", ['rejection_reason' => 'Fix Urdu alignment'])
            ->assertOk()
            ->assertJsonPath('data.status', SocialPost::STATUS_REJECTED)
            ->assertJsonPath('data.rejection_reason', 'Fix Urdu alignment');

        // Resubmit & approve
        $this->actingAs($this->creator)->postJson(self::BASE . "/posts/{$post->id}/submit")->assertOk();
        $approved = $this->actingAs($this->approver)
            ->postJson(self::BASE . "/posts/{$post->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', SocialPost::STATUS_APPROVED)
            ->assertJsonPath('data.approved_by', $this->approver->id);

        $this->assertNotEmpty($approved->json('data.approved_content_hash'));

        // Editing approved content invalidates approval and requires re-approval
        $this->actingAs($this->creator)
            ->putJson(self::BASE . "/posts/{$post->id}", ['title' => 'Edited After Approval'])
            ->assertOk()
            ->assertJsonPath('data.status', SocialPost::STATUS_DRAFT)
            ->assertJsonPath('data.approved_by', null);

        // Cannot schedule reverted draft
        $this->actingAs($this->scheduler)
            ->postJson(self::BASE . "/posts/{$post->id}/schedule", [
                'scheduled_at' => now()->addDays(2)->format('Y-m-d H:i:s'),
                'scheduled_timezone' => 'Asia/Karachi',
                'target_account_ids' => [$this->fbAccount->id],
            ])
            ->assertStatus(422);

        // Verify audit history recorded transitions
        $actions = SocialPostStatusLog::where('social_post_id', $post->id)->pluck('action')->all();
        $this->assertContains('created', $actions);
        $this->assertContains('submitted_for_approval', $actions);
        $this->assertContains('rejected', $actions);
        $this->assertContains('approved', $actions);
        $this->assertContains('approval_invalidated_on_edit', $actions);
    }

    public function test_scheduling_validation_timezone_utc_conversion_dual_platforms_reschedule_and_cancel(): void
    {
        $post = $this->createValidDraft();

        // Cannot schedule unapproved draft
        $this->actingAs($this->scheduler)
            ->postJson(self::BASE . "/posts/{$post->id}/schedule", [
                'scheduled_at' => '2027-01-15 19:00:00',
                'scheduled_timezone' => 'Asia/Karachi',
                'target_account_ids' => [$this->fbAccount->id],
            ])
            ->assertStatus(422);

        // Approve
        $this->actingAs($this->approver)->postJson(self::BASE . "/posts/{$post->id}/approve")->assertOk();

        // Unauthorized viewer cannot schedule
        $this->actingAs($this->viewerOnly)
            ->postJson(self::BASE . "/posts/{$post->id}/schedule", [
                'scheduled_at' => '2027-01-15 19:00:00',
                'scheduled_timezone' => 'Asia/Karachi',
                'target_account_ids' => [$this->fbAccount->id],
            ])
            ->assertForbidden();

        // Disconnected / revoked account prevents scheduling
        $revokedAcc = SocialMediaAccount::create([
            'platform' => SocialMediaAccount::PLATFORM_FACEBOOK_PAGE,
            'account_name' => 'Revoked Page',
            'external_account_id' => '999888777',
            'access_token_encrypted' => null,
            'status' => SocialMediaAccount::STATUS_REVOKED,
        ]);

        $this->actingAs($this->scheduler)
            ->postJson(self::BASE . "/posts/{$post->id}/schedule", [
                'scheduled_at' => '2027-01-15 19:00:00',
                'scheduled_timezone' => 'Asia/Karachi',
                'target_account_ids' => [$revokedAcc->id],
            ])
            ->assertStatus(422);

        // Schedule to both Facebook & Instagram in Asia/Karachi (19:00 PKT = 14:00 UTC)
        $schedRes = $this->actingAs($this->scheduler)
            ->postJson(self::BASE . "/posts/{$post->id}/schedule", [
                'scheduled_at' => '2027-01-15 19:00:00',
                'scheduled_timezone' => 'Asia/Karachi',
                'target_account_ids' => [$this->fbAccount->id, $this->igAccount->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', SocialPost::STATUS_SCHEDULED)
            ->assertJsonPath('data.scheduled_timezone', 'Asia/Karachi');

        $post->refresh();
        $this->assertSame('2027-01-15 14:00:00', $post->scheduled_at_utc->copy()->utc()->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('+05:00', (string) $schedRes->json('data.scheduled_at_local'));

        // Separate FB & IG publication records created with pending status (never published)
        $pubs = SocialPostPublication::where('social_post_id', $post->id)->orderBy('platform')->get();
        $this->assertCount(2, $pubs);
        $this->assertSame(['facebook', 'instagram'], $pubs->pluck('platform')->all());
        $this->assertSame(['pending', 'pending'], $pubs->pluck('status')->all());
        $this->assertNotSame($pubs[0]->idempotency_key, $pubs[1]->idempotency_key);

        // Duplicate scheduling prevented
        $this->actingAs($this->scheduler)
            ->postJson(self::BASE . "/posts/{$post->id}/schedule", [
                'scheduled_at' => '2027-01-16 19:00:00',
                'scheduled_timezone' => 'Asia/Karachi',
                'target_account_ids' => [$this->fbAccount->id],
            ])
            ->assertStatus(422);

        // Reschedule updates both post and pending publications
        $this->actingAs($this->scheduler)
            ->postJson(self::BASE . "/posts/{$post->id}/reschedule", [
                'scheduled_at' => '2027-01-20 20:00:00',
                'scheduled_timezone' => 'Asia/Karachi',
            ])
            ->assertOk();

        $post->refresh();
        $this->assertSame('2027-01-20 15:00:00', $post->scheduled_at_utc->copy()->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(
            '2027-01-20 15:00:00',
            SocialPostPublication::where('social_post_id', $post->id)->first()->scheduled_at_utc->copy()->utc()->format('Y-m-d H:i:s')
        );

        // Cancel scheduled post before publication
        $this->actingAs($this->scheduler)
            ->postJson(self::BASE . "/posts/{$post->id}/cancel", ['reason' => 'Postponed exam series'])
            ->assertOk()
            ->assertJsonPath('data.status', SocialPost::STATUS_CANCELLED)
            ->assertJsonPath('data.cancelled_by', $this->scheduler->id);

        $this->assertSame(
            ['skipped', 'skipped'],
            SocialPostPublication::where('social_post_id', $post->id)->pluck('status')->all()
        );
    }

    public function test_invalid_media_and_post_approval_tampering_are_blocked(): void
    {
        // Draft with missing CDN URL cannot be approved
        $badMediaDraft = $this->createValidDraft([
            'items' => [[
                'slide_order' => 1,
                'slide_type' => 'question',
                'rendered_s3_key' => null,
                'rendered_cdn_url' => null,
                'content_snapshot' => ['question' => 'No image'],
            ]],
        ]);

        $this->actingAs($this->approver)
            ->postJson(self::BASE . "/posts/{$badMediaDraft->id}/approve")
            ->assertStatus(422);

        // Content hash mismatch blocks scheduling
        $goodDraft = $this->createValidDraft();
        $this->actingAs($this->approver)->postJson(self::BASE . "/posts/{$goodDraft->id}/approve")->assertOk();

        DB::table('social_posts')->where('id', $goodDraft->id)->update(['title' => 'Silently Tampered Title']);

        $this->actingAs($this->scheduler)
            ->postJson(self::BASE . "/posts/{$goodDraft->id}/schedule", [
                'scheduled_at' => '2027-02-01 12:00:00',
                'scheduled_timezone' => 'Asia/Karachi',
                'target_account_ids' => [$this->fbAccount->id],
            ])
            ->assertStatus(422);
    }

    public function test_schedule_preserves_exact_time_when_app_timezone_is_asia_karachi(): void
    {
        $prevTz = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Karachi']);
        date_default_timezone_set('Asia/Karachi');

        try {
            $post = $this->createValidDraft();
            $this->actingAs($this->approver)->postJson(self::BASE . "/posts/{$post->id}/approve")->assertOk();

            $res = $this->actingAs($this->scheduler)
                ->postJson(self::BASE . "/posts/{$post->id}/schedule", [
                    'scheduled_at' => '2027-03-10 21:05:00',
                    'scheduled_timezone' => 'Asia/Karachi',
                    'target_account_ids' => [$this->fbAccount->id],
                ])
                ->assertOk();

            $this->assertSame('2027-03-10T21:05:00+05:00', $res->json('data.scheduled_at_local'));
            $this->assertSame('2027-03-10T16:05:00.000000Z', $res->json('data.scheduled_at_utc'));
        } finally {
            config(['app.timezone' => $prevTz]);
            date_default_timezone_set($prevTz);
        }
    }
}
