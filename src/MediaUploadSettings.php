<?php

namespace Omidsandi\Media;


class MediaUploadSettings
{
    protected static function storedLimits(): mixed
    {
        return config('omid-media.limits');
    }

    /** @return array<string, array{max_mb: int, extensions: list<string>}> */
    public static function defaults(): array
    {
        return [
            MediaAccept::IMAGE => ['max_mb' => 20, 'extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp']],
            MediaAccept::VIDEO => ['max_mb' => 100, 'extensions' => ['mp4', 'webm', 'mov', 'mpeg', 'avi']],
            MediaAccept::AUDIO => ['max_mb' => 50, 'extensions' => ['mp3', 'wav', 'ogg', 'm4a']],
            MediaAccept::DOCUMENT => ['max_mb' => 20, 'extensions' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt']],
            MediaAccept::ALL => ['max_mb' => 100, 'extensions' => [
                'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp',
                'mp4', 'webm', 'mov', 'mpeg', 'avi',
                'mp3', 'wav', 'ogg', 'm4a',
                'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt',
            ]],
        ];
    }

    /** @return array<string, array{max_mb: int, extensions: list<string>}> */
    public static function resolved(): array
    {
        $stored = static::storedLimits();
        if (! is_array($stored)) {
            return self::defaults();
        }

        $out = [];
        foreach (self::defaults() as $type => $default) {
            $row = is_array($stored[$type] ?? null) ? $stored[$type] : [];
            $out[$type] = [
                'max_mb' => self::clampMb($row['max_mb'] ?? $default['max_mb']),
                'extensions' => self::normalizeExtensions(
                    $row['extensions'] ?? $default['extensions'],
                    $default['extensions'],
                ),
            ];
        }

        return $out;
    }

    /** @return array{max_mb: int, extensions: list<string>, max_kb: int, label: string} */
    public static function forType(string $type): array
    {
        $type = MediaAccept::normalize($type);
        $all = self::resolved();
        $row = $all[$type] ?? $all[MediaAccept::IMAGE];

        return [
            ...$row,
            'max_kb' => $row['max_mb'] * 1024,
            'label' => MediaAccept::labels()[$type] ?? $type,
        ];
    }

    /**
     * @return array{0: list<string>, 1: array<string, string>, 2: int}
     */
    public static function uploadValidation(string $type): array
    {
        $type = MediaAccept::normalize($type);
        $cfg = self::forType($type);
        $maxKb = $cfg['max_kb'];

        $rules = match ($type) {
            MediaAccept::IMAGE => ['required', 'file', 'image', 'max:'.$maxKb],
            MediaAccept::VIDEO => [
                'required', 'file', 'max:'.$maxKb,
                'extensions:'.implode(',', $cfg['extensions']),
            ],
            MediaAccept::AUDIO => [
                'required', 'file', 'max:'.$maxKb,
                'extensions:'.implode(',', $cfg['extensions']),
            ],
            MediaAccept::DOCUMENT => [
                'required', 'file', 'max:'.$maxKb,
                'extensions:'.implode(',', $cfg['extensions']),
            ],
            default => [
                'required', 'file', 'max:'.$maxKb,
                'extensions:'.implode(',', $cfg['extensions']),
            ],
        };

        $messages = [
            'file.required' => 'فایل انتخاب نشده است.',
            'file.file' => 'فایل نامعتبر است.',
            'file.image' => 'فقط فایل تصویری مجاز است.',
            'file.max' => 'حجم فایل بیش از حد مجاز است (حداکثر '.$cfg['max_mb'].' مگابایت).',
            'file.mimes' => 'نوع فایل مجاز نیست.',
            'file.mimetypes' => 'نوع فایل مجاز نیست.',
            'file.extensions' => 'پسوند فایل مجاز نیست.',
            'file.uploaded' => 'آپلود فایل ناموفق بود. احتمالاً حجم از محدودیت PHP سرور بیشتر است (حداکثر '.ini_get('upload_max_filesize').').',
        ];

        return [$rules, $messages, $maxKb];
    }

    /** @return array<string, mixed> */
    public static function clientConfig(string $type): array
    {
        $type = MediaAccept::normalize($type);
        $cfg = self::forType($type);
        $extensions = $cfg['extensions'];
        $maxBytes = $cfg['max_mb'] * 1024 * 1024;

        return [
            'accept' => self::acceptAttribute($type, $extensions),
            'extensions' => $extensions,
            'mimes' => self::mimeList($type),
            'maxBytes' => $maxBytes,
            'maxMb' => $cfg['max_mb'],
            'hint' => self::hint($type, $cfg['max_mb'], $extensions),
            'label' => $cfg['label'],
        ];
    }

