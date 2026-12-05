<?php

namespace App\Jobs;

use App\Http\Services\SocialMediaStudioService;
use App\Http\Services\SocialPublishing\FacebookPagePublisher;
use App\Http\Services\SocialPublishing\InstagramBusinessPublisher;
use App\Http\Services\SocialPublishing\MediaPreflightValidator;
use App\Http\Services\SocialPublishing\SocialPublishException;
use App\Models\SocialMediaAccount;
use App\Models\SocialPost;
use App\Models\SocialPostPublication;
use App\Models\SocialPostStatusLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class PublishSocialPostJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 90;
    public int $uniqueFor = 300;

    public function __construct(public readonly int $publicationId)
    {
    }

    public function uniqueId(): string
    {
        return "social_publication:{$this->publicationId}";
    }

    public function handle(
        SocialMediaStudioService $studioService,
        MediaPreflightValidator $mediaValidator,
        FacebookPagePublisher $fbPublisher,
        InstagramBusinessPublisher $igPublisher
    ): void {
        if (!config('services.meta.publishing_enabled', false)) {
            return;
        }

        $claimed = DB::transaction(function () use ($studioService) {
            /** @var SocialPostPublication|null $pub */
            $pub = SocialPostPublication::with(['post.items', 'account'])
                ->lockForUpdate()
                ->find($this->publicationId);

            if (!$pub) {
                return null;
            }

            if (in_array($pub->status, [
                SocialPostPublication::STATUS_PUBLISHED,
                SocialPostPublication::STATUS_SKIPPED,
            ], true)) {
                return null;
            }

            if ($pub->status === SocialPostPublication::STATUS_PROCESSING) {
                $isActive = $pub->last_attempt_at && $pub->last_attempt_at->greaterThan(now()->subSeconds(120));
                if ($isActive) {
                    return null;
                }

                // Stale processing lock indicates worker crash/restart mid-flight:
                // require reconciliation instead of silently hanging or blindly double-posting.
                $meta = is_array($pub->execution_metadata) ? $pub->execution_metadata : [];
                $meta['reconciliation_status'] = 'needs_reconciliation';
                $meta['interrupted_at'] = now()->toIso8601String();
                $pub->update([
                    'status' => SocialPostPublication::STATUS_FAILED,
                    'is_permanent_failure' => true,
                    'error_code' => 'worker_interrupted',
                    'error_message' => 'Worker restarted while publishing was in progress; reconciliation required.',
                    'execution_metadata' => $meta,
                ]);
                $this->refreshParentPostStatus($pub->social_post_id);
                return null;
            }

            $meta = is_array($pub->execution_metadata) ? $pub->execution_metadata : [];
            if (($meta['reconciliation_status'] ?? null) === 'needs_reconciliation') {
                return null;
            }

            $post = $pub->post;
            if (!$post || in_array($post->status, [
                SocialPost::STATUS_CANCELLED,
                SocialPost::STATUS_DRAFT,
                SocialPost::STATUS_REJECTED,
            ], true)) {
                $pub->update([
                    'status' => SocialPostPublication::STATUS_SKIPPED,
                    'error_code' => 'post_not_eligible',
                    'error_message' => 'Parent post is cancelled or no longer approved/scheduled.',
                ]);
                return null;
            }

            if (!in_array($post->status, [
                SocialPost::STATUS_APPROVED,
                SocialPost::STATUS_SCHEDULED,
                SocialPost::STATUS_PUBLISHING,
                SocialPost::STATUS_PARTIALLY_PUBLISHED,
            ], true)) {
                return null;
            }

            if ($post->scheduled_at_utc && $post->scheduled_at_utc->isFuture()) {
                return null;
            }

            if (!empty($post->approved_content_hash)) {
                $currentHash = $studioService->computeContentHash($post);
                if (!hash_equals($post->approved_content_hash, $currentHash)) {
                    $pub->update([
                        'status' => SocialPostPublication::STATUS_FAILED,
                        'is_permanent_failure' => true,
                        'error_code' => 'approval_hash_mismatch',
                        'error_message' => 'Post content changed after approval; execution aborted.',
                        'last_attempt_at' => now(),
                    ]);
                    $this->refreshParentPostStatus($post->id);
                    return null;
                }
            }

            $account = $pub->account;
            if (!$account) {
                $pub->update([
                    'status' => SocialPostPublication::STATUS_FAILED,
                    'is_permanent_failure' => true,
                    'error_code' => 'missing_account',
                    'error_message' => 'Target social media account does not exist.',
                    'last_attempt_at' => now(),
                ]);
                $this->refreshParentPostStatus($post->id);
                return null;
            }

            $expectedPlatform = $account->platform === SocialMediaAccount::PLATFORM_INSTAGRAM_BUSINESS
                ? SocialPostPublication::PLATFORM_INSTAGRAM
                : SocialPostPublication::PLATFORM_FACEBOOK;

            if ($pub->platform !== $expectedPlatform) {
                $pub->update([
                    'status' => SocialPostPublication::STATUS_FAILED,
                    'is_permanent_failure' => true,
                    'error_code' => 'platform_mismatch',
                    'error_message' => 'Publication platform does not match target account platform.',
                    'last_attempt_at' => now(),
                ]);
                $this->refreshParentPostStatus($post->id);
                return null;
            }

            $pub->update([
                'status' => SocialPostPublication::STATUS_PROCESSING,
                'attempt_count' => ((int) $pub->attempt_count) + 1,
                'last_attempt_at' => now(),
                'error_code' => null,
                'error_message' => null,
                'is_permanent_failure' => false,
            ]);

            if (in_array($post->status, [SocialPost::STATUS_SCHEDULED, SocialPost::STATUS_APPROVED], true)) {
                $from = $post->status;
                $post->update(['status' => SocialPost::STATUS_PUBLISHING]);
                $this->recordStatusLog($post->id, $from, SocialPost::STATUS_PUBLISHING, 'publishing_started');
            }

            return $pub->fresh(['post.items', 'account']);
        });

        if (!$claimed) {
            return;
        }

        try {
            $items = $mediaValidator->validate($claimed->post, $claimed->platform);
            $result = $claimed->platform === SocialPostPublication::PLATFORM_INSTAGRAM
                ? $igPublisher->publish($claimed->post, $claimed->account, $claimed, $items)
                : $fbPublisher->publish($claimed->post, $claimed->account, $claimed, $items);

            DB::transaction(function () use ($claimed, $result) {
                $pub = SocialPostPublication::lockForUpdate()->findOrFail($claimed->id);
                $pub->update([
                    'status' => SocialPostPublication::STATUS_PUBLISHED,
                    'external_post_id' => $result['external_post_id'],
                    'external_container_id' => $result['external_container_id'] ?? $pub->external_container_id,
                    'permalink' => $result['permalink'] ?? null,
                    'published_at' => now(),
                    'error_code' => null,
                    'error_message' => null,
                    'is_permanent_failure' => false,
                    'execution_metadata' => $result['execution_metadata'] ?? $pub->execution_metadata,
                ]);
                $this->refreshParentPostStatus($pub->social_post_id);
            });
        } catch (SocialPublishException $e) {
            $shouldRelease = false;

            DB::transaction(function () use ($claimed, $e, &$shouldRelease) {
                $pub = SocialPostPublication::lockForUpdate()->findOrFail($claimed->id);
                $mergedMeta = array_merge(
                    is_array($pub->execution_metadata) ? $pub->execution_metadata : [],
                    $e->getExecutionMetadata()
                );

                $canRetryTransient = $e->isTransient() && !$e->isAmbiguous() && (int) $pub->attempt_count < $this->tries;

                $pub->update([
                    'status' => $canRetryTransient ? SocialPostPublication::STATUS_QUEUED : SocialPostPublication::STATUS_FAILED,
                    'external_container_id' => $mergedMeta['container_id'] ?? $pub->external_container_id,
                    'error_code' => $e->getErrorCode(),
                    'error_message' => substr($e->getMessage(), 0, 1000),
                    'is_permanent_failure' => !$canRetryTransient,
                    'execution_metadata' => $mergedMeta,
                ]);

                $shouldRelease = $canRetryTransient;
                $this->refreshParentPostStatus($pub->social_post_id);
            });

            if ($shouldRelease) {
                $this->release(60 * max(1, (int) $claimed->attempt_count));
            }
        } catch (Throwable $e) {
            DB::transaction(function () use ($claimed, $e) {
                $pub = SocialPostPublication::lockForUpdate()->findOrFail($claimed->id);
                $pub->update([
                    'status' => SocialPostPublication::STATUS_FAILED,
                    'error_code' => 'unexpected_error',
                    'error_message' => substr($e->getMessage(), 0, 1000),
                    'is_permanent_failure' => true,
                ]);
                $this->refreshParentPostStatus($pub->social_post_id);
            });
        }
    }

    public function refreshParentPostStatus(int $postId): void
    {
        /** @var SocialPost|null $post */
        $post = SocialPost::with('publications')->lockForUpdate()->find($postId);
        if (!$post || $post->status === SocialPost::STATUS_CANCELLED) {
            return;
        }

        $activePubs = $post->publications->where('status', '!=', SocialPostPublication::STATUS_SKIPPED);
        if ($activePubs->isEmpty()) {
            return;
        }

        $total = $activePubs->count();
        $publishedCount = $activePubs->where('status', SocialPostPublication::STATUS_PUBLISHED)->count();
        $failedCount = $activePubs->where('status', SocialPostPublication::STATUS_FAILED)->count();
        $inFlightCount = $activePubs->whereIn('status', [
            SocialPostPublication::STATUS_PENDING,
            SocialPostPublication::STATUS_QUEUED,
            SocialPostPublication::STATUS_PROCESSING,
        ])->count();

        $nextStatus = $post->status;
        if ($inFlightCount > 0) {
            $nextStatus = $publishedCount > 0 ? SocialPost::STATUS_PARTIALLY_PUBLISHED : SocialPost::STATUS_PUBLISHING;
        } elseif ($publishedCount === $total) {
            $nextStatus = SocialPost::STATUS_PUBLISHED;
        } elseif ($publishedCount > 0 && $failedCount > 0) {
            $nextStatus = SocialPost::STATUS_PARTIALLY_PUBLISHED;
        } elseif ($failedCount === $total) {
            $nextStatus = SocialPost::STATUS_FAILED;
        }

        if ($nextStatus !== $post->status) {
            $from = $post->status;
            $post->update(['status' => $nextStatus]);
            $this->recordStatusLog($post->id, $from, $nextStatus, "publication_status_{$nextStatus}");
        }
    }

    private function recordStatusLog(int $postId, ?string $fromStatus, string $toStatus, string $action): void
    {
        SocialPostStatusLog::create([
            'social_post_id' => $postId,
            'actor_id' => null,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'action' => $action,
            'created_at' => now(),
        ]);
    }
}
