<?php

namespace App\Http\Services\SocialPublishing;

use App\Models\SocialMediaAccount;
use App\Models\SocialPost;
use App\Models\SocialPostPublication;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

class FacebookPagePublisher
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
        $pageId = (string) $account->external_account_id;
        $token = (string) $account->access_token_encrypted;
        $caption = $this->buildCaption($post);
        $metadata = is_array($publication->execution_metadata) ? $publication->execution_metadata : [];

        if ($items->count() === 1) {
            return $this->publishSinglePhoto($graphVersion, $pageId, $token, (string) $items->first()->rendered_cdn_url, $caption, $account, $metadata);
        }

        return $this->publishCarousel($graphVersion, $pageId, $token, $items, $caption, $account, $metadata);
    }

    public function reconcile(SocialMediaAccount $account, SocialPostPublication $publication): array
    {
        $this->assertAccountValid($account);
        $graphVersion = trim((string) config('services.meta.graph_version', 'v27.0')) ?: 'v27.0';
        $pageId = (string) $account->external_account_id;
        $token = (string) $account->access_token_encrypted;

        $response = Http::withToken($token)
            ->timeout(12)
            ->get(sprintf('%s/%s/%s/published_posts', self::GRAPH_BASE_URL, $graphVersion, $pageId), [
                'fields' => 'id,message,permalink_url,created_time',
                'limit' => 10,
            ]);

        if (!$response->successful()) {
            throw $this->mapMetaError($response->status(), $response->json(), $account, false);
        }

        $expectedCaption = $publication->post ? $this->buildCaption($publication->post) : '';
        $windowStart = $publication->last_attempt_at
            ? $publication->last_attempt_at->copy()->subMinutes(5)
            : now()->subHours(24);

        foreach ($response->json('data', []) as $row) {
            $msg = trim((string) ($row['message'] ?? ''));
            $created = !empty($row['created_time']) ? Carbon::parse($row['created_time']) : null;
            $inWindow = !$created || $created->greaterThanOrEqualTo($windowStart);

            if ($inWindow && !empty($row['id']) && ($expectedCaption === '' || $msg === $expectedCaption)) {
                return [
                    'found' => true,
                    'external_post_id' => (string) $row['id'],
                    'permalink' => $row['permalink_url'] ?? null,
                ];
            }
        }

        return ['found' => false];
    }

    private function publishSinglePhoto(
        string $graphVersion,
        string $pageId,
        string $token,
        string $imageUrl,
        string $caption,
        SocialMediaAccount $account,
        array $metadata
    ): array {
        $endpoint = sprintf('%s/%s/%s/photos', self::GRAPH_BASE_URL, $graphVersion, $pageId);

        try {
            $response = Http::withToken($token)
                ->timeout(20)
                ->asForm()
                ->post($endpoint, [
                    'url' => $imageUrl,
                    'caption' => $caption,
                    'published' => 'true',
                ]);
        } catch (ConnectionException $e) {
            throw new SocialPublishException(
                'Facebook photo publish request timed out; reconciliation required before retrying.',
                'ambiguous_timeout',
                false,
                true,
                array_merge($metadata, ['reconciliation_status' => 'needs_reconciliation', 'stage' => 'fb_single_photo']),
                $e
            );
        }

        if (!$response->successful()) {
            throw $this->mapMetaError($response->status(), $response->json(), $account, false, $metadata);
        }

        $externalPostId = (string) ($response->json('post_id') ?: $response->json('id') ?: '');
        if ($externalPostId === '') {
            throw new SocialPublishException(
                'Facebook returned an ambiguous response without a post ID.',
                'ambiguous_response',
                false,
                true,
                array_merge($metadata, ['reconciliation_status' => 'needs_reconciliation'])
            );
        }

        return [
            'external_post_id' => $externalPostId,
            'external_container_id' => $response->json('id') ? (string) $response->json('id') : null,
            'permalink' => null,
            'execution_metadata' => array_merge($metadata, ['reconciliation_status' => 'none', 'stage' => 'completed']),
        ];
    }

    private function publishCarousel(
        string $graphVersion,
        string $pageId,
        string $token,
        Collection $items,
        string $caption,
        SocialMediaAccount $account,
        array $metadata
    ): array {
        $uploadedPhotoIds = is_array($metadata['uploaded_photo_ids'] ?? null) ? $metadata['uploaded_photo_ids'] : [];
        $photosEndpoint = sprintf('%s/%s/%s/photos', self::GRAPH_BASE_URL, $graphVersion, $pageId);

        foreach ($items as $idx => $item) {
            $key = (string) $item->slide_order;
            if (!empty($uploadedPhotoIds[$key])) {
                continue;
            }

            try {
                $uploadRes = Http::withToken($token)
                    ->timeout(20)
                    ->asForm()
                    ->post($photosEndpoint, [
                        'url' => (string) $item->rendered_cdn_url,
                        'published' => 'false',
                    ]);
            } catch (ConnectionException $e) {
                throw new SocialPublishException(
                    "Facebook unpublished photo upload timed out on slide {$item->slide_order}.",
                    'fb_photo_upload_timeout',
                    true,
                    false,
                    array_merge($metadata, ['uploaded_photo_ids' => $uploadedPhotoIds]),
                    $e
                );
            }

            if (!$uploadRes->successful() || empty($uploadRes->json('id'))) {
                throw $this->mapMetaError(
                    $uploadRes->status(),
                    $uploadRes->json(),
                    $account,
                    false,
                    array_merge($metadata, ['uploaded_photo_ids' => $uploadedPhotoIds])
                );
            }

            $uploadedPhotoIds[$key] = (string) $uploadRes->json('id');
        }

        $feedPayload = ['message' => $caption];
        $orderedIdx = 0;
        foreach ($items as $item) {
            $photoId = $uploadedPhotoIds[(string) $item->slide_order] ?? null;
            if ($photoId) {
                $feedPayload["attached_media[{$orderedIdx}]"] = json_encode(['media_fbid' => $photoId]);
                $orderedIdx++;
            }
        }

        $feedEndpoint = sprintf('%s/%s/%s/feed', self::GRAPH_BASE_URL, $graphVersion, $pageId);
        $nextMetadata = array_merge($metadata, ['uploaded_photo_ids' => $uploadedPhotoIds]);

        try {
            $feedRes = Http::withToken($token)
                ->timeout(20)
                ->asForm()
                ->post($feedEndpoint, $feedPayload);
        } catch (ConnectionException $e) {
            throw new SocialPublishException(
                'Facebook carousel feed publish timed out; reconciliation required before retrying.',
                'ambiguous_timeout',
                false,
                true,
                array_merge($nextMetadata, ['reconciliation_status' => 'needs_reconciliation', 'stage' => 'fb_carousel_feed']),
                $e
            );
        }

        if (!$feedRes->successful()) {
            throw $this->mapMetaError($feedRes->status(), $feedRes->json(), $account, false, $nextMetadata);
        }

        $postId = (string) ($feedRes->json('id') ?? '');
        if ($postId === '') {
            throw new SocialPublishException(
                'Facebook feed publish returned an ambiguous response without a post ID.',
                'ambiguous_response',
                false,
                true,
                array_merge($nextMetadata, ['reconciliation_status' => 'needs_reconciliation'])
            );
        }

        return [
            'external_post_id' => $postId,
            'external_container_id' => null,
            'permalink' => null,
            'execution_metadata' => array_merge($nextMetadata, ['reconciliation_status' => 'none', 'stage' => 'completed']),
        ];
    }

    private function assertAccountValid(SocialMediaAccount $account): void
    {
        if ($account->platform !== SocialMediaAccount::PLATFORM_FACEBOOK_PAGE) {
            throw new SocialPublishException('Target account is not a Facebook Page.', 'platform_mismatch', false);
        }
        if ($account->status !== SocialMediaAccount::STATUS_ACTIVE || !$account->has_token || empty($account->access_token_encrypted)) {
            throw new SocialPublishException('Facebook Page account is disconnected or inactive.', 'account_inactive', false);
        }
        if ($account->token_expires_at && $account->token_expires_at->isPast()) {
            throw new SocialPublishException('Facebook Page token has expired.', 'token_expired', false);
        }
        if (is_array($account->scopes) && !empty($account->scopes) && !in_array('pages_manage_posts', $account->scopes, true)) {
            throw new SocialPublishException('Facebook Page account is missing pages_manage_posts permission.', 'missing_permission', false);
        }
    }

    private function buildCaption(SocialPost $post): string
    {
        return trim(implode("\n\n", array_filter([
            trim((string) ($post->caption_fb ?? '')),
            trim((string) ($post->hashtags ?? '')),
        ])));
    }

    private function mapMetaError(int $status, mixed $json, SocialMediaAccount $account, bool $isAmbiguous, array $metadata = []): SocialPublishException
    {
        $error = is_array($json) ? ($json['error'] ?? []) : [];
        $code = (int) ($error['code'] ?? 0);
        $subcode = (int) ($error['error_subcode'] ?? 0);
        $message = substr(trim((string) ($error['message'] ?? "Meta API returned HTTP {$status}.")), 0, 400);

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

        return new SocialPublishException($message, $code ? "meta_{$code}" : "http_{$status}", false, $isAmbiguous, $metadata);
    }
}