    /** Payload for Inertia + settings form. @return array<string, array<string, mixed>> */
    public static function clientPayload(): array
    {
        $payload = [];
        foreach (array_keys(self::defaults()) as $type) {
            $payload[$type] = self::clientConfig($type);
        }

        return $payload;
    }

    /** @return array<string, array{max_mb: int, extensions: string}> */
    public static function forAdminForm(mixed $stored = null): array
    {
        $resolved = is_array($stored) ? self::mergeStored($stored) : self::resolved();
        $out = [];
        foreach ($resolved as $type => $row) {
            $out[$type] = [
                'max_mb' => $row['max_mb'],
                'extensions' => implode(', ', $row['extensions']),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, array{max_mb?: mixed, extensions?: mixed}>  $input
     * @return array<string, array{max_mb: int, extensions: list<string>}>
     */
    public static function normalizeInput(array $input): array
    {
        $defaults = self::defaults();
        $out = [];

        foreach ($defaults as $type => $default) {
            $row = is_array($input[$type] ?? null) ? $input[$type] : [];
            $out[$type] = [
                'max_mb' => self::clampMb($row['max_mb'] ?? $default['max_mb']),
                'extensions' => self::normalizeExtensions(
                    $row['extensions'] ?? $default['extensions'],
                    $default['extensions'],
                ),
            ];
        }

        return $out;
    }

    /** @param  array<string, array{max_mb: int, extensions: list<string>}>  $stored */
    private static function mergeStored(array $stored): array
    {
        $out = self::defaults();
        foreach ($out as $type => $default) {
            $row = is_array($stored[$type] ?? null) ? $stored[$type] : [];
            $out[$type] = [
                'max_mb' => self::clampMb($row['max_mb'] ?? $default['max_mb']),
                'extensions' => self::normalizeExtensions(
                    $row['extensions'] ?? $default['extensions'],
                    $default['extensions'],
                ),
            ];
        }

        return $out;
    }

    private static function clampMb(mixed $value): int
    {
        $mb = (int) $value;

        return max(1, min(512, $mb));
    }

    /**
     * @param  mixed  $value
     * @param  list<string>  $fallback
     * @return list<string>
     */
    private static function normalizeExtensions(mixed $value, array $fallback): array
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = preg_split('/[\s,;|]+/', strtolower((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $out = [];
        foreach ($parts as $part) {
            $ext = ltrim(strtolower(trim((string) $part)), '.');
            if ($ext === '' || ! preg_match('/^[a-z0-9]{1,10}$/', $ext)) {
                continue;
            }
            $out[] = $ext;
        }

        return $out !== [] ? array_values(array_unique($out)) : $fallback;
    }

    /** @param  list<string>  $extensions */
    private static function acceptAttribute(string $type, array $extensions): string
    {
        $dots = implode(',', array_map(fn ($e) => '.'.$e, $extensions));

        return match ($type) {
            MediaAccept::IMAGE => $dots.',image/*',
            MediaAccept::VIDEO => $dots.',video/*',
            MediaAccept::AUDIO => $dots.',audio/*',
            MediaAccept::DOCUMENT => $dots.',application/pdf',
            default => $dots.',image/*,video/*,audio/*,application/pdf',
        };
    }

    /** @return list<string> */
    private static function mimeList(string $type): array
    {
        return match ($type) {
            MediaAccept::IMAGE => ['image/jpeg', 'image/jpg', 'image/pjpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp', 'image/svg+xml'],
            MediaAccept::VIDEO => ['video/mp4', 'video/webm', 'video/quicktime', 'video/mpeg', 'video/x-msvideo'],
            MediaAccept::AUDIO => ['audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/ogg', 'audio/mp4', 'audio/x-wav'],
            MediaAccept::DOCUMENT => ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'text/csv', 'text/plain'],
            default => [],
        };
    }

    /** @param  list<string>  $extensions */
    private static function hint(string $type, int $maxMb, array $extensions): string
    {
        $extLabel = implode('، ', array_slice($extensions, 0, 8));
        if (count($extensions) > 8) {
            $extLabel .= '…';
        }

        $label = MediaAccept::labels()[$type] ?? 'فایل';

        return "{$label} — حداکثر {$maxMb} مگابایت — {$extLabel}";
    }
}
