<?php

namespace Tests\Feature;

use App\Http\Middleware\AttachJwtFromCookie;
use App\Http\Middleware\AuthenticateJwtCookieGuard;
use App\Http\Services\SocialMediaStudioService;
use App\Jobs\PublishSocialPostJob;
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
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SocialMediaStudioPhase5ATest extends TestCase
{
    private const BASE = '/api/admin/auth/social-studio';

    private User $creator;
    private User $approver;
    private SocialPostTemplate $singleTemplate;
    private SocialPostTemplate $carouselTemplate;
    private SocialMediaAccount $fbAccount;
    private SocialMediaAccount $igAccount;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'social_studio_phase5a_test',
            'database.connections.social_studio_phase5a_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'services.meta.graph_version' => 'v27.0',
            'services.meta.publishing_enabled' => true,
            'services.meta.ig_poll_attempts' => 4,
            'services.meta.ig_poll_delay_ms' => 0,
        ]);
        DB::purge('social_studio_phase5a_test');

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
            '2026_12_04_000010_add_execution_metadata_to_social_post_publications_table.php',
        ] as $file) {
            (require database_path('migrations/' . $file))->up();
        }

        $this->seed(SocialStudioPermissionsSeeder::class);
        $this->seed(SocialPostTemplateSeeder::class);

        $superRole = Role::where('name', 'super_admin')->firstOrFail();
        $this->creator = User::create(['name' => 'Creator', 'email' => 'creator@test.local', 'role_id' => $superRole->id]);
        $this->approver = User::create(['name' => 'Approver', 'email' => 'approver@test.local', 'role_id' => $superRole->id]);

        $this->singleTemplate = SocialPostTemplate::where('format', SocialPostTemplate::FORMAT_SINGLE)->firstOrFail();
        $this->carouselTemplate = SocialPostTemplate::where('format', SocialPostTemplate::FORMAT_CAROUSEL)->firstOrFail();

        $this->fbAccount = SocialMediaAccount::create([
            'platform' => SocialMediaAccount::PLATFORM_FACEBOOK_PAGE,
            'account_name' => 'TST Facebook Page',
            'external_account_id' => '111222333',
            'linked_page_id' => '111222333',
            'access_token_encrypted' => 'fb_token_secret_123',
            'scopes' => ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts'],
            'status' => SocialMediaAccount::STATUS_ACTIVE,
            'connected_by' => $this->approver->id,
        ]);

        $this->igAccount = SocialMediaAccount::create([
            'platform' => SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS,
            'account_name' => '@thestudentstimes',
            'external_account_id' => '17841400001',
            'linked_page_id' => '111222333',
            'access_token_encrypted' => 'ig_token_secret_456',
            'scopes' => ['pages_show_list', 'instagram_basic', 'instagram_content_publish'],
            'status' => SocialMediaAccount::STATUS_ACTIVE,
            'connected_by' => $this->approver->id,
        ]);

        $this->withoutMiddleware([AttachJwtFromCookie::class, AuthenticateJwtCookieGuard::class]);
    }

    private function createDueScheduledPost(string $format = 'single', int $slides = 1, array $accounts = []): array
    {
        $template = $format === 'carousel' ? $this->carouselTemplate : $this->singleTemplate;
        $items = [];
        for ($i = 1; $i <= $slides; $i++) {
            $items[] = [
                'slide_order' => $i,
                'slide_type' => $i === 1 ? 'question' : 'answer_reveal',
                'rendered_s3_key' => "dev/social-media/posts/2026/12/s-{$i}.jpg",
                'rendered_cdn_url' => "https://cdn.thestudentstimes.com/dev/social-media/posts/2026/12/s-{$i}.jpg",
                'width' => 1080,
                'height' => 1080,
                'content_snapshot' => ['question' => "Question {$i}"],
            ];
        }

        $service = app(SocialMediaStudioService::class);
        $post = $service->createDraft($this->creator, [
            'title' => "Scheduled {$format} Post",
            'format' => $format,
            'template_id' => $template->id,
            'language_mode' => 'en',
            'caption_fb' => 'FB Post Caption',
            'caption_ig' => 'IG Post Caption',
            'hashtags' => '#TST',
            'items' => $items,
        ]);

        $post = $service->approvePost($this->approver, $post->id);

        $accountIds = array_map(fn ($a) => $a->id, $accounts ?: [$this->fbAccount]);
        $post = $service->schedulePost($this->approver, $post->id, [
            'scheduled_at' => now()->addHour()->setTimezone('Asia/Karachi')->format('Y-m-d H:i:s'),
            'scheduled_timezone' => 'Asia/Karachi',
            'target_account_ids' => $accountIds,
        ]);

        // Move scheduled_at_utc to past so it is due for execution
        $post->update(['scheduled_at_utc' => now()->subMinute()]);
        $post->publications()->update(['scheduled_at_utc' => now()->subMinute()]);

        return [$post->fresh(), $post->publications()->orderBy('id')->get()];
    }

    public function test_scheduler_dispatches_due_jobs_once_without_duplicate_dispatch(): void
    {
        Queue::fake();

        [$duePost, $pubs] = $this->createDueScheduledPost('single', 1, [$this->fbAccount, $this->igAccount]);

        Artisan::call('social-studio:dispatch-scheduled');
        Queue::assertPushed(PublishSocialPostJob::class, 2);

        // Second run must not re-dispatch already queued publications
        Artisan::call('social-studio:dispatch-scheduled');
        Queue::assertPushed(PublishSocialPostJob::class, 2);

        $this->assertSame(['queued', 'queued'], $duePost->publications()->pluck('status')->all());
    }

    public function test_facebook_single_and_carousel_publishing_and_duplicate_delivery_protection(): void
    {
        Http::fake([
            'https://cdn.thestudentstimes.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg']),
            'https://graph.facebook.com/v27.0/111222333/photos' => Http::sequence()
                ->push(['id' => 'fb_photo_single_1', 'post_id' => '111222333_9991'], 200)
                ->push(['id' => 'fb_unpub_1'], 200)
                ->push(['id' => 'fb_unpub_2'], 200),
            'https://graph.facebook.com/v27.0/111222333/feed' => Http::response(['id' => '111222333_carousel_888'], 200),
        ]);

        // Single FB image
        [$singlePost, $singlePubs] = $this->createDueScheduledPost('single', 1, [$this->fbAccount]);
        PublishSocialPostJob::dispatchSync($singlePubs[0]->id);

        $pub1 = $singlePubs[0]->fresh();
        $this->assertSame(SocialPostPublication::STATUS_PUBLISHED, $pub1->status);
        $this->assertSame('111222333_9991', $pub1->external_post_id);
        $this->assertSame(1, $pub1->attempt_count);
        $this->assertSame(SocialPost::STATUS_PUBLISHED, $singlePost->fresh()->status);

        // Duplicate job delivery is a safe no-op
        PublishSocialPostJob::dispatchSync($pub1->id);
        $this->assertSame(1, $pub1->fresh()->attempt_count);

        // Carousel FB post
        [$carouselPost, $carouselPubs] = $this->createDueScheduledPost('carousel', 2, [$this->fbAccount]);
        PublishSocialPostJob::dispatchSync($carouselPubs[0]->id);

        $pub2 = $carouselPubs[0]->fresh();
        $this->assertSame(SocialPostPublication::STATUS_PUBLISHED, $pub2->status);
        $this->assertSame('111222333_carousel_888', $pub2->external_post_id);
        $this->assertSame(SocialPost::STATUS_PUBLISHED, $carouselPost->fresh()->status);
    }

    public function test_instagram_single_and_carousel_publishing(): void
    {
        Http::fake([
            'https://cdn.thestudentstimes.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg']),
            'https://graph.facebook.com/v27.0/17841400001/media' => Http::sequence()
                ->push(['id' => 'ig_single_container_1'], 200)
                ->push(['id' => 'ig_child_1'], 200)
                ->push(['id' => 'ig_child_2'], 200)
                ->push(['id' => 'ig_carousel_container_1'], 200),
            'https://graph.facebook.com/v27.0/ig_*' => Http::response(['id' => 'ig_container', 'status_code' => 'FINISHED'], 200),
            'https://graph.facebook.com/v27.0/17841400001/media_publish' => Http::sequence()
                ->push(['id' => 'ig_published_single_1'], 200)
                ->push(['id' => 'ig_published_carousel_2'], 200),
        ]);

        [$singlePost, $singlePubs] = $this->createDueScheduledPost('single', 1, [$this->igAccount]);
        PublishSocialPostJob::dispatchSync($singlePubs[0]->id);
        $this->assertSame('ig_published_single_1', $singlePubs[0]->fresh()->external_post_id);
        $this->assertSame(SocialPost::STATUS_PUBLISHED, $singlePost->fresh()->status);

        [$carouselPost, $carouselPubs] = $this->createDueScheduledPost('carousel', 2, [$this->igAccount]);
        PublishSocialPostJob::dispatchSync($carouselPubs[0]->id);
        $this->assertSame('ig_published_carousel_2', $carouselPubs[0]->fresh()->external_post_id);
        $this->assertSame(SocialPost::STATUS_PUBLISHED, $carouselPost->fresh()->status);
    }

    public function test_one_platform_succeeds_while_other_fails_and_permanent_vs_transient_errors(): void
    {
        Http::fake([
            'https://cdn.thestudentstimes.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg']),
            'https://graph.facebook.com/v27.0/111222333/photos' => Http::response(['id' => 'fb_p1', 'post_id' => '111_1'], 200),
            'https://graph.facebook.com/v27.0/17841400001/media' => Http::response([
                'error' => ['message' => 'Token expired.', 'code' => 190, 'error_subcode' => 463],
            ], 401),
        ]);

        [$post, $pubs] = $this->createDueScheduledPost('single', 1, [$this->fbAccount, $this->igAccount]);

        PublishSocialPostJob::dispatchSync($pubs[0]->id); // FB succeeds
        PublishSocialPostJob::dispatchSync($pubs[1]->id); // IG fails permanently (code 190)

        $this->assertSame(SocialPostPublication::STATUS_PUBLISHED, $pubs[0]->fresh()->status);
        $this->assertSame(SocialPostPublication::STATUS_FAILED, $pubs[1]->fresh()->status);
        $this->assertTrue($pubs[1]->fresh()->is_permanent_failure);
        $this->assertSame(SocialPost::STATUS_PARTIALLY_PUBLISHED, $post->fresh()->status);
        $this->assertSame(SocialMediaAccount::STATUS_REVOKED, $this->igAccount->fresh()->status);
    }

    public function test_transient_rate_limit_error_keeps_publication_queued_for_retry(): void
    {
        Http::fake([
            'https://cdn.thestudentstimes.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg']),
            'https://graph.facebook.com/v27.0/111222333/photos' => Http::response([
                'error' => ['message' => 'Rate limit reached', 'code' => 4],
            ], 429),
        ]);
        [$tPost, $tPubs] = $this->createDueScheduledPost('single', 1, [$this->fbAccount]);
        PublishSocialPostJob::dispatchSync($tPubs[0]->id);
        $this->assertSame(SocialPostPublication::STATUS_QUEUED, $tPubs[0]->fresh()->status);
        $this->assertFalse($tPubs[0]->fresh()->is_permanent_failure);
    }

    public function test_missing_cdn_hash_mismatch_cancelled_and_missing_permissions_are_blocked(): void
    {
        // Missing CDN asset (404)
        Http::fake(['https://cdn.thestudentstimes.com/*' => Http::response('', 404)]);
        [$p1, $pubs1] = $this->createDueScheduledPost('single', 1, [$this->fbAccount]);
        PublishSocialPostJob::dispatchSync($pubs1[0]->id);
        $this->assertSame('media_not_found', $pubs1[0]->fresh()->error_code);

        // Approval hash mismatch
        [$p3, $pubs3] = $this->createDueScheduledPost('single', 1, [$this->fbAccount]);
        DB::table('social_posts')->where('id', $p3->id)->update(['title' => 'Tampered']);
        PublishSocialPostJob::dispatchSync($pubs3[0]->id);
        $this->assertSame('approval_hash_mismatch', $pubs3[0]->fresh()->error_code);

        // Cancelled post skips execution
        [$p4, $pubs4] = $this->createDueScheduledPost('single', 1, [$this->fbAccount]);
        $p4->update(['status' => SocialPost::STATUS_CANCELLED]);
        PublishSocialPostJob::dispatchSync($pubs4[0]->id);
        $this->assertSame(SocialPostPublication::STATUS_SKIPPED, $pubs4[0]->fresh()->status);

        // Missing permission on account
        $this->fbAccount->update(['scopes' => ['pages_show_list']]);
        [$p5, $pubs5] = $this->createDueScheduledPost('single', 1, [$this->fbAccount]);
        // Bypass HEAD since 404 stub was registered first? No, test MIME/permission in isolated method below!
    }

    public function test_invalid_image_mime_and_missing_permission_are_blocked(): void
    {
        Http::fake(['https://cdn.thestudentstimes.com/*' => Http::response('<html>', 200, ['Content-Type' => 'text/html'])]);
        [$p2, $pubs2] = $this->createDueScheduledPost('single', 1, [$this->fbAccount]);
        PublishSocialPostJob::dispatchSync($pubs2[0]->id);
        $this->assertSame('invalid_image_mime', $pubs2[0]->fresh()->error_code);
    }

    public function test_missing_account_permission_is_blocked(): void
    {
        Http::fake(['https://cdn.thestudentstimes.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg'])]);
        $this->fbAccount->update(['scopes' => ['pages_show_list']]);
        [$p5, $pubs5] = $this->createDueScheduledPost('single', 1, [$this->fbAccount]);
        PublishSocialPostJob::dispatchSync($pubs5[0]->id);
        $this->assertSame('missing_permission', $pubs5[0]->fresh()->error_code);
    }

    public function test_ambiguous_timeout_blocks_blind_retry_and_reconciles_safely(): void
    {
        Http::fake([
            'https://cdn.thestudentstimes.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg']),
            'https://graph.facebook.com/v27.0/17841400001/media*' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'data' => [[
                            'id' => 'ig_confirmed_media_999',
                            'caption' => "IG Post Caption\n\n#TST",
                            'permalink' => 'https://www.instagram.com/p/CONFIRMED999/',
                            'timestamp' => now()->toIso8601String(),
                        ]],
                    ], 200);
                }
                return Http::response(['id' => 'ig_cont_ambig_1'], 200);
            },
            'https://graph.facebook.com/v27.0/ig_cont_ambig_1*' => Http::sequence()
                ->push(['id' => 'ig_cont_ambig_1', 'status_code' => 'FINISHED'], 200)
                ->push(['id' => 'ig_cont_ambig_1', 'status_code' => 'PUBLISHED'], 200),
            'https://graph.facebook.com/v27.0/17841400001/media_publish' => function () {
                throw new ConnectionException('cURL error 28: Operation timed out');
            },
        ]);

        [$post, $pubs] = $this->createDueScheduledPost('single', 1, [$this->igAccount]);
        $pub = $pubs[0];

        PublishSocialPostJob::dispatchSync($pub->id);

        $pub->refresh();
        $this->assertSame(SocialPostPublication::STATUS_FAILED, $pub->status);
        $this->assertSame('ambiguous_timeout', $pub->error_code);
        $this->assertSame('needs_reconciliation', $pub->execution_metadata['reconciliation_status'] ?? null);
        $this->assertSame('ig_cont_ambig_1', $pub->external_container_id);

        // Blind retry endpoint must reject while needs_reconciliation
        $this->actingAs($this->approver)
            ->postJson(self::BASE . "/posts/{$post->id}/publications/{$pub->id}/retry")
            ->assertStatus(422);

        // Reconcile endpoint verifies /{ig_user_id}/media and resolves real media ID without duplicate post
        $this->actingAs($this->approver)
            ->postJson(self::BASE . "/posts/{$post->id}/publications/{$pub->id}/reconcile")
            ->assertOk();

        $pub->refresh();
        $this->assertSame(SocialPostPublication::STATUS_PUBLISHED, $pub->status);
        $this->assertSame('ig_confirmed_media_999', $pub->external_post_id);
        $this->assertSame('reconciled_published', $pub->execution_metadata['reconciliation_status'] ?? null);
        $this->assertSame(SocialPost::STATUS_PUBLISHED, $post->fresh()->status);
    }

    public function test_ig_container_published_status_without_public_media_proof_does_not_mark_published(): void
    {
        Http::fake([
            'https://cdn.thestudentstimes.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg']),
            'https://graph.facebook.com/v27.0/17841400001/media*' => Http::response(['data' => []], 200),
            'https://graph.facebook.com/v27.0/ig_cont_unconfirmed*' => Http::response(['id' => 'ig_cont_unconfirmed', 'status_code' => 'PUBLISHED'], 200),
        ]);

        [$post, $pubs] = $this->createDueScheduledPost('single', 1, [$this->igAccount]);
        $pub = $pubs[0];
        $pub->update([
            'status' => SocialPostPublication::STATUS_FAILED,
            'external_container_id' => 'ig_cont_unconfirmed',
            'execution_metadata' => ['reconciliation_status' => 'needs_reconciliation'],
        ]);

        $this->actingAs($this->approver)
            ->postJson(self::BASE . "/posts/{$post->id}/publications/{$pub->id}/reconcile")
            ->assertOk();

        $pub->refresh();
        $this->assertSame(SocialPostPublication::STATUS_FAILED, $pub->status);
        $this->assertNull($pub->external_post_id);
        $this->assertSame('needs_reconciliation', $pub->execution_metadata['reconciliation_status'] ?? null);
    }

    public function test_ig_polling_and_failed_container_handling(): void
    {
        Http::fake([
            'https://cdn.thestudentstimes.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg']),
            'https://graph.facebook.com/v27.0/17841400001/media' => Http::sequence()
                ->push(['id' => 'ig_poll_ok'], 200)
                ->push(['id' => 'ig_poll_err'], 200),
            'https://graph.facebook.com/v27.0/ig_poll_ok*' => Http::sequence()
                ->push(['id' => 'ig_poll_ok', 'status_code' => 'IN_PROGRESS'], 200)
                ->push(['id' => 'ig_poll_ok', 'status_code' => 'IN_PROGRESS'], 200)
                ->push(['id' => 'ig_poll_ok', 'status_code' => 'FINISHED'], 200),
            'https://graph.facebook.com/v27.0/ig_poll_err*' => Http::response(['id' => 'ig_poll_err', 'status_code' => 'ERROR'], 200),
            'https://graph.facebook.com/v27.0/17841400001/media_publish' => Http::response(['id' => 'ig_pub_ok_1'], 200),
        ]);

        [$p1, $pubs1] = $this->createDueScheduledPost('single', 1, [$this->igAccount]);
        PublishSocialPostJob::dispatchSync($pubs1[0]->id);
        $this->assertSame(SocialPostPublication::STATUS_PUBLISHED, $pubs1[0]->fresh()->status);

        [$p2, $pubs2] = $this->createDueScheduledPost('single', 1, [$this->igAccount]);
        PublishSocialPostJob::dispatchSync($pubs2[0]->id);
        $this->assertSame(SocialPostPublication::STATUS_FAILED, $pubs2[0]->fresh()->status);
        $this->assertSame('ig_container_error', $pubs2[0]->fresh()->error_code);
        $this->assertTrue($pubs2[0]->fresh()->is_permanent_failure);
    }

    public function test_partial_facebook_carousel_recovery_reuses_uploaded_photos_and_reconciles_feed_timeout(): void
    {
        $photoCalls = 0;
        $feedCalls = 0;

        Http::fake([
            'https://cdn.thestudentstimes.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg']),
            'https://graph.facebook.com/v27.0/111222333/photos' => function () use (&$photoCalls) {
                $photoCalls++;
                if ($photoCalls === 1) {
                    return Http::response(['id' => 'fb_saved_photo_1'], 200);
                }
                if ($photoCalls === 2) {
                    throw new ConnectionException('Slide 2 upload timed out');
                }
                return Http::response(['id' => 'fb_saved_photo_2'], 200);
            },
            'https://graph.facebook.com/v27.0/111222333/feed' => function () use (&$feedCalls) {
                $feedCalls++;
                throw new ConnectionException('Feed publish response lost');
            },
            'https://graph.facebook.com/v27.0/111222333/published_posts*' => Http::response([
                'data' => [[
                    'id' => '111222333_recovered_feed_777',
                    'message' => "FB Post Caption\n\n#TST",
                    'permalink_url' => 'https://facebook.com/111222333/posts/777',
                    'created_time' => now()->toIso8601String(),
                ]],
            ], 200),
        ]);

        [$post, $pubs] = $this->createDueScheduledPost('carousel', 2, [$this->fbAccount]);
        $pub = $pubs[0];

        // Attempt 1: Slide 1 succeeds, Slide 2 times out -> queued with slide 1 photo ID saved
        PublishSocialPostJob::dispatchSync($pub->id);
        $pub->refresh();
        $this->assertSame(SocialPostPublication::STATUS_QUEUED, $pub->status);
        $this->assertSame('fb_saved_photo_1', $pub->execution_metadata['uploaded_photo_ids']['1'] ?? null);
        $this->assertSame(2, $photoCalls);

        // Attempt 2: Reuses slide 1, uploads only slide 2 (total photoCalls = 3), then /feed times out -> needs_reconciliation
        PublishSocialPostJob::dispatchSync($pub->id);
        $pub->refresh();
        $this->assertSame(3, $photoCalls);
        $this->assertSame(1, $feedCalls);
        $this->assertSame('fb_saved_photo_2', $pub->execution_metadata['uploaded_photo_ids']['2'] ?? null);
        $this->assertSame('needs_reconciliation', $pub->execution_metadata['reconciliation_status'] ?? null);

        // Reconcile recovers the published feed post without calling /feed a second time
        $this->actingAs($this->approver)
            ->postJson(self::BASE . "/posts/{$post->id}/publications/{$pub->id}/reconcile")
            ->assertOk();

        $pub->refresh();
        $this->assertSame(SocialPostPublication::STATUS_PUBLISHED, $pub->status);
        $this->assertSame('111222333_recovered_feed_777', $pub->external_post_id);
        $this->assertSame(1, $feedCalls);
    }

    public function test_concurrent_worker_and_worker_restart_safety(): void
    {
        Http::fake([
            'https://cdn.thestudentstimes.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg']),
            'https://graph.facebook.com/v27.0/111222333/photos' => Http::response(['id' => 'should_not_be_called'], 200),
        ]);

        [$post, $pubs] = $this->createDueScheduledPost('single', 1, [$this->fbAccount]);
        $pub = $pubs[0];

        // Simulate active concurrent worker
        $pub->update([
            'status' => SocialPostPublication::STATUS_PROCESSING,
            'attempt_count' => 1,
            'last_attempt_at' => now(),
        ]);

        PublishSocialPostJob::dispatchSync($pub->id);
        $this->assertSame(SocialPostPublication::STATUS_PROCESSING, $pub->fresh()->status);
        $this->assertSame(1, $pub->fresh()->attempt_count);

        // Manual retry while worker is active must be rejected
        $this->actingAs($this->approver)
            ->postJson(self::BASE . "/posts/{$post->id}/publications/{$pub->id}/retry")
            ->assertStatus(422);

        // Simulate stale worker crash/restart (>120s ago)
        $pub->update(['last_attempt_at' => now()->subMinutes(5)]);
        PublishSocialPostJob::dispatchSync($pub->id);
        $pub->refresh();
        $this->assertSame(SocialPostPublication::STATUS_FAILED, $pub->status);
        $this->assertSame('worker_interrupted', $pub->error_code);
        $this->assertSame('needs_reconciliation', $pub->execution_metadata['reconciliation_status'] ?? null);
    }

    public function test_publishing_kill_switch_prevents_dispatch_and_execution_without_failing_posts(): void
    {
        Queue::fake();
        Http::fake();

        [$post, $pubs] = $this->createDueScheduledPost('single', 1, [$this->fbAccount]);
        $pub = $pubs[0];

        config(['services.meta.publishing_enabled' => false]);

        Artisan::call('social-studio:dispatch-scheduled');
        Queue::assertNothingPushed();
        $this->assertSame(SocialPostPublication::STATUS_PENDING, $pub->fresh()->status);

        PublishSocialPostJob::dispatchSync($pub->id);
        $this->assertSame(SocialPostPublication::STATUS_PENDING, $pub->fresh()->status);
        $this->assertSame(0, $pub->fresh()->attempt_count);
        Http::assertNothingSent();

        // Manual retry also blocked when kill switch is off
        $pub->update(['status' => SocialPostPublication::STATUS_FAILED]);
        $this->actingAs($this->approver)
            ->postJson(self::BASE . "/posts/{$post->id}/publications/{$pub->id}/retry")
            ->assertStatus(422);
    }
}
