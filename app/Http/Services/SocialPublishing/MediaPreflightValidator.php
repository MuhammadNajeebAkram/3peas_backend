<?php

namespace App\Http\Services\SocialPublishing;

use App\Models\SocialPost;
use App\Models\SocialPostItem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

class MediaPreflightValidator
{
    /**
     * Validates slide ordering, dimensions, public HTTPS CDN URLs, and Meta-fetchable JPEG headers.
     *
     * @return Collection<int, SocialPostItem>
     */
    public function validate(SocialPost $post, string $platform): Collection
    {
        $items = $post->items()->orderBy('slide_order')->orderBy('id')->get();

        if ($items->isEmpty()) {
            throw new SocialPublishException('No rendered slides found for this post.', 'missing_slides', false);
        }

        if ($post->format === SocialPost::FORMAT_SINGLE && $items->count() !== 1) {
            throw new SocialPublishException('Single-image post must have exactly 1 slide.', 'invalid_slide_count', false);
        }

        if ($post->format === SocialPost::FORMAT_CAROUSEL && ($items->count() < 1 || $items->count() > 10)) {
            throw new SocialPublishException('Carousel post must have between 1 and 10 slides.', 'carousel_limit_exceeded', false);
        }

        if ($platform === 'instagram' && $items->count() > 10) {
            throw new SocialPublishException('Instagram carousel supports at most 10 slides.', 'carousel_limit_exceeded', false);
        }

        foreach ($items as $idx => $item) {
            $expectedOrder = $idx + 1;
            if ((int) $item->slide_order !== $expectedOrder) {
                throw new SocialPublishException(
                    "Slide ordering is invalid (expected {$expectedOrder}, got {$item->slide_order}).",
                    'invalid_slide_order',
                    false
                );
            }

            $cdnUrl = trim((string) ($item->rendered_cdn_url ?? ''));
            if ($cdnUrl === '' || !filter_var($cdnUrl, FILTER_VALIDATE_URL) || !str_starts_with(strtolower($cdnUrl), 'https://')) {
                throw new SocialPublishException(
                    "Slide {$expectedOrder} does not have a valid public HTTPS CDN URL.",
                    'invalid_media_url',
                    false
                );
            }

            if (empty($item->rendered_s3_key)) {
                throw new SocialPublishException(
                    "Slide {$expectedOrder} is missing its S3 object key.",
                    'missing_s3_key',
                    false
                );
            }

            $width = (int) ($item->width ?? 0);
            $height = (int) ($item->height ?? 0);
            if ($width <= 0 || $height <= 0 || !in_array("{$width}x{$height}", ['1080x1080', '1080x1350'], true)) {
                throw new SocialPublishException(
                    "Slide {$expectedOrder} has unsupported dimensions ({$width}x{$height}). Expected 1080x1080 or 1080x1350.",
                    'invalid_dimensions',
                    false
                );
            }

            try {
                $head = Http::withHeaders(['User-Agent' => 'facebookexternalhit/1.1'])
                    ->timeout(10)
                    ->head($cdnUrl);
            } catch (ConnectionException $e) {
                throw new SocialPublishException(
                    "Unable to reach CDN asset for slide {$expectedOrder}: {$e->getMessage()}",
                    'media_unreachable',
                    true,
                    false,
                    [],
                    $e
                );
            }

            if ($head->status() >= 500) {
                throw new SocialPublishException(
                    "CDN returned server error ({$head->status()}) for slide {$expectedOrder}.",
                    'media_server_error',
                    true
                );
            }

            if (!$head->successful()) {
                throw new SocialPublishException(
                    "CDN asset for slide {$expectedOrder} is not accessible (HTTP {$head->status()}).",
                    'media_not_found',
                    false
                );
            }

            $contentType = strtolower(trim(explode(';', (string) $head->header('Content-Type'))[0]));
            if ($contentType !== '' && !in_array($contentType, ['image/jpeg', 'image/jpg'], true)) {
                throw new SocialPublishException(
                    "Slide {$expectedOrder} asset is not a JPEG image (Content-Type: {$contentType}).",
                    'invalid_image_mime',
                    false
                );
            }
        }

        return $items;
    }
}
