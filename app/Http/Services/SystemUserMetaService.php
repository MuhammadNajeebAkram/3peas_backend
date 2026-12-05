<?php

namespace App\Http\Services;

use App\Models\AdminActivityLog;
use App\Models\SocialMediaAccount;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SystemUserMetaService
{
    private const GRAPH_BASE_URL = 'https://graph.facebook.com';

    private const REQUIRED_PERMISSIONS = [
        'pages_show_list',
        'pages_read_engagement',
        'pages_manage_posts',
        'instagram_basic',
        'instagram_content_publish',
    ];

    public function syncAccounts(?User $actor = null): array
    {
        $systemToken = trim((string) config('services.meta.system_user_token', ''));
        if ($systemToken === '') {
            throw ValidationException::withMessages([
                'system_user_token' => ['META_SYSTEM_USER_TOKEN is not configured on the server.'],
            ]);
        }

        $graphVersion = trim((string) config('services.meta.graph_version', 'v27.0')) ?: 'v27.0';
        $expectedIgId = trim((string) config('services.meta.expected_instagram_id', '17841450537336710'));
        $expectedPageId = trim((string) config('services.meta.expected_page_id', ''));

        // 1. Verify granted permissions via non-publishing GET /me/permissions
        $permResponse = Http::withToken($systemToken)
            ->timeout(15)
            ->get(sprintf('%s/%s/me/permissions', self::GRAPH_BASE_URL, $graphVersion));

        if (!$permResponse->successful()) {
            $safeError = $this->extractSafeMetaError($permResponse->json()) ?: 'Unable to verify System User permissions.';
            Log::warning('System User permission verification failed', ['status' => $permResponse->status()]);
            throw new RuntimeException($safeError);
        }

        $grantedScopes = collect($permResponse->json('data', []))
            ->filter(fn ($row) => ($row['status'] ?? null) === 'granted' && !empty($row['permission']))
            ->pluck('permission')
            ->values()
            ->all();

        $missingPermissions = array_values(array_diff(self::REQUIRED_PERMISSIONS, $grantedScopes));
        if (!empty($missingPermissions)) {
            throw new RuntimeException(
                'System User token is missing required permissions: ' . implode(', ', $missingPermissions)
            );
        }

        // 2. Discover assigned Pages and linked Instagram Business account via GET /me/accounts
        $pagesResponse = Http::withToken($systemToken)
            ->timeout(15)
            ->get(sprintf('%s/%s/me/accounts', self::GRAPH_BASE_URL, $graphVersion), [
                'fields' => 'id,name,category,access_token,tasks,instagram_business_account{id,username,name,profile_picture_url}',
                'limit' => 100,
            ]);

        if (!$pagesResponse->successful()) {
            $safeError = $this->extractSafeMetaError($pagesResponse->json()) ?: 'Unable to retrieve Pages for System User.';
            Log::warning('System User /me/accounts discovery failed', ['status' => $pagesResponse->status()]);
            throw new RuntimeException($safeError);
        }

        $pages = collect($pagesResponse->json('data', []))
            ->filter(fn ($page) => is_array($page) && !empty($page['id']) && !empty($page['name']) && !empty($page['access_token']))
            ->values();

        if ($pages->isEmpty()) {
            throw new RuntimeException('No accessible Facebook Pages were returned for the configured System User.');
        }

        // 3. Dynamically match the expected TST Facebook Page & linked Instagram Professional Account
        $matches = $pages->filter(function (array $page) use ($expectedIgId, $expectedPageId) {
            if ($expectedPageId !== '' && (string) $page['id'] !== $expectedPageId) {
                return false;
            }
            $ig = $page['instagram_business_account'] ?? null;
            return is_array($ig) && (string) ($ig['id'] ?? '') === $expectedIgId;
        })->values();

        if ($matches->isEmpty()) {
            throw new RuntimeException(
                "Expected Instagram Business Account ID {$expectedIgId} was not found among the System User's authorized Pages."
            );
        }

        if ($matches->count() > 1) {
            throw new RuntimeException(
                "Ambiguous discovery: multiple Pages matched Instagram Business Account ID {$expectedIgId}."
            );
        }

        /** @var array $matchedPage */
        $matchedPage = $matches->first();
        $pageId = (string) $matchedPage['id'];
        $pageToken = (string) $matchedPage['access_token'];
        $igData = $matchedPage['instagram_business_account'];
        $igId = (string) $igData['id'];

        // 4. Verify non-publishing GET access to both Page and Instagram assets using the Page Access Token
        $pageVerify = Http::withToken($pageToken)
            ->timeout(12)
            ->get(sprintf('%s/%s/%s', self::GRAPH_BASE_URL, $graphVersion, $pageId), [
                'fields' => 'id,name,category',
            ]);

        if (!$pageVerify->successful() || (string) $pageVerify->json('id') !== $pageId) {
            $safeError = $this->extractSafeMetaError($pageVerify->json()) ?: "Unable to verify Facebook Page {$pageId}.";
            throw new RuntimeException($safeError);
        }

        $igVerify = Http::withToken($pageToken)
            ->timeout(12)
            ->get(sprintf('%s/%s/%s', self::GRAPH_BASE_URL, $graphVersion, $igId), [
                'fields' => 'id,username,name',
            ]);

        if (!$igVerify->successful() || (string) $igVerify->json('id') !== $igId) {
            $safeError = $this->extractSafeMetaError($igVerify->json()) ?: "Unable to verify Instagram Business account {$igId}.";
            throw new RuntimeException($safeError);
        }

        $verifiedPageName = (string) ($pageVerify->json('name') ?: $matchedPage['name']);
        $verifiedIgUsername = (string) ($igVerify->json('username') ?: ($igData['username'] ?? ''));
        $verifiedIgName = (string) ($igVerify->json('name') ?: ($igData['name'] ?? ''));
        $igDisplayName = $verifiedIgUsername !== '' ? "@{$verifiedIgUsername}" : ($verifiedIgName !== '' ? $verifiedIgName : $verifiedPageName);

        // 5. Idempotently upsert both accounts while protecting active OAuth-managed accounts
        $synced = DB::transaction(function () use (
            $actor,
            $pageId,
            $verifiedPageName,
            $matchedPage,
            $pageVerify,
            $pageToken,
            $igId,
            $igDisplayName,
            $verifiedIgUsername,
            $verifiedIgName,
            $grantedScopes
        ): Collection {
            $this->assertNotActiveOAuthAccount(SocialMediaAccount::PLATFORM_FACEBOOK_PAGE, $pageId);
            $this->assertNotActiveOAuthAccount(SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS, $igId);

            $now = now();

            $fbAccount = SocialMediaAccount::updateOrCreate(
                [
                    'platform' => SocialMediaAccount::PLATFORM_FACEBOOK_PAGE,
                    'external_account_id' => $pageId,
                ],
                [
                    'auth_source' => SocialMediaAccount::AUTH_SOURCE_SYSTEM_USER,
                    'account_name' => $verifiedPageName,
                    'linked_page_id' => $pageId,
                    'access_token_encrypted' => $pageToken,
                    'token_type' => 'system_user_page',
                    'token_expires_at' => null,
                    'scopes' => $grantedScopes,
                    'status' => SocialMediaAccount::STATUS_ACTIVE,
                    'connected_by' => $actor?->id,
                    'last_verified_at' => $now,
                    'disconnected_at' => null,
                    'last_error' => null,
                    'meta_metadata' => [
                        'category' => $pageVerify->json('category') ?? ($matchedPage['category'] ?? null),
                        'tasks' => $matchedPage['tasks'] ?? [],
                        'token_source' => 'system_user',
                    ],
                ]
            );

            $igAccount = SocialMediaAccount::updateOrCreate(
                [
                    'platform' => SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS,
                    'external_account_id' => $igId,
                ],
                [
                    'auth_source' => SocialMediaAccount::AUTH_SOURCE_SYSTEM_USER,
                    'account_name' => $igDisplayName,
                    'linked_page_id' => $pageId,
                    'access_token_encrypted' => $pageToken,
                    'token_type' => 'system_user_page',
                    'token_expires_at' => null,
                    'scopes' => $grantedScopes,
                    'status' => SocialMediaAccount::STATUS_ACTIVE,
                    'connected_by' => $actor?->id,
                    'last_verified_at' => $now,
                    'disconnected_at' => null,
                    'last_error' => null,
                    'meta_metadata' => [
                        'username' => $verifiedIgUsername ?: null,
                        'name' => $verifiedIgName ?: null,
                        'linked_page_name' => $verifiedPageName,
                        'token_source' => 'system_user',
                    ],
                ]
            );

            $this->logSyncActivity($actor, $fbAccount->id);

            return collect([
                $fbAccount->fresh(['connectedBy:id,name,email']),
                $igAccount->fresh(['connectedBy:id,name,email']),
            ]);
        });

        return [
            'accounts' => $synced,
            'granted_scopes' => $grantedScopes,
            'verified_at' => now()->toIso8601String(),
        ];
    }

    private function assertNotActiveOAuthAccount(string $platform, string $externalId): void
    {
        $existing = SocialMediaAccount::where('platform', $platform)
            ->where('external_account_id', $externalId)
            ->first();

        if (
            $existing
            && $existing->auth_source === SocialMediaAccount::AUTH_SOURCE_OAUTH
            && $existing->status === SocialMediaAccount::STATUS_ACTIVE
            && $existing->has_token
        ) {
            throw new RuntimeException(
                "Active OAuth-managed {$platform} account ({$existing->masked_external_id}) already exists. Disconnect it before switching to System User management."
            );
        }
    }

    private function logSyncActivity(?User $actor, int $referenceId): void
    {
        if (!$actor || !Schema::hasTable('admin_activity_logs')) {
            return;
        }

        AdminActivityLog::create([
            'admin_user_id' => $actor->id,
            'action' => 'social_studio.system_user_sync',
            'module' => 'social-studio',
            'reference_type' => SocialMediaAccount::class,
            'reference_id' => $referenceId,
            'created_at' => now(),
        ]);
    }

    private function extractSafeMetaError(mixed $payload): ?string
    {
        if (!is_array($payload)) {
            return null;
        }
        $msg = $payload['error']['message'] ?? $payload['error_description'] ?? null;
        if (!is_string($msg) || trim($msg) === '') {
            return null;
        }
        return substr(trim($msg), 0, 240);
    }
}
