<?php

namespace App\Http\Services\SocialPublishing;

use App\Models\SocialMediaAccount;
use App\Models\SocialPost;
use App\Models\SocialPostPublication;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

class InstagramBusinessPublisher
{
    private const GRAPH_BASE_URL = 'https://graph.facebook.com';

    /**
     * @param Collection<int, \App\Models\SocialPostItem> $items
     */
    public function publish(
        SocialPost $post,
        SocialMediaAccount $account,
        SocialPostPublication $publication,
        Collection $items
    ): array {
        $this->assertAccountValid($account);

        $graphVersion = trim((string) config('services.meta.graph_version', 'v27.0')) ?: 'v27.0';
        $igUserId = (string) $account->external_account_id;
        $token = (string) $account->access_token_encrypted;
        $caption = $this->buildCaption($post);
        $metadata = is_array($publication->execution_metadata) ? $publication->execution_metadata : [];

        if ($items->count() === 1) {
            return $this->publishSingleImage($graphVersion, $igUserId, $token, (string) $items->first()->rendered_cdn_url, $caption, $account, $metadata);
        }

        return $this->publishCarousel($graphVersion, $igUserId, $token, $items, $caption, $account, $metadata);
    }

    public function reconcile(SocialMediaAccount $account, SocialPostPublication $publication): array
    {
        $this->assertAccountValid($account);
        $containerId = (string) ($publication->external_container_id ?? '');
        if ($containerId === '') {
            return ['found' => false];
        }

        $graphVersion = trim((string) config('services.meta.graph_version', 'v27.0')) ?: 'v27.0';
        $token = (string) $account->access_token_encrypted;
        $response = Http::withToken($token)
            ->timeout(12)
            ->get(sprintf('%s/%s/%s', self::GRAPH_BASE_URL, $graphVersion, $containerId), [
                'fields' => 'id,status_code',
            ]);

        if (!$response->successful()) {
            throw $this->mapMetaError($response->status(), $response->json(), $account);
        }

        $statusCode = strtoupper((string) ($response->json('status_code') ?? ''));

        if (in_array($statusCode, ['EXPIRED', 'ERROR'], true)) {
            return [
                'found' => false,
                'status_code' => $statusCode,
                'clear_container' => true,
            ];
        }

        if ($statusCode !== 'PUBLISHED') {
            return [
                'found' => false,
                'status_code' => $statusCode ?: 'FINISHED',
            ];
        }

        // Container status_code=PUBLISHED alone is NOT sufficient proof of the public media ID.
        // Verify against /{ig_user_id}/media to retrieve the actual published media ID & permalink.
        $igUserId = (string) $account->external_account_id;
        $mediaListRes = Http::withToken($token)
            ->timeout(12)
            ->get(sprintf('%s/%s/%s/media', self::GRAPH_BASE_URL, $graphVersion, $igUserId), [
                'fields' => 'id,caption,media_type,permalink,timestamp',
                'limit' => 10,
            ]);

        if (!$mediaListRes->successful()) {
            return [
                'found' => false,
                'status_code' => 'PUBLISHED_UNCONFIRMED',
            ];
        }

        $expectedCaption = $publication->post ? $this->buildCaption($publication->post) : '';
        $windowStart = $publication->last_attempt_at
            ? $publication->last_attempt_at->copy()->subMinutes(5)
            : now()->subHours(24);

        foreach ($mediaListRes->json('data', []) as $row) {
            $caption = trim((string) ($row['caption'] ?? ''));
            $ts = !empty($row['timestamp']) ? Carbon::parse($row['timestamp']) : null;
            $inWindow = !$ts || $ts->greaterThanOrEqualTo($windowStart);

            if ($inWindow && !empty($row['id']) && ($expectedCaption === '' || $caption === $expectedCaption)) {
                return [
                    'found' => true,
                    'external_post_id' => (string) $row['id'],
                    'permalink' => $row['permalink'] ?? null,
                ];
            }
        }

        return [
            'found' => false,
            'status_code' => 'PUBLISHED_UNCONFIRMED',
        ];
    }

