<?php

namespace Omidsandi\Media;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Keep media_folders / media aligned with the real library root:
 * storage/app/public/uploads
 */
class MediaLibrarySync
{
    public const ROOT = 'uploads';

    /** @var list<string> */
    private const SKIP_TOP_LEVEL = [
        'extracted',
    ];

    /**
     * @return array{folders: int, media_linked: int, media_imported: int}
     */
    public function sync(bool $importMissingFiles = true): array
    {
        $disk = Storage::disk('public');
        if (! $disk->exists(self::ROOT)) {
            $disk->makeDirectory(self::ROOT);
        }

        $foldersCreated = $this->syncFolders();
        $linked = $this->linkExistingMedia();
        $imported = $importMissingFiles ? $this->importMissingFiles() : 0;

        return [
            'folders' => $foldersCreated,
            'media_linked' => $linked,
            'media_imported' => $imported,
        ];
    }

    public function ensureFoldersFromDisk(): int
    {
        return $this->syncFolders();
    }

    /**
     * Remove empty directories under uploads (disk) and orphan empty media_folders rows.
     * Treats dirs that only contain junk (.DS_Store, Thumbs.db, .gitignore, …) as empty.
     *
     * @return array{disk: int, database: int}
     */
    public function pruneEmptyFolders(): array
    {
        $diskRemoved = $this->pruneEmptyDiskFolders();
        $dbRemoved = $this->pruneEmptyDatabaseFolders();

        return [
            'disk' => $diskRemoved,
            'database' => $dbRemoved,
        ];
    }

