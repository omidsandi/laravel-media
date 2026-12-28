<?php

namespace Omidsandi\Media;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Storage;
use Throwable;

class Media extends Model
{
    protected $table = 'media';

    protected $fillable = [
        'folder_id',
        'disk',
        'path',
        'filename',
        'mime',
        'size',
        'width',
        'height',
        'alt',
        'owner_type',
        'owner_id',
    ];

    public function folder(): BelongsTo
    {
        return $this->belongsTo(MediaFolder::class, 'folder_id');
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeOwnedBy($query, Model $owner)
    {
        return $query
            ->where('owner_type', $owner->getMorphClass())
            ->where('owner_id', $owner->getKey());
    }

    public function isOwnedBy(?Model $owner): bool
    {
        if (! $owner) {
            return false;
        }

        return $this->owner_type === $owner->getMorphClass()
            && (int) $this->owner_id === (int) $owner->getKey();
    }

    /**
     * Public browser URL (/storage/uploads/...), absolutized to media_base_url when set.
     */
    public function url(): string
    {
        return static::publicUrl((string) $this->path);
    }

    /**
     * Chamber media host (APP_URL / MEDIA_BASE_URL). Empty only if neither is configured.
     */
    public static function mediaBaseUrl(): string
    {
        return rtrim((string) config('sites.media_base_url', config('app.url')), '/');
    }

    /**
     * Hosts whose absolute asset URLs should be rewritten onto media_base_url.
     *
     * @return list<string>
     */
    public static function hostsToRewrite(): array
    {
        $hosts = array_merge(
            config('sites.council_domains', []),
            config('sites.media_rewrite_hosts', []),
        );

        try {
            $requestHost = request()->getHost();
            if (is_string($requestHost) && $requestHost !== '') {
                $hosts[] = strtolower($requestHost);
            }
        } catch (Throwable) {
            // CLI / early boot — ignore.
        }

        $baseHost = strtolower((string) (parse_url(static::mediaBaseUrl(), PHP_URL_HOST) ?: ''));

        $normalized = [];
        foreach ($hosts as $host) {
            $host = strtolower(trim((string) $host));
            if ($host === '' || ($baseHost !== '' && $host === $baseHost)) {
                continue;
            }
            $normalized[$host] = $host;
        }

        return array_values($normalized);
    }

    /**
     * Browser-ready URL for any stored/legacy path (encoded, /storage prefixed).
     * Absolute URLs on council/legacy hosts are rewritten to MEDIA_BASE_URL.
     */
    public static function publicUrl(string $path): string
    {
        $path = trim($path);

        if ($path === '') {
            return '';
        }

        if (str_starts_with($path, '//')) {
            $path = 'https:'.$path;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            $host = strtolower((string) (parse_url($path, PHP_URL_HOST) ?: ''));
            $baseHost = strtolower((string) (parse_url(static::mediaBaseUrl(), PHP_URL_HOST) ?: ''));
            $pathOnly = (string) (parse_url($path, PHP_URL_PATH) ?: '');
            $query = parse_url($path, PHP_URL_QUERY);

            if ($host !== '' && in_array($host, static::hostsToRewrite(), true)) {
                $path = $pathOnly.($query ? '?'.$query : '');
            } elseif ($host !== '' && $host === $baseHost) {
                return $path;
            } else {
                // Unrelated absolute URL (CDN / external)
                return $path;
            }
        }

        $publicPath = static::encodePublicUrlPath(static::toPublicUrlPath($path));
        if ($publicPath === '') {
            return '';
        }

        return static::absolutizePublicPath($publicPath);
    }

    /**
     * Rewrite asset URLs inside HTML (post/page body) onto the media host.
     */
    public static function rewriteContentUrls(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $hosts = static::hostsToRewrite();
        if ($hosts !== []) {
            $hostPattern = '(?:'.implode('|', array_map(
                static fn (string $h) => preg_quote($h, '#'),
                $hosts
            )).')';

            $html = preg_replace_callback(
                '#(?:https?:)?//'.$hostPattern.'(/(?:storage|uploads|images)(?:/[^"\'\s<>\\\\]*)?)#iu',
                static fn (array $m): string => static::publicUrl($m[1]),
                $html
            ) ?? $html;
        }

        $html = preg_replace_callback(
            '#(\b(?:src|href|poster)=["\'])(/(?:storage|uploads)/[^"\']+)#iu',
            static fn (array $m): string => $m[1].static::publicUrl($m[2]),
            $html
        ) ?? $html;

        $html = preg_replace_callback(
            '#(\burl\(\s*["\']?)(/(?:storage|uploads)/[^"\')\s]+)(["\']?\s*\))#iu',
            static fn (array $m): string => $m[1].static::publicUrl($m[2]).$m[3],
            $html
        ) ?? $html;

        return $html;
    }

    private static function absolutizePublicPath(string $publicPath): string
    {
        if ($publicPath === '') {
            return '';
        }

        // Keep packaged public assets relative (same deploy serves /images on all hosts).
        if (str_starts_with($publicPath, '/images/') && ! str_starts_with($publicPath, '/images/uploads/')) {
            return $publicPath;
        }

        $base = static::mediaBaseUrl();
        if ($base === '') {
            return $publicPath;
        }

        if (str_starts_with($publicPath, '/storage/')
            || str_starts_with($publicPath, '/uploads/')
            || str_starts_with($publicPath, '/images/uploads/')) {
            return $base.$publicPath;
        }

        return $publicPath;
    }

    /**
     * Whether the file exists on the public disk (or legacy public/ path during migration).
     */
    public function fileExists(): bool
    {
        $diskPath = $this->diskRelativePath();
        if ($diskPath === '') {
            return false;
        }

        return static::diskPathExists($this->disk ?: 'public', $diskPath);
    }

    /**
     * Safe existence check for paths Flysystem may reject (Persian names, ZWNJ, legacy uploads).
     */
    public static function diskPathExists(string $disk, string $relativePath): bool
    {
        if (static::storagePathExists($disk, $relativePath)) {
            return true;
        }

        return static::nativePathExists($disk, $relativePath);
    }

    private static function storagePathExists(string $disk, string $relativePath): bool
    {
        try {
            return Storage::disk($disk)->exists($relativePath);
        } catch (Throwable) {
            return false;
        }
    }

    private static function nativePathExists(string $disk, string $relativePath): bool
    {
        $relativePath = str_replace('\\', '/', $relativePath);

        $roots = match ($disk) {
            'public' => [
                storage_path('app/public'),
                public_path(),
            ],
            default => [storage_path('app/'.$disk)],
        };

        foreach ($roots as $root) {
            $absolute = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            if (is_file($absolute)) {
                return true;
            }
        }

        if ($disk === 'public') {
            $viaLink = public_path('storage'.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
            if (is_file($viaLink)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Path relative to the public disk root, e.g. uploads/photos/a.jpg
     */
    public function diskRelativePath(): string
    {
        return static::toDiskRelativePath((string) $this->path);
    }

    /**
     * Normalize any stored/legacy path to a public-disk relative path.
     */
    public static function toDiskRelativePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        if (preg_match('#^https?://[^/]+(/.*)$#i', $path, $m)) {
            $path = rawurldecode($m[1]);
        }

        $path = strtok($path, '?') ?: $path;
        $path = rawurldecode($path);

        if (str_starts_with($path, '/storage/')) {
            $path = substr($path, strlen('/storage/'));
        }

        return ltrim($path, '/');
    }

    /**
     * Browser path including /storage prefix.
     */
    public static function toPublicUrlPath(string $path): string
    {
        $rel = static::toDiskRelativePath($path);
        if ($rel === '') {
            return '';
        }

        return '/storage/'.$rel;
    }

    /**
     * Encode each path segment so Persian/special filenames work in browsers.
     */
    private static function encodePublicUrlPath(string $path): string
    {
        if ($path === '') {
            return '';
        }

        $query = '';
        if (str_contains($path, '?')) {
            [$path, $query] = explode('?', $path, 2);
            $query = '?'.$query;
        }

        $parts = explode('/', $path);
        $encoded = array_map(static function (string $part): string {
            if ($part === '') {
                return '';
            }

            return rawurlencode(rawurldecode($part));
        }, $parts);

        return implode('/', $encoded).$query;
    }
}
