<?php

namespace App\Console\Commands;

use App\Jobs\PublishSocialPostJob;
use App\Models\SocialPost;
use App\Models\SocialPostPublication;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DispatchScheduledSocialPosts extends Command
{
    protected $signature = 'social-studio:dispatch-scheduled';

    protected $description = 'Dispatch queued publishing jobs for due scheduled Social Media Studio posts';

    public function handle(): int
    {
        if (!config('services.meta.publishing_enabled', false)) {
            $this->info('Social Media Studio publishing is disabled (SOCIAL_STUDIO_PUBLISHING_ENABLED=false).');
            return self::SUCCESS;
        }

        $duePostIds = SocialPost::query()
            ->where('status', SocialPost::STATUS_SCHEDULED)
            ->whereNotNull('scheduled_at_utc')
            ->where('scheduled_at_utc', '<=', now())
            ->pluck('id');

        $dispatched = 0;

        foreach ($duePostIds as $postId) {
            $publicationIdsToDispatch = DB::transaction(function () use ($postId) {
                $post = SocialPost::lockForUpdate()->find($postId);
                if (!$post || $post->status !== SocialPost::STATUS_SCHEDULED) {
                    return [];
                }
                if (!$post->scheduled_at_utc || $post->scheduled_at_utc->isFuture()) {
                    return [];
                }

                $pubs = SocialPostPublication::query()
                    ->where('social_post_id', $post->id)
                    ->where('status', SocialPostPublication::STATUS_PENDING)
                    ->lockForUpdate()
                    ->get();

                if ($pubs->isEmpty()) {
                    return [];
                }

                $ids = [];
                foreach ($pubs as $pub) {
                    $pub->update(['status' => SocialPostPublication::STATUS_QUEUED]);
                    $ids[] = $pub->id;
                }

                return $ids;
            });

            foreach ($publicationIdsToDispatch as $pubId) {
                PublishSocialPostJob::dispatch($pubId)->afterCommit();
                $dispatched++;
            }
        }

        $this->info("Dispatched {$dispatched} social publication job(s).");

        return self::SUCCESS;
    }
}