    /**
     * Delete media rows whose file no longer exists on disk.
     *
     * @return list<array{id: int, path: string}>
     */
    public function missingMediaRecords(): array
    {
        $missing = [];

        Media::query()
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$missing) {
                foreach ($rows as $media) {
                    try {
                        $exists = $media->fileExists();
                    } catch (Throwable) {
                        $exists = Media::diskPathExists(
                            (string) ($media->disk ?: 'public'),
                            $media->diskRelativePath(),
                        );
                    }

                    if (! $exists) {
                        $missing[] = [
                            'id' => (int) $media->id,
                            'path' => (string) $media->path,
                        ];
                    }
                }
            });

        return $missing;
    }

    /**
     * @return array{removed: int, paths: list<string>}
     */
    public function pruneMissingMedia(bool $dryRun = false): array
    {
        $records = $this->missingMediaRecords();
        $paths = array_column($records, 'path');

        if ($dryRun || $records === []) {
            return [
                'removed' => 0,
                'paths' => $paths,
            ];
        }

        $ids = array_column($records, 'id');
        $removed = Media::query()->whereIn('id', $ids)->delete();

        return [
            'removed' => $removed,
            'paths' => $paths,
        ];
    }

    /**
     * Remove missing media rows, then empty folders.
     *
     * @return array{media_removed: int, media_paths: list<string>, folders_disk: int, folders_database: int}
     */
    public function cleanup(bool $dryRun = false): array
    {
        $media = $this->pruneMissingMedia($dryRun);
        $folders = $dryRun
            ? ['disk' => 0, 'database' => 0]
            : $this->pruneEmptyFolders();

        return [
            'media_removed' => $media['removed'],
            'media_paths' => $media['paths'],
            'folders_disk' => $folders['disk'],
            'folders_database' => $folders['database'],
        ];
    }

    private function pruneEmptyDiskFolders(): int
    {
        $disk = Storage::disk('public');
        if (! $disk->exists(self::ROOT)) {
            return 0;
        }

        $directories = $disk->allDirectories(self::ROOT);
        // deepest paths first so parents become empty after children are removed
        usort($directories, fn ($a, $b) => strlen($b) <=> strlen($a) ?: strcmp($b, $a));

        $removed = 0;
        foreach ($directories as $absolute) {
            $relative = $this->relativeFromUploads($absolute);
            if ($relative === null || $relative === '') {
                continue;
            }

            $top = explode('/', $relative)[0] ?? '';
            if (in_array($top, self::SKIP_TOP_LEVEL, true)) {
                continue;
            }

            if (! $this->diskDirectoryIsPrunable($absolute)) {
                continue;
            }

            // Delete junk files first, then the directory.
            foreach ($disk->files($absolute) as $file) {
                if ($this->isJunkBasename(basename($file))) {
                    $disk->delete($file);
                }
            }

            if ($disk->exists($absolute) && $this->diskDirectoryIsPrunable($absolute)) {
                $disk->deleteDirectory($absolute);
                $removed++;
            }
        }

        return $removed;
    }

    private function pruneEmptyDatabaseFolders(): int
    {
        $removed = 0;

        // Repeat until stable: deleting a child may leave its parent empty.
        do {
            $batch = 0;
            $candidates = MediaFolder::query()
                ->whereDoesntHave('children')
                ->whereDoesntHave('media')
                ->orderByRaw('LENGTH(COALESCE(path, "")) DESC')
                ->get();

            foreach ($candidates as $folder) {
                $diskPath = $folder->diskPath();
                $disk = Storage::disk('public');

                if ($disk->exists($diskPath) && ! $this->diskDirectoryIsPrunable($diskPath)) {
                    continue;
                }

                if ($disk->exists($diskPath)) {
                    foreach ($disk->files($diskPath) as $file) {
                        if ($this->isJunkBasename(basename($file))) {
                            $disk->delete($file);
                        }
                    }
                    if ($this->diskDirectoryIsPrunable($diskPath)) {
                        $disk->deleteDirectory($diskPath);
                    }
                }

                $folder->delete();
                $batch++;
            }

            $removed += $batch;
        } while ($batch > 0);

        return $removed;
    }

    private function diskDirectoryIsPrunable(string $diskRelativePath): bool
    {
        $disk = Storage::disk('public');
        if (! $disk->exists($diskRelativePath)) {
            return true;
        }

        if ($disk->directories($diskRelativePath) !== []) {
            return false;
        }

        foreach ($disk->files($diskRelativePath) as $file) {
            if (! $this->isJunkBasename(basename($file))) {
                return false;
            }
        }

        return true;
    }

    private function isJunkBasename(string $name): bool
    {
        $name = trim($name);
        if ($name === '' || str_starts_with($name, '.')) {
            return true;
        }

        return in_array(strtolower($name), [
            'thumbs.db',
            'desktop.ini',
            '__macosx',
        ], true);
    }

    private function syncFolders(): int
    {
        $disk = Storage::disk('public');
        $created = 0;

        $directories = $disk->allDirectories(self::ROOT);
        // Ensure deterministic parent-before-child order (shortest path first)
        usort($directories, fn ($a, $b) => strlen($a) <=> strlen($b) ?: strcmp($a, $b));

        foreach ($directories as $absolute) {
            $relative = $this->relativeFromUploads($absolute);
            if ($relative === null || $relative === '') {
                continue;
            }

            $top = explode('/', $relative)[0] ?? '';
            if (in_array($top, self::SKIP_TOP_LEVEL, true)) {
                continue;
            }

            if ($this->ensureFolderPath($relative)) {
                $created++;
            }
        }

        return $created;
    }

    /**
     * Create folder chain for a path relative to uploads (e.g. "photos/2021").
     * Returns true if a new folder row was created.
     */
    public function ensureFolderPath(string $relativePath): bool
    {
        $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
        if ($relativePath === '') {
            return false;
        }

        $segments = array_values(array_filter(explode('/', $relativePath)));
        $parentId = null;
        $accum = [];
        $createdAny = false;

        foreach ($segments as $index => $segment) {
            $accum[] = $segment;
            $path = implode('/', $accum);

            $existing = MediaFolder::query()->where('path', $path)->first();
            if ($existing) {
                $parentId = $existing->id;

                continue;
            }

            $slug = $this->uniqueSlug($segment, $parentId);
            $folder = MediaFolder::query()->create([
                'parent_id' => $parentId,
                'name' => $segment,
                'slug' => $slug,
                'path' => $path,
                'sort' => $index,
            ]);
            $parentId = $folder->id;
            $createdAny = true;
        }

        return $createdAny;
    }

    public function folderIdForMediaPath(string $mediaPath): ?int
    {
        $relative = $this->relativeFromUploads($mediaPath);
        if ($relative === null || $relative === '') {
            return null;
        }

        $dir = trim(str_replace('\\', '/', dirname($relative)), '/.');
        if ($dir === '' || $dir === '.') {
            return null;
        }

        return MediaFolder::query()->where('path', $dir)->value('id');
    }

    public function diskPathForFolder(?MediaFolder $folder): string
    {
        if (! $folder || ! filled($folder->path)) {
            return self::ROOT;
        }

        return self::ROOT.'/'.trim(str_replace('\\', '/', (string) $folder->path), '/');
    }

    private function linkExistingMedia(): int
    {
        $updated = 0;

        Media::query()
            ->whereNull('folder_id')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$updated) {
                foreach ($rows as $media) {
                    $folderId = $this->folderIdForMediaPath((string) $media->path);
                    if (! $folderId) {
                        continue;
                    }
                    $media->folder_id = $folderId;
                    $media->save();
                    $updated++;
                }
            });

        return $updated;
    }

    private function importMissingFiles(): int
    {
        $disk = Storage::disk('public');
        $imported = 0;

        $files = $disk->allFiles(self::ROOT);
        foreach ($files as $path) {
            $relative = $this->relativeFromUploads($path);
            if ($relative === null) {
                continue;
            }

            $top = explode('/', $relative)[0] ?? '';
            if (in_array($top, self::SKIP_TOP_LEVEL, true)) {
                continue;
            }

            // Skip junk / hidden
            $basename = basename($path);
            if ($basename === '' || str_starts_with($basename, '.')) {
                continue;
            }

            if (Media::query()->where('path', $path)->exists()) {
                continue;
            }

            // Ensure parent folders exist
            $dir = trim(str_replace('\\', '/', dirname($relative)), '/.');
            if ($dir !== '' && $dir !== '.') {
                $this->ensureFolderPath($dir);
            }

            $absolute = $disk->path($path);
            $mime = is_file($absolute) ? (@mime_content_type($absolute) ?: null) : null;
            $size = is_file($absolute) ? filesize($absolute) : null;
            $width = null;
            $height = null;
            if ($mime && str_starts_with($mime, 'image/') && is_file($absolute)) {
                $info = @getimagesize($absolute);
                if ($info) {
                    $width = (int) $info[0];
                    $height = (int) $info[1];
                }
            }

            Media::query()->create([
                'disk' => 'public',
                'path' => $path,
                'filename' => $basename,
                'mime' => $mime,
                'size' => $size ?: null,
                'width' => $width,
                'height' => $height,
                'folder_id' => $this->folderIdForMediaPath($path),
            ]);
            $imported++;
        }

        return $imported;
    }

    private function relativeFromUploads(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === self::ROOT) {
            return '';
        }
        if (! str_starts_with($path, self::ROOT.'/')) {
            return null;
        }

        return substr($path, strlen(self::ROOT) + 1);
    }

    private function uniqueSlug(string $name, ?int $parentId): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            // Persian / unicode folder names
            $base = 'f-'.substr(md5($name), 0, 10);
        }

        $slug = $base;
        $i = 1;
        while (
            MediaFolder::query()
                ->where('parent_id', $parentId)
                ->where('slug', $slug)
                ->exists()
        ) {
            $slug = $base.'-'.$i;
            $i++;
        }

        return $slug;
    }
}
