<?php

namespace Tests\Feature;

use App\Http\Middleware\AttachJwtFromCookie;
use App\Http\Middleware\AuthenticateJwtCookieGuard;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SocialMediaAccount;
use App\Models\SocialOauthSession;
use App\Models\User;
use Database\Seeders\SocialStudioPermissionsSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SocialMediaStudioPhase3Test extends TestCase
{
    private const BASE = '/api/admin/auth/social-studio';

    private User $accountManager;
    private User $otherManager;
    private User $viewerOnly;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'social_studio_phase3_test',
            'database.connections.social_studio_phase3_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'services.meta' => [
                'app_id' => '1234567890',
                'app_secret' => 'test_app_secret_never_exposed',
                'graph_version' => 'v27.0',
                'oauth_redirect_uri' => 'http://localhost:8000/api/admin/auth/social-studio/accounts/meta/oauth/callback',
                'frontend_url' => 'http://localhost:4100',
                'oauth_scopes' => 'pages_show_list,pages_read_engagement,pages_manage_posts,instagram_basic,instagram_content_publish',
            ],
        ]);
        DB::purge('social_studio_phase3_test');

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
        ] as $file) {
            (require database_path('migrations/' . $file))->up();
        }

        $this->seed(SocialStudioPermissionsSeeder::class);

        $managerRole = Role::create(['name' => 'social_account_manager']);
        $viewerRole = Role::create(['name' => 'social_viewer']);

        $managerRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view', 'social-studio.accounts.manage'])->pluck('id')
        );
        $viewerRole->permissions()->sync(
            Permission::whereIn('name', ['social-studio.view'])->pluck('id')
        );

        $this->accountManager = User::create([
            'name' => 'Manager One',
            'email' => 'manager1@test.local',
            'role_id' => $managerRole->id,
        ]);
        $this->otherManager = User::create([
            'name' => 'Manager Two',
            'email' => 'manager2@test.local',
            'role_id' => $managerRole->id,
        ]);
        $this->viewerOnly = User::create([
            'name' => 'Viewer Only',
            'email' => 'viewer@test.local',
            'role_id' => $viewerRole->id,
        ]);

        $this->withoutMiddleware([AttachJwtFromCookie::class, AuthenticateJwtCookieGuard::class]);
    }

    public function test_unauthorized_admin_cannot_manage_meta_accounts(): void
    {
        $this->actingAs($this->viewerOnly)
            ->postJson(self::BASE . '/accounts/meta/oauth/start')
            ->assertStatus(403);

        $this->actingAs($this->viewerOnly)
            ->postJson(self::BASE . '/accounts/meta/connect', [
                'session_id' => 1,
                'account_keys' => ['fb:123'],
            ])
            ->assertStatus(403);

        $this->actingAs($this->viewerOnly)
            ->postJson(self::BASE . '/accounts/1/verify')
            ->assertStatus(403);

        $this->actingAs($this->viewerOnly)
            ->postJson(self::BASE . '/accounts/1/disconnect')
            ->assertStatus(403);
    }

    public function test_oauth_start_generates_state_and_callback_rejects_expired_reused_and_cross_admin_states(): void
    {
        $startRes = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/oauth/start', ['platform_scope' => 'all'])
            ->assertStatus(200);

        $authUrl = $startRes->json('data.authorization_url');
        $this->assertStringContainsString('https://www.facebook.com/v27.0/dialog/oauth', $authUrl);
        $this->assertStringNotContainsString('test_app_secret_never_exposed', $authUrl);

        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $query);
        $rawState = $query['state'] ?? '';
        $this->assertSame(64, strlen($rawState));

        $session = SocialOauthSession::where('state_hash', hash('sha256', $rawState))->firstOrFail();
        $this->assertSame($this->accountManager->id, (int) $session->admin_user_id);

        // Cross-admin substitution blocked
        $crossAdminRes = $this->actingAs($this->otherManager)
            ->get(self::BASE . "/accounts/meta/oauth/callback?state={$rawState}&code=abc");
        $crossAdminRes->assertRedirect();
        $this->assertStringContainsString('oauth_error=', (string) $crossAdminRes->headers->get('Location'));

        // Expired state blocked
        $session->update(['expires_at' => now()->subMinute()]);
        $expiredRes = $this->actingAs($this->accountManager)
            ->get(self::BASE . "/accounts/meta/oauth/callback?state={$rawState}&code=abc");
        $expiredRes->assertRedirect();
        $this->assertStringContainsString('expired', strtolower((string) $expiredRes->headers->get('Location')));

        // Invalid/missing callback params blocked
        $invalidRes = $this->actingAs($this->accountManager)
            ->get(self::BASE . '/accounts/meta/oauth/callback?error=access_denied&error_description=User+cancelled');
        $invalidRes->assertRedirect();
        $this->assertStringContainsString('oauth_error=', (string) $invalidRes->headers->get('Location'));
    }

    public function test_oauth_callback_discovers_fb_and_ig_accounts_encrypts_tokens_and_redacts_secrets(): void
    {
        Log::spy();

        Http::fake([
            'https://graph.facebook.com/v27.0/oauth/access_token*code=valid-auth-code*' => Http::response([
                'access_token' => 'short_user_token_secret_111',
                'token_type' => 'bearer',
                'expires_in' => 3600,
            ], 200),
            'https://graph.facebook.com/v27.0/oauth/access_token*grant_type=fb_exchange_token*' => Http::response([
                'access_token' => 'long_user_token_secret_222',
                'token_type' => 'bearer',
                'expires_in' => 5184000,
            ], 200),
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
                'data' => [
                    [
                        'id' => '987654321098765',
                        'name' => 'The Students Times',
                        'category' => 'Education',
                        'access_token' => 'page_access_token_secret_999',
                        'tasks' => ['MANAGE', 'CREATE_CONTENT'],
                        'instagram_business_account' => [
                            'id' => '17841405822304911',
                            'username' => 'thestudentstimes',
                            'name' => 'TST Official',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $startRes = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/oauth/start', ['platform_scope' => 'all'])
            ->assertStatus(200);

        parse_str((string) parse_url($startRes->json('data.authorization_url'), PHP_URL_QUERY), $query);
        $rawState = $query['state'];

        $callbackRes = $this->actingAs($this->accountManager)
            ->get(self::BASE . "/accounts/meta/oauth/callback?state={$rawState}&code=valid-auth-code");

        $callbackRes->assertRedirect();
        $location = (string) $callbackRes->headers->get('Location');
        $this->assertStringContainsString('http://localhost:4100/social-studio/accounts?oauth_session=', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $cbQuery);
        $sessionId = (int) ($cbQuery['oauth_session'] ?? 0);
        $this->assertGreaterThan(0, $sessionId);

        // Reusing the exact same state must fail
        $replayRes = $this->actingAs($this->accountManager)
            ->get(self::BASE . "/accounts/meta/oauth/callback?state={$rawState}&code=valid-auth-code");
        $this->assertStringContainsString('already been used', urldecode(strtolower((string) $replayRes->headers->get('Location'))));

        // Sanitized session never leaks access tokens
        $sessionJson = $this->actingAs($this->accountManager)
            ->getJson(self::BASE . "/accounts/meta/oauth/sessions/{$sessionId}")
            ->assertStatus(200);

        $sessionRaw = $sessionJson->getContent();
        $this->assertStringNotContainsString('page_access_token_secret_999', $sessionRaw);
        $this->assertStringNotContainsString('long_user_token_secret_222', $sessionRaw);
        $this->assertCount(2, $sessionJson->json('data.accounts'));

        // Cross-admin cannot view or connect another admin's OAuth session
        $this->actingAs($this->otherManager)
            ->getJson(self::BASE . "/accounts/meta/oauth/sessions/{$sessionId}")
            ->assertStatus(403);

        // Arbitrary unreturned account_keys must be rejected
        $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/connect', [
                'session_id' => $sessionId,
                'account_keys' => ['fb:spoofed_999'],
            ])
            ->assertStatus(422);

        // Connect discovered FB Page + IG Business Account
        $connectRes = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/connect', [
                'session_id' => $sessionId,
                'account_keys' => ['fb:987654321098765', 'ig:17841405822304911'],
            ])
            ->assertStatus(200);

        $this->assertStringNotContainsString('page_access_token_secret_999', $connectRes->getContent());

        $fbAccount = SocialMediaAccount::where('platform', SocialMediaAccount::PLATFORM_FACEBOOK_PAGE)->firstOrFail();
        $igAccount = SocialMediaAccount::where('platform', SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS)->firstOrFail();

        $this->assertSame('987654321098765', $fbAccount->external_account_id);
        $this->assertSame('17841405822304911', $igAccount->external_account_id);
        $this->assertSame('987654321098765', $igAccount->linked_page_id);
        $this->assertSame('page_access_token_secret_999', $fbAccount->access_token_encrypted);

        // Verify raw DB column is encrypted, not plaintext
        $rawRow = DB::table('social_media_accounts')->where('id', $fbAccount->id)->first();
        $this->assertNotSame('page_access_token_secret_999', $rawRow->access_token_encrypted);

        // Verify /accounts listing redacts tokens and masks IDs
        $accountsList = $this->actingAs($this->accountManager)
            ->getJson(self::BASE . '/accounts')
            ->assertStatus(200);
        $this->assertStringNotContainsString('page_access_token_secret_999', $accountsList->getContent());
        $this->assertStringContainsString('•', (string) $accountsList->json('data.0.masked_external_id'));
    }

    public function test_token_exchange_failure_is_handled_safely(): void
    {
        Http::fake([
            'https://graph.facebook.com/v27.0/oauth/access_token*' => Http::response([
                'error' => ['message' => 'Invalid verification code format.', 'code' => 100],
            ], 400),
        ]);

        $start1 = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/oauth/start', ['platform_scope' => 'facebook_page'])
            ->assertStatus(200);
        parse_str((string) parse_url($start1->json('data.authorization_url'), PHP_URL_QUERY), $q1);

        $res1 = $this->actingAs($this->accountManager)
            ->get(self::BASE . "/accounts/meta/oauth/callback?state={$q1['state']}&code=bad-code");
        $this->assertStringContainsString('Invalid verification code format', urldecode((string) $res1->headers->get('Location')));
    }

    public function test_missing_permissions_are_handled_safely(): void
    {
        Http::fake([
            'https://graph.facebook.com/v27.0/oauth/access_token*code=good-code*' => Http::response([
                'access_token' => 'short_tok',
            ], 200),
            'https://graph.facebook.com/v27.0/oauth/access_token*grant_type=fb_exchange_token*' => Http::response([
                'access_token' => 'long_tok',
            ], 200),
            'https://graph.facebook.com/v27.0/me/permissions*' => Http::response([
                'data' => [
                    ['permission' => 'pages_show_list', 'status' => 'granted'],
                    ['permission' => 'instagram_basic', 'status' => 'declined'],
                ],
            ], 200),
        ]);

        $start2 = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/oauth/start', ['platform_scope' => 'instagram_business'])
            ->assertStatus(200);
        parse_str((string) parse_url($start2->json('data.authorization_url'), PHP_URL_QUERY), $q2);

        $res2 = $this->actingAs($this->accountManager)
            ->get(self::BASE . "/accounts/meta/oauth/callback?state={$q2['state']}&code=good-code");
        $this->assertStringContainsString('instagram_basic', urldecode((string) $res2->headers->get('Location')));
    }

    public function test_verify_disconnect_and_reconnect_preserve_account_record_and_handle_expired_tokens(): void
    {
        $account = SocialMediaAccount::create([
            'platform' => SocialMediaAccount::PLATFORM_FACEBOOK_PAGE,
            'account_name' => 'TST Old Name',
            'external_account_id' => '555000111',
            'linked_page_id' => '555000111',
            'access_token_encrypted' => 'valid_page_token',
            'token_type' => 'bearer',
            'status' => SocialMediaAccount::STATUS_ACTIVE,
            'connected_by' => $this->accountManager->id,
        ]);

        Http::fake([
            'https://graph.facebook.com/v27.0/555000111*' => Http::sequence()
                ->push(['id' => '555000111', 'name' => 'TST Updated Name', 'category' => 'Education'], 200)
                ->push(['error' => ['message' => 'Session has expired.', 'code' => 190, 'error_subcode' => 463]], 401),
        ]);

        // Valid verification updates name and last_verified_at
        $verifyOk = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . "/accounts/{$account->id}/verify")
            ->assertStatus(200);
        $this->assertSame('TST Updated Name', $verifyOk->json('data.account_name'));
        $this->assertSame('active', $verifyOk->json('data.status'));

        // Revoked/expired token verification updates status cleanly
        $verifyExpired = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . "/accounts/{$account->id}/verify")
            ->assertStatus(200);
        $this->assertSame('revoked', $verifyExpired->json('data.status'));
        $this->assertStringNotContainsString('valid_page_token', $verifyExpired->getContent());

        // Disconnect clears token and preserves row
        $disconnectRes = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . "/accounts/{$account->id}/disconnect")
            ->assertStatus(200);
        $this->assertSame('revoked', $disconnectRes->json('data.status'));
        $this->assertFalse((bool) $disconnectRes->json('data.has_token'));

        $account->refresh();
        $this->assertNull($account->access_token_encrypted);
        $this->assertNotNull($account->disconnected_at);

        // Reconnect via OAuth updates the same account ID (preserving historical ID)
        Http::fake([
            'https://graph.facebook.com/v27.0/oauth/access_token*' => Http::response(['access_token' => 'reconnected_tok'], 200),
            'https://graph.facebook.com/v27.0/me/permissions*' => Http::response([
                'data' => [['permission' => 'pages_show_list', 'status' => 'granted']],
            ], 200),
            'https://graph.facebook.com/v27.0/me/accounts*' => Http::response([
                'data' => [[
                    'id' => '555000111',
                    'name' => 'TST Reconnected Name',
                    'access_token' => 'new_reconnected_page_token',
                ]],
            ], 200),
        ]);

        $startRes = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/oauth/start', ['platform_scope' => 'facebook_page'])
            ->assertStatus(200);
        parse_str((string) parse_url($startRes->json('data.authorization_url'), PHP_URL_QUERY), $q);

        $cbRes = $this->actingAs($this->accountManager)
            ->get(self::BASE . "/accounts/meta/oauth/callback?state={$q['state']}&code=reconnect-code");
        parse_str((string) parse_url((string) $cbRes->headers->get('Location'), PHP_URL_QUERY), $cbQ);

        $reconnectRes = $this->actingAs($this->accountManager)
            ->postJson(self::BASE . '/accounts/meta/connect', [
                'session_id' => (int) $cbQ['oauth_session'],
                'account_keys' => ['fb:555000111'],
            ])
            ->assertStatus(200);

        $this->assertSame($account->id, $reconnectRes->json('data.0.id'));
        $this->assertSame('active', $reconnectRes->json('data.0.status'));
        $this->assertTrue((bool) $reconnectRes->json('data.0.has_token'));
    }
}