    private function publishSingleImage(
        string $graphVersion,
        string $igUserId,
        string $token,
        string $imageUrl,
        string $caption,
        SocialMediaAccount $account,
        array $metadata
    ): array {
        $containerId = (string) ($metadata['container_id'] ?? '');
        if ($containerId === '') {
            $containerId = $this->createMediaContainer($graphVersion, $igUserId, $token, [
                'image_url' => $imageUrl,
                'caption' => $caption,
            ], $account, $metadata);
        }

        $nextMetadata = array_merge($metadata, ['container_id' => $containerId]);
        $this->waitForContainerReady($graphVersion, $containerId, $token, $account, $nextMetadata);

        $mediaId = $this->publishContainer($graphVersion, $igUserId, $token, $containerId, $account, $nextMetadata);

        return [
            'external_post_id' => $mediaId,
            'external_container_id' => $containerId,
            'permalink' => null,
            'execution_metadata' => array_merge($nextMetadata, ['reconciliation_status' => 'none', 'stage' => 'completed']),
        ];
    }

    private function publishCarousel(
        string $graphVersion,
        string $igUserId,
        string $token,
        Collection $items,
        string $caption,
        SocialMediaAccount $account,
        array $metadata
    ): array {
        $childIds = is_array($metadata['child_container_ids'] ?? null) ? $metadata['child_container_ids'] : [];

        foreach ($items as $item) {
            $key = (string) $item->slide_order;
            if (!empty($childIds[$key])) {
                continue;
            }
            $childIds[$key] = $this->createMediaContainer($graphVersion, $igUserId, $token, [
                'image_url' => (string) $item->rendered_cdn_url,
                'is_carousel_item' => 'true',
            ], $account, array_merge($metadata, ['child_container_ids' => $childIds]));
        }

        $orderedChildren = [];
        foreach ($items as $item) {
            $orderedChildren[] = $childIds[(string) $item->slide_order];
        }

        $nextMetadata = array_merge($metadata, ['child_container_ids' => $childIds]);
        $carouselContainerId = (string) ($nextMetadata['container_id'] ?? '');
        if ($carouselContainerId === '') {
            $carouselContainerId = $this->createMediaContainer($graphVersion, $igUserId, $token, [
                'media_type' => 'CAROUSEL',
                'children' => implode(',', $orderedChildren),
                'caption' => $caption,
            ], $account, $nextMetadata);
        }

        $nextMetadata['container_id'] = $carouselContainerId;
        $this->waitForContainerReady($graphVersion, $carouselContainerId, $token, $account, $nextMetadata);

        $mediaId = $this->publishContainer($graphVersion, $igUserId, $token, $carouselContainerId, $account, $nextMetadata);

        return [
            'external_post_id' => $mediaId,
            'external_container_id' => $carouselContainerId,
            'permalink' => null,
            'execution_metadata' => array_merge($nextMetadata, ['reconciliation_status' => 'none', 'stage' => 'completed']),
        ];
    }

    private function createMediaContainer(
        string $graphVersion,
        string $igUserId,
        string $token,
        array $params,
        SocialMediaAccount $account,
        array $metadata
    ): string {
        $endpoint = sprintf('%s/%s/%s/media', self::GRAPH_BASE_URL, $graphVersion, $igUserId);

        try {
            $response = Http::withToken($token)->timeout(20)->asForm()->post($endpoint, $params);
        } catch (ConnectionException $e) {
            throw new SocialPublishException(
                'Instagram media container creation timed out.',
                'ig_container_timeout',
                true,
                false,
                $metadata,
                $e
            );
        }

        if (!$response->successful() || empty($response->json('id'))) {
            throw $this->mapMetaError($response->status(), $response->json(), $account, $metadata);
        }

        return (string) $response->json('id');
    }

    private function waitForContainerReady(
        string $graphVersion,
        string $containerId,
        string $token,
        SocialMediaAccount $account,
        array $metadata
    ): void {
        $endpoint = sprintf('%s/%s/%s', self::GRAPH_BASE_URL, $graphVersion, $containerId);
        $maxAttempts = max(1, (int) config('services.meta.ig_poll_attempts', 4));
        $delayMs = max(0, (int) config('services.meta.ig_poll_delay_ms', 1500));

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $response = Http::withToken($token)->timeout(10)->get($endpoint, ['fields' => 'status_code']);
            if (!$response->successful()) {
                throw $this->mapMetaError($response->status(), $response->json(), $account, $metadata);
            }

            $statusCode = strtoupper((string) ($response->json('status_code') ?? 'FINISHED'));
            if ($statusCode === 'FINISHED' || $statusCode === 'PUBLISHED') {
                return;
            }
            if (in_array($statusCode, ['ERROR', 'EXPIRED'], true)) {
                throw new SocialPublishException(
                    "Instagram container {$containerId} failed with status {$statusCode}.",
                    'ig_container_' . strtolower($statusCode),
                    false,
                    false,
                    $metadata
                );
            }

            if ($attempt < $maxAttempts - 1 && $delayMs > 0) {
                usleep($delayMs * 1000);
            }
        }

