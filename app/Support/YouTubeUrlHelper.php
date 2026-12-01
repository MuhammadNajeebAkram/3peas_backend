<?php

namespace App\Support;

class YouTubeUrlHelper
{
    private const VIDEO_ID_PATTERN = '/^[A-Za-z0-9_-]{11}$/';

    private const ALLOWED_HOSTS = [
        'youtube.com',
        'www.youtube.com',
        'm.youtube.com',
        'youtu.be',
        'www.youtu.be',
        'youtube-nocookie.com',
        'www.youtube-nocookie.com',
    ];

    /**
     * Extract and validate an 11-character YouTube video ID from a supported URL or raw ID.
     * Rejects non-YouTube domains, arbitrary URLs, javascript URIs, and malformed IDs.
     */
    public static function extractVideoId(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }

        // Reject whitespace or HTML/script characters immediately
        if (preg_match('/[\s<>"\']/', $trimmed)) {
            return null;
        }

        // Direct 11-char video ID
        if (preg_match(self::VIDEO_ID_PATTERN, $trimmed)) {
            return $trimmed;
        }

        // Require explicit http/https URL
        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || ! in_array($host, self::ALLOWED_HOSTS, true)) {
            return null;
        }

        $path = trim((string) ($parts['path'] ?? ''), '/');
        $segments = $path === '' ? [] : explode('/', $path);

        $candidate = null;

        if ($host === 'youtu.be' || $host === 'www.youtu.be') {
            $candidate = count($segments) === 1 ? $segments[0] : null;
        } elseif (($segments[0] ?? '') === 'watch' && count($segments) === 1) {
            parse_str((string) ($parts['query'] ?? ''), $query);
            $candidate = is_string($query['v'] ?? null) ? $query['v'] : null;
        } elseif (in_array($segments[0] ?? '', ['embed', 'shorts', 'live'], true) && count($segments) === 2) {
            $candidate = $segments[1];
        }

        if (! is_string($candidate) || ! preg_match(self::VIDEO_ID_PATTERN, $candidate)) {
            return null;
        }

        return $candidate;
    }

    public static function canonicalWatchUrl(string $videoId): string
    {
        return 'https://www.youtube.com/watch?v='.$videoId;
    }

    public static function privacyEnhancedEmbedUrl(string $videoId): string
    {
        return 'https://www.youtube-nocookie.com/embed/'.$videoId.'?rel=0';
    }

    public static function defaultThumbnailUrl(string $videoId): string
    {
        return 'https://i.ytimg.com/vi/'.$videoId.'/hqdefault.jpg';
    }
}
