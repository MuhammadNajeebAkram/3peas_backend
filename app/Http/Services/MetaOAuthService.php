<?php

namespace App\Http\Services;

use App\Models\SocialMediaAccount;
use App\Models\SocialOauthSession;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class MetaOAuthService
{
    private const GRAPH_BASE_URL = 'https://graph.facebook.com';
    private const DIALOG_BASE_URL = 'https://www.facebook.com';

    public function configStatus(): array
    {
        $appId = trim((string) config('services.meta.app_id', ''));
        $appSecret = trim((string) config('services.meta.app_secret', ''));
        $redirectUri = trim((string) config('services.meta.oauth_redirect_uri', ''));
        $graphVersion = trim((string) config('services.meta.graph_version', 'v27.0')) ?: 'v27.0';
        $frontendUrl = rtrim((string) config('services.meta.frontend_url', 'http://localhost:4100'), '/');

        $missing = [];
        if ($appId === '') {
            $missing[] = 'META_APP_ID';
        }
        if ($appSecret === '') {
            $missing[] = 'META_APP_SECRET';
        }
        if ($redirectUri === '') {
            $missing[] = 'META_OAUTH_REDIRECT_URI';
        }

        return [
            'configured' => empty($missing),
            'system_user_configured' => trim((string) config('services.meta.system_user_token', '')) !== '',
            'graph_version' => $graphVersion,
            'missing_keys' => $missing,
            'frontend_url' => $frontendUrl,
        ];
    }

    public function startOAuth(User $admin, string $platformScope = SocialOauthSession::SCOPE_ALL): array
    {
        $status = $this->configStatus();
        if (!$status['configured']) {
            throw ValidationException::withMessages([
                'meta' => ['Meta OAuth is not configured on the server. Missing: ' . implode(', ', $status['missing_keys'])],
            ]);
        }

        if (!in_array($platformScope, SocialOauthSession::SCOPES, true)) {
            throw ValidationException::withMessages([
                'platform_scope' => ['Invalid Meta OAuth platform scope.'],
            ]);
        }

        $redirectUri = trim((string) config('services.meta.oauth_redirect_uri'));
        if (!filter_var($redirectUri, FILTER_VALIDATE_URL)) {
            throw ValidationException::withMessages([
                'meta' => ['Invalid META_OAUTH_REDIRECT_URI configuration.'],
            ]);
        }

        $rawState = bin2hex(random_bytes(32));
        $expiresAt = now()->addMinutes(10);

        SocialOauthSession::create([
            'state_hash' => hash('sha256', $rawState),
            'admin_user_id' => $admin->id,
            'platform_scope' => $platformScope,
            'redirect_uri' => $redirectUri,
            'expires_at' => $expiresAt,
        ]);

        $scopes = $this->scopesForPlatform($platformScope);
        $query = http_build_query([
            'client_id' => config('services.meta.app_id'),
            'redirect_uri' => $redirectUri,
            'state' => $rawState,
            'scope' => implode(',', $scopes),
            'response_type' => 'code',
        ]);

        return [
            'authorization_url' => sprintf('%s/%s/dialog/oauth?%s', self::DIALOG_BASE_URL, $status['graph_version'], $query),
            'expires_at' => $expiresAt->toIso8601String(),
            'platform_scope' => $platformScope,
        ];
    }

    public function handleCallback(User $admin, array $query): SocialOauthSession
    {
        if (!empty($query['error'])) {
            $reason = trim((string) ($query['error_description'] ?? $query['error_reason'] ?? $query['error']));
            throw new RuntimeException('Meta authorization was denied or cancelled: ' . substr($reason, 0, 200));
        }

        $rawState = trim((string) ($query['state'] ?? ''));
        $code = trim((string) ($query['code'] ?? ''));

        if ($rawState === '' || $code === '') {
            throw new RuntimeException('Invalid Meta OAuth callback parameters.');
        }

        $stateHash = hash('sha256', $rawState);
        /** @var SocialOauthSession|null $session */
        $session = SocialOauthSession::where('state_hash', $stateHash)->first();

        if (!$session) {
            throw new RuntimeException('Invalid or unknown OAuth state.');
        }

        if ((int) $session->admin_user_id !== (int) $admin->id) {
            throw new AuthorizationException('OAuth session does not belong to the current administrator.');
        }

        if ($session->used_at !== null) {
            throw new RuntimeException('OAuth state has already been used.');
        }

        if (!$session->expires_at || $session->expires_at->isPast()) {
            throw new RuntimeException('OAuth state has expired. Please restart the connection flow.');
        }

        // Mark state single-use before external HTTP calls
        $session->used_at = now();
        $session->save();

        $graphVersion = trim((string) config('services.meta.graph_version', 'v27.0')) ?: 'v27.0';
        $appId = (string) config('services.meta.app_id');
        $appSecret = (string) config('services.meta.app_secret');

        $tokenResponse = Http::timeout(15)->get(sprintf('%s/%s/oauth/access_token', self::GRAPH_BASE_URL, $graphVersion), [
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'redirect_uri' => $session->redirect_uri,
            'code' => $code,
        ]);

        if (!$tokenResponse->successful() || empty($tokenResponse->json('access_token'))) {
            $metaError = $this->extractSafeMetaError($tokenResponse->json());
            Log::warning('Meta OAuth code exchange failed', ['session_id' => $session->id, 'status' => $tokenResponse->status()]);
            throw new RuntimeException('Failed to exchange Meta authorization code' . ($metaError ? ": {$metaError}" : '.'));
        }

        $userToken = (string) $tokenResponse->json('access_token');
        $tokenType = (string) ($tokenResponse->json('token_type') ?: 'bearer');
        $expiresIn = $tokenResponse->json('expires_in');
        $userTokenExpiresAt = is_numeric($expiresIn) ? now()->addSeconds((int) $expiresIn) : null;

        // Upgrade short-lived user token to long-lived user token so Page tokens are long-lived
        $longLivedResponse = Http::timeout(15)->get(sprintf('%s/%s/oauth/access_token', self::GRAPH_BASE_URL, $graphVersion), [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'fb_exchange_token' => $userToken,
        ]);

        if ($longLivedResponse->successful() && !empty($longLivedResponse->json('access_token'))) {
            $userToken = (string) $longLivedResponse->json('access_token');
            $llExpires = $longLivedResponse->json('expires_in');
            $userTokenExpiresAt = is_numeric($llExpires) ? now()->addSeconds((int) $llExpires) : $userTokenExpiresAt;
        }

        // Verify granted permissions
        $permResponse = Http::withToken($userToken)
            ->timeout(15)
            ->get(sprintf('%s/%s/me/permissions', self::GRAPH_BASE_URL, $graphVersion));

        if (!$permResponse->successful()) {
            throw new RuntimeException('Unable to verify granted Meta permissions.');
        }

        $grantedScopes = collect($permResponse->json('data', []))
            ->filter(fn ($row) => ($row['status'] ?? null) === 'granted' && !empty($row['permission']))
            ->pluck('permission')
            ->values()
            ->all();

        $requiredScopes = $this->requiredDiscoveryScopes($session->platform_scope);
        $missingRequired = array_values(array_diff($requiredScopes, $grantedScopes));
        if (!empty($missingRequired)) {
            throw new RuntimeException('Missing required Meta permissions: ' . implode(', ', $missingRequired));
        }

        // Discover authorized Facebook Pages and linked Instagram Professional Accounts
        $pagesResponse = Http::withToken($userToken)
            ->timeout(15)
            ->get(sprintf('%s/%s/me/accounts', self::GRAPH_BASE_URL, $graphVersion), [
                'fields' => 'id,name,category,access_token,tasks,instagram_business_account{id,username,name,profile_picture_url}',
                'limit' => 100,
            ]);

        if (!$pagesResponse->successful()) {
            $metaError = $this->extractSafeMetaError($pagesResponse->json());
            throw new RuntimeException('Failed to retrieve authorized Facebook Pages' . ($metaError ? ": {$metaError}" : '.'));
        }

        $candidates = $this->buildAccountCandidates(
            $pagesResponse->json('data', []),
            $session->platform_scope,
            $grantedScopes,
            $tokenType,
            $userTokenExpiresAt
        );

        $session->discovered_accounts_encrypted = $candidates;
        $session->selection_expires_at = now()->addMinutes(15);
        $session->save();

        return $session;
    }

    public function getSanitizedSession(User $admin, int $sessionId): array
    {
        $session = $this->resolveActiveSelectionSession($admin, $sessionId);
        $candidates = is_array($session->discovered_accounts_encrypted) ? $session->discovered_accounts_encrypted : [];

        return [
            'session_id' => $session->id,
            'platform_scope' => $session->platform_scope,
            'expires_at' => $session->selection_expires_at?->toIso8601String(),
            'accounts' => array_map(fn (array $item) => [
                'key' => $item['key'],
                'platform' => $item['platform'],
                'account_name' => $item['account_name'],
                'masked_external_id' => $this->maskId($item['external_account_id']),
                'linked_page_id_masked' => !empty($item['linked_page_id']) ? $this->maskId($item['linked_page_id']) : null,
                'scopes' => $item['scopes'] ?? [],
                'meta_metadata' => $item['meta_metadata'] ?? [],
            ], $candidates),
        ];
    }

    public function connectAccounts(User $admin, int $sessionId, array $accountKeys): Collection
    {
        $session = $this->resolveActiveSelectionSession($admin, $sessionId);
        $candidates = collect(is_array($session->discovered_accounts_encrypted) ? $session->discovered_accounts_encrypted : [])
            ->keyBy('key');

        $selected = collect($accountKeys)
            ->unique()
            ->map(fn ($key) => $candidates->get((string) $key))
            ->filter();

        if ($selected->isEmpty()) {
            throw ValidationException::withMessages([
                'account_keys' => ['Select at least one valid authorized account from the OAuth session.'],
            ]);
        }

        $connected = collect();
        foreach ($selected as $candidate) {
            $account = SocialMediaAccount::updateOrCreate(
                [
                    'platform' => $candidate['platform'],
                    'external_account_id' => $candidate['external_account_id'],
                ],
                [
                    'account_name' => $candidate['account_name'],
                    'linked_page_id' => $candidate['linked_page_id'] ?? null,
                    'access_token_encrypted' => $candidate['access_token'],
                    'token_type' => $candidate['token_type'] ?? 'bearer',
                    'token_expires_at' => !empty($candidate['token_expires_at'])
                        ? Carbon::parse($candidate['token_expires_at'])
                        : null,
                    'scopes' => $candidate['scopes'] ?? [],
                    'status' => SocialMediaAccount::STATUS_ACTIVE,
                    'connected_by' => $admin->id,
                    'last_verified_at' => now(),
                    'disconnected_at' => null,
                    'last_error' => null,
                    'meta_metadata' => $candidate['meta_metadata'] ?? null,
                ]
            );

            $connected->push($account->fresh(['connectedBy:id,name,email']));
        }

        $session->completed_at = now();
        $session->discovered_accounts_encrypted = null;
        $session->save();

        return $connected;
    }

    public function verifyAccount(SocialMediaAccount $account): SocialMediaAccount
    {
        if (!$account->has_token || empty($account->access_token_encrypted)) {
            $account->update([
                'status' => SocialMediaAccount::STATUS_REVOKED,
                'last_error' => 'No access token stored. Reconnect account via Meta OAuth.',
            ]);
            return $account->fresh(['connectedBy:id,name,email']);
        }

        if ($account->token_expires_at && $account->token_expires_at->isPast()) {
            $account->update([
                'status' => SocialMediaAccount::STATUS_EXPIRED,
                'last_error' => 'Stored access token has expired. Reconnect account via Meta OAuth.',
            ]);
            return $account->fresh(['connectedBy:id,name,email']);
        }

        $graphVersion = trim((string) config('services.meta.graph_version', 'v27.0')) ?: 'v27.0';
        $fields = $account->platform === SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS
            ? 'id,username,name'
            : 'id,name,category';

        $response = Http::withToken((string) $account->access_token_encrypted)
            ->timeout(12)
            ->get(sprintf('%s/%s/%s', self::GRAPH_BASE_URL, $graphVersion, $account->external_account_id), [
                'fields' => $fields,
            ]);

        if ($response->successful() && (string) $response->json('id') === (string) $account->external_account_id) {
            $meta = is_array($account->meta_metadata) ? $account->meta_metadata : [];
            $name = $account->account_name;

            if ($account->platform === SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS) {
                $username = $response->json('username');
                $name = $username ? "@{$username}" : ($response->json('name') ?: $name);
                $meta['username'] = $username ?: ($meta['username'] ?? null);
            } else {
                $name = $response->json('name') ?: $name;
                $meta['category'] = $response->json('category') ?: ($meta['category'] ?? null);
            }

            $account->update([
                'account_name' => $name,
                'status' => SocialMediaAccount::STATUS_ACTIVE,
                'last_verified_at' => now(),
                'last_error' => null,
                'meta_metadata' => $meta,
            ]);

            return $account->fresh(['connectedBy:id,name,email']);
        }

        $errorCode = $response->json('error.code');
        $errorSubcode = $response->json('error.error_subcode');
        $safeMessage = $this->extractSafeMetaError($response->json()) ?: 'Token verification failed.';

        $newStatus = in_array((int) $errorSubcode, [458, 459, 460, 463], true)
            ? SocialMediaAccount::STATUS_REVOKED
            : SocialMediaAccount::STATUS_EXPIRED;

        if ((int) $errorCode !== 190 && $response->status() >= 500) {
            $newStatus = $account->status;
        }

        $account->update([
            'status' => $newStatus,
            'last_error' => substr($safeMessage, 0, 500),
        ]);

        return $account->fresh(['connectedBy:id,name,email']);
    }

    public function disconnectAccount(SocialMediaAccount $account): SocialMediaAccount
    {
        $account->update([
            'access_token_encrypted' => null,
            'token_type' => null,
            'token_expires_at' => null,
            'status' => SocialMediaAccount::STATUS_REVOKED,
            'disconnected_at' => now(),
            'last_error' => null,
        ]);

        return $account->fresh(['connectedBy:id,name,email']);
    }

    private function resolveActiveSelectionSession(User $admin, int $sessionId): SocialOauthSession
    {
        /** @var SocialOauthSession|null $session */
        $session = SocialOauthSession::find($sessionId);
        if (!$session) {
            throw new RuntimeException('OAuth selection session not found.');
        }

        if ((int) $session->admin_user_id !== (int) $admin->id) {
            throw new AuthorizationException('OAuth session does not belong to the current administrator.');
        }

        if ($session->completed_at !== null) {
            throw new RuntimeException('OAuth selection session has already been completed.');
        }

        if (!$session->selection_expires_at || $session->selection_expires_at->isPast()) {
            throw new RuntimeException('OAuth selection session has expired. Please reconnect.');
        }

        return $session;
    }

    private function buildAccountCandidates(
        array $pages,
        string $platformScope,
        array $grantedScopes,
        string $tokenType,
        ?Carbon $userTokenExpiresAt
    ): array {
        $candidates = [];

        foreach ($pages as $page) {
            $pageId = (string) ($page['id'] ?? '');
            $pageName = (string) ($page['name'] ?? '');
            $pageToken = (string) ($page['access_token'] ?? '');

            if ($pageId === '' || $pageName === '' || $pageToken === '') {
                continue;
            }

            if (in_array($platformScope, [SocialOauthSession::SCOPE_ALL, SocialOauthSession::SCOPE_FACEBOOK_PAGE], true)) {
                $candidates[] = [
                    'key' => "fb:{$pageId}",
                    'platform' => SocialMediaAccount::PLATFORM_FACEBOOK_PAGE,
                    'external_account_id' => $pageId,
                    'account_name' => $pageName,
                    'linked_page_id' => $pageId,
                    'access_token' => $pageToken,
                    'token_type' => $tokenType,
                    'token_expires_at' => $userTokenExpiresAt?->toIso8601String(),
                    'scopes' => $grantedScopes,
                    'meta_metadata' => [
                        'category' => $page['category'] ?? null,
                        'tasks' => $page['tasks'] ?? [],
                    ],
                ];
            }

            $ig = $page['instagram_business_account'] ?? null;
            if (
                in_array($platformScope, [SocialOauthSession::SCOPE_ALL, SocialOauthSession::SCOPE_INSTAGRAM_BUSINESS], true)
                && is_array($ig)
                && !empty($ig['id'])
            ) {
                $igId = (string) $ig['id'];
                $igUsername = (string) ($ig['username'] ?? '');
                $igDisplayName = $igUsername !== '' ? "@{$igUsername}" : (string) ($ig['name'] ?? $pageName);

                $candidates[] = [
                    'key' => "ig:{$igId}",
                    'platform' => SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS,
                    'external_account_id' => $igId,
                    'account_name' => $igDisplayName,
                    'linked_page_id' => $pageId,
                    'access_token' => $pageToken,
                    'token_type' => $tokenType,
                    'token_expires_at' => $userTokenExpiresAt?->toIso8601String(),
                    'scopes' => $grantedScopes,
                    'meta_metadata' => [
                        'username' => $igUsername ?: null,
                        'name' => $ig['name'] ?? null,
                        'linked_page_name' => $pageName,
                    ],
                ];
            }
        }

        return $candidates;
    }

    private function scopesForPlatform(string $platformScope): array
    {
        return match ($platformScope) {
            SocialOauthSession::SCOPE_FACEBOOK_PAGE => [
                'pages_show_list',
                'pages_read_engagement',
                'pages_manage_posts',
            ],
            SocialOauthSession::SCOPE_INSTAGRAM_BUSINESS => [
                'pages_show_list',
                'pages_read_engagement',
                'instagram_basic',
                'instagram_content_publish',
            ],
            default => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) config('services.meta.oauth_scopes', 'pages_show_list,pages_read_engagement,pages_manage_posts,instagram_basic,instagram_content_publish'))
            ))),
        };
    }

    private function requiredDiscoveryScopes(string $platformScope): array
    {
        return match ($platformScope) {
            SocialOauthSession::SCOPE_INSTAGRAM_BUSINESS => ['pages_show_list', 'instagram_basic'],
            default => ['pages_show_list'],
        };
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

    private function maskId(string $id): string
    {
        $len = strlen($id);
        if ($len <= 4) {
            return str_repeat('•', $len);
        }
        return substr($id, 0, 2) . str_repeat('•', max(4, $len - 6)) . substr($id, -4);
    }
}