        throw new SocialPublishException(
            "Instagram container {$containerId} is still processing.",
            'ig_container_in_progress',
            true,
            false,
            $metadata
        );
    }

    private function publishContainer(
        string $graphVersion,
        string $igUserId,
        string $token,
        string $containerId,
        SocialMediaAccount $account,
        array $metadata
    ): string {
        $endpoint = sprintf('%s/%s/%s/media_publish', self::GRAPH_BASE_URL, $graphVersion, $igUserId);

        try {
            $response = Http::withToken($token)->timeout(20)->asForm()->post($endpoint, [
                'creation_id' => $containerId,
            ]);
        } catch (ConnectionException $e) {
            throw new SocialPublishException(
                'Instagram media_publish request timed out; reconciliation required before retrying.',
                'ambiguous_timeout',
                false,
                true,
                array_merge($metadata, [
                    'container_id' => $containerId,
                    'reconciliation_status' => 'needs_reconciliation',
                    'stage' => 'ig_media_publish',
                ]),
                $e
            );
        }

        if (!$response->successful()) {
            throw $this->mapMetaError($response->status(), $response->json(), $account, $metadata);
        }

        $mediaId = (string) ($response->json('id') ?? '');
        if ($mediaId === '') {
            throw new SocialPublishException(
                'Instagram media_publish returned an ambiguous response without a media ID.',
                'ambiguous_response',
                false,
                true,
                array_merge($metadata, [
                    'container_id' => $containerId,
                    'reconciliation_status' => 'needs_reconciliation',
                ])
            );
        }

        return $mediaId;
    }

    private function assertAccountValid(SocialMediaAccount $account): void
    {
        if ($account->platform !== SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS) {
            throw new SocialPublishException('Target account is not an Instagram Professional account.', 'platform_mismatch', false);
        }
        if ($account->status !== SocialMediaAccount::STATUS_ACTIVE || !$account->has_token || empty($account->access_token_encrypted)) {
            throw new SocialPublishException('Instagram account is disconnected or inactive.', 'account_inactive', false);
        }
        if ($account->token_expires_at && $account->token_expires_at->isPast()) {
            throw new SocialPublishException('Instagram account token has expired.', 'token_expired', false);
        }
        if (is_array($account->scopes) && !empty($account->scopes)) {
            foreach (['instagram_basic', 'instagram_content_publish'] as $req) {
                if (!in_array($req, $account->scopes, true)) {
                    throw new SocialPublishException("Instagram account is missing {$req} permission.", 'missing_permission', false);
                }
            }
        }
    }

    private function buildCaption(SocialPost $post): string
    {
        return trim(implode("\n\n", array_filter([
            trim((string) ($post->caption_ig ?? '')),
            trim((string) ($post->hashtags ?? '')),
        ])));
    }

    private function mapMetaError(int $status, mixed $json, SocialMediaAccount $account, array $metadata = []): SocialPublishException
    {
        $error = is_array($json) ? ($json['error'] ?? []) : [];
        $code = (int) ($error['code'] ?? 0);
        $subcode = (int) ($error['error_subcode'] ?? 0);
        $message = substr(trim((string) ($error['message'] ?? "Instagram Graph API returned HTTP {$status}.")), 0, 400);

        if ($code === 190) {
            $newStatus = in_array($subcode, [458, 459, 460, 463], true)
                ? SocialMediaAccount::STATUS_REVOKED
                : SocialMediaAccount::STATUS_EXPIRED;
            $account->update(['status' => $newStatus, 'last_error' => $message]);
            return new SocialPublishException($message, 'token_invalid', false, false, $metadata);
        }

        if (in_array($code, [10, 200], true)) {
            return new SocialPublishException($message, 'missing_permission', false, false, $metadata);
        }

        if ($status === 429 || in_array($code, [4, 17, 32, 613], true) || $status >= 500) {
            return new SocialPublishException($message, "meta_transient_{$code}", true, false, $metadata);
        }

        return new SocialPublishException($message, $code ? "meta_{$code}" : "http_{$status}", false, false, $metadata);
    }
}
