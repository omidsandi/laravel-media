<?php

namespace Omidsandi\Media;

use Illuminate\Database\Eloquent\Builder;

class MediaAccept
{
    public const IMAGE = 'image';

    public const VIDEO = 'video';

    public const AUDIO = 'audio';

    public const DOCUMENT = 'document';

    public const ALL = 'all';

    /** @return list<string> */
    public static function keys(): array
    {
        return [self::IMAGE, self::VIDEO, self::AUDIO, self::DOCUMENT, self::ALL];
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            self::IMAGE => 'تصاویر',
            self::VIDEO => 'ویدیو',
            self::AUDIO => 'صوت',
            self::DOCUMENT => 'اسناد',
            self::ALL => 'همه فایل‌ها',
        ];
    }

    public static function normalize(?string $type, bool $imagesOnlyFallback = false): string
    {
        $type = $type ? strtolower(trim($type)) : '';
        if (in_array($type, self::keys(), true)) {
            return $type;
        }

        return $imagesOnlyFallback ? self::IMAGE : self::ALL;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(?array $only = null): array
    {
        $keys = $only ?: self::keys();
        $out = [];
        foreach ($keys as $key) {
            if (! isset(self::labels()[$key])) {
                continue;
            }
            $out[] = ['value' => $key, 'label' => self::labels()[$key]];
        }

        return $out;
    }

    public static function applyQuery(Builder $query, string $type): Builder
    {
        $type = self::normalize($type);

        return match ($type) {
            self::IMAGE => $query->where(function (Builder $q) {
                $q->where('mime', 'like', 'image/%')
                    ->orWhere('path', 'like', '%.jpg')
                    ->orWhere('path', 'like', '%.jpeg')
                    ->orWhere('path', 'like', '%.png')
                    ->orWhere('path', 'like', '%.gif')
                    ->orWhere('path', 'like', '%.webp')
                    ->orWhere('path', 'like', '%.svg')
                    ->orWhere('path', 'like', '%.bmp');
            }),
            self::VIDEO => $query->where(function (Builder $q) {
                $q->where('mime', 'like', 'video/%')
                    ->orWhere('path', 'like', '%.mp4')
                    ->orWhere('path', 'like', '%.webm')
                    ->orWhere('path', 'like', '%.mov')
                    ->orWhere('path', 'like', '%.mpeg')
                    ->orWhere('path', 'like', '%.avi');
            }),
            self::AUDIO => $query->where(function (Builder $q) {
                $q->where('mime', 'like', 'audio/%')
                    ->orWhere('path', 'like', '%.mp3')
                    ->orWhere('path', 'like', '%.wav')
                    ->orWhere('path', 'like', '%.ogg')
                    ->orWhere('path', 'like', '%.m4a');
            }),
            self::DOCUMENT => $query->where(function (Builder $q) {
                $q->where('mime', 'like', 'application/pdf%')
                    ->orWhere('mime', 'like', 'application/msword%')
                    ->orWhere('mime', 'like', 'application/vnd%')
                    ->orWhere('mime', 'like', 'text/%')
                    ->orWhere('path', 'like', '%.pdf')
                    ->orWhere('path', 'like', '%.doc')
                    ->orWhere('path', 'like', '%.docx')
                    ->orWhere('path', 'like', '%.xls')
                    ->orWhere('path', 'like', '%.xlsx')
                    ->orWhere('path', 'like', '%.csv')
                    ->orWhere('path', 'like', '%.txt');
            }),
            default => $query,
        };
    }

    /**
     * @return array{0: list<string>, 1: array<string, string>, 2: int}
     */
    public static function uploadValidation(string $type): array
    {
        return MediaUploadSettings::uploadValidation($type);
    }

    /** @return array<string, mixed> */
    public static function clientConfig(string $type): array
    {
        return MediaUploadSettings::clientConfig($type);
    }
}
