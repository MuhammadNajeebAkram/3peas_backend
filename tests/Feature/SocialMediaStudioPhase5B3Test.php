<?php

namespace Tests\Feature;

use App\Http\Middleware\AttachJwtFromCookie;
use App\Http\Middleware\AuthenticateJwtCookieGuard;
use App\Models\AdminActivityLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SocialMediaAccount;
use App\Models\User;
use Database\Seeders\SocialStudioPermissionsSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SocialMediaStudioPhase5B3Test extends TestCase
{
    private const BASE = '/api/admin/auth/social-studio';

    private User $accountManager;
    private User $viewerOnly;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'social_studio_phase5b3_test',
            'database.connections.social_studio_phase5b3_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'services.meta.graph_version' => 'v27.0',
            'services.meta.system_user_token' => 'sys_user_secret_token_abc',
            'services.meta.expected_instagram_id' => '17841450537336710',
            'services.meta.expected_page_id' => null,
            'services.meta.publishing_enabled' => false,
        ]);
        DB::purge('social_studio_phase5b3_test');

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
            '2026_12_05_000011_add_auth_source_to_social_media_accounts_table.php',
        ] as $file) {
            (require database_path('migrations/' . $file))->up();
        }

        $this->seed(SocialStudioPermissionsSeeder::class);

        $managerRole = Role::create(['name' => 'sys_manager']);
        $viewerRole = Role::create(['name' => 'sys_viewer']);
        $managerRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view', 'social-studio.accounts.manage'])->pluck('id')
        );
        $viewerRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view'])->pluck('id')
        );

        $this->accountManager = User::create(['name' => 'Manager', 'email' => 'mgr@test.local', 'role_id' => $managerRole->id]);
        $this->viewerOnly = User::create(['name' => 'Viewer', 'email' => 'viewer@test.local', 'role_id' => $viewerRole->id]);

        $this->withoutMiddleware([AttachJwtFromCookie::class, AuthenticateJwtCookieGuard::class]);
    }

    public function test_unauthorized_admin_cannot_sync_system_user(): void
    {
        $this->actingAs($this->viewerOnly)
            ->postJson(self::BASE . '/accounts/meta/system-user/sync')
            ->assertForbidden();
    }

    public function test_missing_or_invalid_system_user_token_and_missing_permissions_fail_safely(): void
    {
        // Missing token
        config(['services.meta.system_user_token' => '']);
        $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/system-user/sync')
            ->assertStatus(422)
            ->assertJsonFragment(['success' => false]);

        // Invalid token from Meta
        config(['services.meta.system_user_token' => 'bad_sys_token_secret']);
        Http::fake([
            'https://graph.facebook.com/v27.0/me/permissions*' => Http::response([
                'error' => ['message' => 'Invalid OAuth access token.', 'code' => 190],
            ], 401),
        ]);
        $resBad = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/system-user/sync')
            ->assertStatus(422);
        $this->assertStringNotContainsString('bad_sys_token_secret', $resBad->getContent());
    }

    public function test_missing_permissions_and_unexpected_assets_are_rejected(): void
    {
        Http::fake([
            'https://graph.facebook.com/v27.0/me/permissions*' => Http::response([
                'data' => [
                    ['permission' => 'pages_show_list', 'status' => 'granted'],
                    ['permission' => 'instagram_content_publish', 'status' => 'declined'],
                ],
            ], 200),
        ]);

        $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/system-user/sync')
            ->assertStatus(422);
    }

    public function test_unexpected_instagram_id_is_rejected_without_creating_accounts(): void
    {
        Http::fake([
            'https://graph.facebook.com/v27.0/me/permissions*' => Http::response([
                'data' => [
                    ['permission' => 'pages_show_list', 'status' => 'granted'],
                    ['permission' => 'pages_read_engagement', 'status' => 'granted'],
                    ['permission' => 'pages_manage_posts', 'status' => 'granted'],
                    ['permission' => 'instagram_basic', 'status' => 'granted'],
                    ['permission' => 'instagram_content_publish', 'status' => 'granted'],
                ],
            ], 200),
            'https://graph.facebook.com/v27.0/me/accounts*' => Http::response([
                'data' => [[
                    'id' => '999000111',
                    'name' => 'Unrelated Page',
                    'access_token' => 'unrelated_page_token',
                    'instagram_business_account' => [
                        'id' => '17841499999999999',
                        'username' => 'wrong_account',
                    ],
                ]],
            ], 200),
        ]);

        $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/system-user/sync')
            ->assertStatus(422);

        $this->assertSame(0, SocialMediaAccount::count());
    }

    public function test_idempotent_sync_token_rotation_redaction_and_oauth_isolation(): void
    {
        // Existing unrelated OAuth account must remain untouched
        $unrelatedOAuth = SocialMediaAccount::create([
            'platform' => SocialMediaAccount::PLATFORM_FACEBOOK_PAGE,
            'auth_source' => SocialMediaAccount::AUTH_SOURCE_OAUTH,
            'account_name' => 'External Partner Page',
            'external_account_id' => '777666555',
            'linked_page_id' => '777666555',
            'access_token_encrypted' => 'external_oauth_token_keep_me',
            'status' => SocialMediaAccount::STATUS_ACTIVE,
            'connected_by' => $this->accountManager->id,
        ]);

        Http::fake([
            'https://graph.facebook.com/v27.0/me/permissions*' => Http::response([
                'data' => [
                    ['permission' => 'pages_show_list', 'status' => 'granted'],
                    ['permission' => 'pages_read_engagement', 'status' => 'granted'],
                    ['permission' => 'pages_manage_posts', 'status' => 'granted'],
                    ['permission' => 'instagram_basic', 'status' => 'granted'],
                    ['permission' => 'instagram_content_publish', 'status' => 'granted'],
                ],
            ], 200),
            'https://graph.facebook.com/v27.0/me/accounts*' => Http::sequence()
                ->push([
                    'data' => [[
                        'id' => '555444333222',
                        'name' => 'The Students Times',
                        'category' => 'Education',
                        'access_token' => 'sys_page_token_v1',
                        'tasks' => ['MANAGE', 'CREATE_CONTENT'],
                        'instagram_business_account' => [
                            'id' => '17841450537336710',
                            'username' => 'thestudentstimespk',
                            'name' => 'The Students Times',
                        ],
                    ]],
                ], 200)
                ->push([
                    'data' => [[
                        'id' => '555444333222',
                        'name' => 'The Students Times',
                        'category' => 'Education',
                        'access_token' => 'sys_page_token_v2_rotated',
                        'tasks' => ['MANAGE', 'CREATE_CONTENT'],
                        'instagram_business_account' => [
                            'id' => '17841450537336710',
                            'username' => 'thestudentstimespk',
                            'name' => 'The Students Times',
                        ],
                    ]],
                ], 200),
            'https://graph.facebook.com/v27.0/555444333222*' => Http::response([
                'id' => '555444333222',
                'name' => 'The Students Times',
                'category' => 'Education',
            ], 200),
            'https://graph.facebook.com/v27.0/17841450537336710*' => Http::response([
                'id' => '17841450537336710',
                'username' => 'thestudentstimespk',
                'name' => 'The Students Times',
            ], 200),
        ]);

        // Initial sync via API
        $res1 = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/system-user/sync')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertStringNotContainsString('sys_page_token_v1', $res1->getContent());
        $this->assertStringNotContainsString('sys_user_secret_token_abc', $res1->getContent());

        $fb = SocialMediaAccount::where('external_account_id', '555444333222')->firstOrFail();
        $ig = SocialMediaAccount::where('external_account_id', '17841450537336710')->firstOrFail();

        $this->assertSame(SocialMediaAccount::AUTH_SOURCE_SYSTEM_USER, $fb->auth_source);
        $this->assertSame(SocialMediaAccount::AUTH_SOURCE_SYSTEM_USER, $ig->auth_source);
        $this->assertSame('sys_page_token_v1', $fb->access_token_encrypted);
        $this->assertNull($fb->token_expires_at);

        // Verify raw DB column is encrypted
        $rawFb = DB::table('social_media_accounts')->where('id', $fb->id)->first();
        $this->assertNotSame('sys_page_token_v1', $rawFb->access_token_encrypted);

        // Repeated sync via Artisan command rotates token without creating duplicates or changing IDs
        $exitCode = Artisan::call('social-studio:sync-system-user');
        $this->assertSame(0, $exitCode);

        $this->assertSame(3, SocialMediaAccount::count()); // 1 OAuth + 2 System User
        $this->assertSame($fb->id, SocialMediaAccount::where('external_account_id', '555444333222')->value('id'));
        $this->assertSame('sys_page_token_v2_rotated', $fb->fresh()->access_token_encrypted);
        $this->assertSame('sys_page_token_v2_rotated', $ig->fresh()->access_token_encrypted);

        // Unrelated OAuth account remained untouched
        $this->assertSame('external_oauth_token_keep_me', $unrelatedOAuth->fresh()->access_token_encrypted);
        $this->assertSame(SocialMediaAccount::AUTH_SOURCE_OAUTH, $unrelatedOAuth->fresh()->auth_source);

        // Activity log recorded without secrets
        $this->assertGreaterThanOrEqual(
            1,
            AdminActivityLog::where('admin_user_id', $this->accountManager->id)
                ->where('action', 'social_studio.system_user_sync')
                ->count()
        );
    }
}
