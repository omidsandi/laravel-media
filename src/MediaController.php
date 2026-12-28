<?php

namespace Omidsandi\Media;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MediaController
{
    public function __construct(private readonly MediaLibrarySync $library)
    {
    }

    public function browse(Request $request): JsonResponse
    {
        // Only bootstrap once if library was never synced — never scan disk on every click.
        if (MediaFolder::query()->whereNotNull('path')->doesntExist()) {
            $this->library->sync(importMissingFiles: false);
        }

        return response()->json([
            'media' => $this->paginateMedia($request, 36),
            'type' => MediaAccept::normalize(
                $request->get('type'),
                $request->boolean('images_only')
            ),
            'type_options' => MediaAccept::options(),
            'current_folder' => $this->serializeFolder(
                $request->filled('folder_id') && ! in_array($request->get('folder_id'), ['root', 'all'], true)
                    ? MediaFolder::query()->find($request->integer('folder_id'))
                    : null
            ),
            'breadcrumbs' => $this->breadcrumbs($request->get('folder_id')),
        ]);
    }

    public function foldersTree(): JsonResponse
    {
        if (MediaFolder::query()->whereNotNull('path')->doesntExist()) {
            $this->library->sync(importMissingFiles: false);
        }

        return response()->json([
            'folders' => $this->folderTree(),
        ]);
    }

    public function upload(Request $request): JsonResponse
    {
        $type = MediaAccept::normalize(
            $request->input('type'),
            $request->boolean('images_only', false)
        );

        $file = $request->file('file');
        if ($file instanceof UploadedFile && ! $file->isValid()) {
            throw ValidationException::withMessages([
                'file' => [$this->describeUploadError($file)],
            ]);
        }

        [$fileRules, $messages] = MediaAccept::uploadValidation($type);

        $data = $request->validate([
            'file' => $fileRules,
            'alt' => ['nullable', 'string', 'max:255'],
            'folder_id' => ['nullable', 'integer', 'exists:media_folders,id'],
            'type' => ['nullable', 'string'],
        ], $messages);

        $media = $this->storeUploadedFile($request->file('file'), $data['alt'] ?? null, $data['folder_id'] ?? null);

        return response()->json(['media' => $this->serialize($media->fresh())], 201);
    }

    public function uploadCropped(Request $request): JsonResponse
    {
        $data = $request->validate([
            'image' => ['required', 'string'],
            'filename' => ['nullable', 'string', 'max:255'],
            'alt' => ['nullable', 'string', 'max:255'],
            'folder_id' => ['nullable', 'integer', 'exists:media_folders,id'],
            'media_id' => ['nullable', 'integer', 'exists:media,id'],
        ]);

        [$ext, $binary] = $this->decodeDataUrl($data['image']);

        $name = Str::slug(pathinfo($data['filename'] ?? 'image', PATHINFO_FILENAME)) ?: 'image';
        $filename = $name.'-'.Str::lower(Str::random(8)).'.'.$ext;
        $folder = ! empty($data['folder_id'])
            ? MediaFolder::query()->find($data['folder_id'])
            : null;
        $dir = $this->library->diskPathForFolder($folder);
        $path = trim($dir, '/').'/'.$filename;

        Storage::disk('public')->put($path, $binary);
        [$width, $height] = $this->imageSizeFromBinary($binary);

        if (! empty($data['media_id'])) {
            $media = Media::query()->findOrFail($data['media_id']);
            $this->deleteFileIfOwned($media);
            $media->fill([
                'path' => $path,
                'filename' => $data['filename'] ?? $media->filename ?? $filename,
                'mime' => 'image/'.($ext === 'jpg' ? 'jpeg' : $ext),
                'size' => strlen($binary),
                'width' => $width,
                'height' => $height,
                'alt' => array_key_exists('alt', $data) ? ($data['alt'] ?: null) : $media->alt,
                'folder_id' => array_key_exists('folder_id', $data) ? $data['folder_id'] : $media->folder_id,
            ])->save();
        } else {
            $media = Media::query()->create([
                'disk' => 'public',
                'path' => $path,
                'filename' => $data['filename'] ?? $filename,
                'mime' => 'image/'.($ext === 'jpg' ? 'jpeg' : $ext),
                'size' => strlen($binary),
                'width' => $width,
                'height' => $height,
                'alt' => $data['alt'] ?? null,
                'folder_id' => $data['folder_id'] ?? null,
            ]);
        }

        return response()->json(['media' => $this->serialize($media->fresh())], 201);
    }

    public function update(Request $request, Media $media): JsonResponse
    {
        $data = $request->validate([
            'filename' => ['nullable', 'string', 'max:255'],
            'alt' => ['nullable', 'string', 'max:255'],
            'folder_id' => ['nullable', 'integer', 'exists:media_folders,id'],
        ]);

        $media->fill([
            'filename' => $data['filename'] ?? $media->filename,
            'alt' => array_key_exists('alt', $data) ? ($data['alt'] ?: null) : $media->alt,
            'folder_id' => array_key_exists('folder_id', $data) ? $data['folder_id'] : $media->folder_id,
        ])->save();

        return response()->json(['media' => $this->serialize($media->fresh())]);
    }

    public function destroy(Request $request, Media $media): RedirectResponse|JsonResponse
    {
        $this->deleteFileIfOwned($media);
        $media->delete();

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['ok' => true]);
        }

        return back()->with('success', 'رسانه حذف شد.');
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:media,id'],
        ]);

        $items = Media::query()->whereIn('id', $data['ids'])->get();
        foreach ($items as $media) {
            $this->deleteFileIfOwned($media);
            $media->delete();
        }

        return response()->json([
            'ok' => true,
            'deleted' => $items->count(),
        ]);
    }

    public function bulkMove(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:media,id'],
            'folder_id' => ['nullable', 'integer', 'exists:media_folders,id'],
        ]);

        $folderId = $data['folder_id'] ?? null;
        $updated = Media::query()
            ->whereIn('id', $data['ids'])
            ->update(['folder_id' => $folderId]);

        return response()->json([
            'ok' => true,
            'moved' => $updated,
            'folder_id' => $folderId,
        ]);
    }

    public function storeFolder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'parent_id' => ['nullable', 'integer', 'exists:media_folders,id'],
        ]);

        $name = trim($data['name']);
        $parent = ! empty($data['parent_id'])
            ? MediaFolder::query()->find($data['parent_id'])
            : null;

        $relative = $parent?->path
            ? trim($parent->path, '/').'/'.$name
            : $name;

        if (MediaFolder::query()->where('path', $relative)->exists()) {
            return response()->json(['message' => 'پوشه‌ای با این نام از قبل وجود دارد.'], 422);
        }

        $baseSlug = Str::slug($name);
        if ($baseSlug === '') {
            $baseSlug = 'f-'.substr(md5($name), 0, 10);
        }
        $slug = $baseSlug;
        $i = 1;
        while (
            MediaFolder::query()
                ->where('parent_id', $data['parent_id'] ?? null)
                ->where('slug', $slug)
                ->exists()
        ) {
            $slug = $baseSlug.'-'.$i;
            $i++;
        }

        $folder = MediaFolder::query()->create([
            'name' => $name,
            'parent_id' => $data['parent_id'] ?? null,
            'slug' => $slug,
            'path' => $relative,
            'sort' => (int) MediaFolder::query()->where('parent_id', $data['parent_id'] ?? null)->max('sort') + 1,
        ]);

        Storage::disk('public')->makeDirectory($folder->diskPath());

        return response()->json(['folder' => $this->serializeFolder($folder), 'folders' => $this->folderTree()], 201);
    }

    public function updateFolder(Request $request, MediaFolder $folder): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'parent_id' => ['nullable', 'integer', 'exists:media_folders,id'],
        ]);

        if (($data['parent_id'] ?? null) == $folder->id) {
            return response()->json(['message' => 'پوشه نمی‌تواند والد خودش باشد.'], 422);
        }

        $oldDiskPath = $folder->diskPath();
        $name = trim($data['name']);
        $parent = ! empty($data['parent_id'])
            ? MediaFolder::query()->find($data['parent_id'])
            : null;
        $newRelative = $parent?->path
            ? trim($parent->path, '/').'/'.$name
            : $name;

        $folder->fill([
            'name' => $name,
            'parent_id' => $data['parent_id'] ?? null,
            'slug' => Str::slug($name) ?: $folder->slug,
            'path' => $newRelative,
        ])->save();

        $newDiskPath = $folder->diskPath();
        if ($oldDiskPath !== $newDiskPath && Storage::disk('public')->exists($oldDiskPath)) {
            Storage::disk('public')->move($oldDiskPath, $newDiskPath);
        } else {
            Storage::disk('public')->makeDirectory($newDiskPath);
        }

        return response()->json(['folder' => $this->serializeFolder($folder->fresh()), 'folders' => $this->folderTree()]);
    }

    public function destroyFolder(MediaFolder $folder): JsonResponse
    {
        Media::query()->where('folder_id', $folder->id)->update(['folder_id' => $folder->parent_id]);
        $folder->delete();

        return response()->json(['ok' => true, 'folders' => $this->folderTree()]);
    }

    private function paginateMedia(Request $request, int $default = 24)
    {
        $search = trim((string) $request->get('search', ''));
        $folderId = $request->get('folder_id');
        $perPage = max(1, min(500, $request->integer('per_page', $default)));

        return Media::query()
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($inner) use ($search) {
                    $inner->where('filename', 'like', "%{$search}%")
                        ->orWhere('path', 'like', "%{$search}%")
                        ->orWhere('alt', 'like', "%{$search}%");
                });
            }, function ($q) use ($folderId) {
                if ($folderId === 'root' || $folderId === '' || $folderId === null) {
                    $q->whereNull('folder_id');
                } elseif ($folderId !== 'all') {
                    $q->where('folder_id', (int) $folderId);
                }
            })
            ->when(true, function ($q) use ($request) {
                $type = MediaAccept::normalize(
                    $request->get('type'),
                    $request->boolean('images_only')
                );
                MediaAccept::applyQuery($q, $type);
            })
            ->latest()
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (Media $m) => $this->serialize($m));
    }

    private function storeUploadedFile(UploadedFile $file, ?string $alt, ?int $folderId = null): Media
    {
        $folder = $folderId ? MediaFolder::query()->find($folderId) : null;
        $dir = $this->library->diskPathForFolder($folder);
        $path = $file->store($dir, 'public');
        $mime = $file->getClientMimeType() ?: $file->getMimeType();
        $width = null;
        $height = null;
        if ($mime && str_starts_with($mime, 'image/')) {
            [$width, $height] = $this->imageSizeFromPath(Storage::disk('public')->path($path));
        }

        return Media::query()->create([
            'disk' => 'public',
            'path' => $path,
            'filename' => $file->getClientOriginalName(),
            'mime' => $mime,
            'size' => $file->getSize(),
            'width' => $width,
            'height' => $height,
            'alt' => $alt,
            'folder_id' => $folderId,
        ]);
    }

    private function folderTree(): array
    {
        $all = MediaFolder::query()
            ->orderBy('sort')
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name', 'slug', 'path', 'sort']);

        $counts = Media::query()
            ->selectRaw('folder_id, COUNT(*) as aggregate')
            ->whereNotNull('folder_id')
            ->groupBy('folder_id')
            ->pluck('aggregate', 'folder_id');

        $byParent = [];
        foreach ($all as $folder) {
            $byParent[$folder->parent_id ?? 0][] = $folder;
        }

        $build = function (?int $parentId) use (&$build, $byParent, $counts): array {
            $key = $parentId ?? 0;
            $nodes = [];
            foreach ($byParent[$key] ?? [] as $folder) {
                $nodes[] = [
                    'id' => $folder->id,
                    'parent_id' => $folder->parent_id,
                    'name' => $folder->name,
                    'slug' => $folder->slug,
                    'path' => $folder->path,
                    'media_count' => (int) ($counts[$folder->id] ?? 0),
                    'children' => $build($folder->id),
                ];
            }

            return $nodes;
        };

        return $build(null);
    }

    private function breadcrumbs(mixed $folderId): array
    {
        if (! $folderId || $folderId === 'root' || $folderId === 'all') {
            return [['id' => null, 'name' => 'ریشه']];
        }

        $folder = MediaFolder::query()->find((int) $folderId);
        if (! $folder) {
            return [['id' => null, 'name' => 'ریشه']];
        }

        $crumbs = [['id' => null, 'name' => 'ریشه']];

        if (filled($folder->path)) {
            $segments = explode('/', str_replace('\\', '/', (string) $folder->path));
            $accum = [];
            $paths = [];
            foreach ($segments as $segment) {
                if ($segment === '') {
                    continue;
                }
                $accum[] = $segment;
                $paths[] = implode('/', $accum);
            }
            $byPath = MediaFolder::query()
                ->whereIn('path', $paths)
                ->get(['id', 'name', 'path'])
                ->keyBy('path');
            foreach ($paths as $path) {
                $row = $byPath->get($path);
                if ($row) {
                    $crumbs[] = [
                        'id' => $row->id,
                        'name' => $row->name,
                        'path' => $row->path,
                    ];
                }
            }

            return $crumbs;
        }

        $stack = [];
        $orderedIds = [];
        $currentId = $folder->parent_id;
        $guard = 0;
        while ($currentId && $guard < 50) {
            $orderedIds[] = $currentId;
            $currentId = MediaFolder::query()->whereKey($currentId)->value('parent_id');
            $guard++;
        }
        $orderedIds = array_reverse($orderedIds);
        $orderedIds[] = $folder->id;

        $rows = MediaFolder::query()
            ->whereIn('id', $orderedIds)
            ->get(['id', 'name', 'path'])
            ->keyBy('id');

        foreach ($orderedIds as $id) {
            $row = $rows->get($id);
            if ($row) {
                $stack[] = [
                    'id' => $row->id,
                    'name' => $row->name,
                    'path' => $row->path,
                ];
            }
        }

        return array_merge($crumbs, $stack);
    }

    private function serializeFolder(?MediaFolder $folder): ?array
    {
        if (! $folder) {
            return null;
        }

        return [
            'id' => $folder->id,
            'parent_id' => $folder->parent_id,
            'name' => $folder->name,
            'slug' => $folder->slug,
            'path' => $folder->path,
            'media_count' => isset($folder->media_count)
                ? (int) $folder->media_count
                : null,
        ];
    }

    private function serialize(Media $media): array
    {
        $kind = $this->detectKind($media);

        return [
            'id' => $media->id,
            'folder_id' => $media->folder_id,
            'path' => $media->path,
            'url' => $media->url(),
            'filename' => $media->filename,
            'mime' => $media->mime,
            'size' => $media->size,
            'width' => $media->width,
            'height' => $media->height,
            'alt' => $media->alt,
            'kind' => $kind,
            'is_image' => $kind === MediaAccept::IMAGE,
            'is_video' => $kind === MediaAccept::VIDEO,
            'is_audio' => $kind === MediaAccept::AUDIO,
            'created_at' => optional($media->created_at)?->toIso8601String(),
        ];
    }

    private function detectKind(Media $media): string
    {
        $mime = strtolower((string) $media->mime);
        $path = strtolower((string) $media->path);

        if (str_starts_with($mime, 'image/') || preg_match('/\.(jpe?g|png|gif|webp|svg|bmp)$/', $path)) {
            return MediaAccept::IMAGE;
        }
        if (str_starts_with($mime, 'video/') || preg_match('/\.(mp4|webm|mov|mpeg|avi)$/', $path)) {
            return MediaAccept::VIDEO;
        }
        if (str_starts_with($mime, 'audio/') || preg_match('/\.(mp3|wav|ogg|m4a)$/', $path)) {
            return MediaAccept::AUDIO;
        }

        return MediaAccept::DOCUMENT;
    }

    private function isImage(Media $media): bool
    {
        return $this->detectKind($media) === MediaAccept::IMAGE;
    }

    private function describeUploadError(UploadedFile $file): string
    {
        $phpMax = (string) ini_get('upload_max_filesize');
        $postMax = (string) ini_get('post_max_size');

        return match ($file->getError()) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم فایل از محدودیت سرور بیشتر است (حداکثر PHP: '.$phpMax.' / POST: '.$postMax.'). با مدیر سرور محدودیت upload_max_filesize را افزایش دهید.',
            UPLOAD_ERR_PARTIAL => 'فایل ناقص آپلود شد. دوباره تلاش کنید.',
            UPLOAD_ERR_NO_FILE => 'فایلی دریافت نشد.',
            UPLOAD_ERR_NO_TMP_DIR => 'پوشه موقت سرور در دسترس نیست.',
            UPLOAD_ERR_CANT_WRITE => 'نوشتن فایل روی دیسک سرور ممکن نشد.',
            UPLOAD_ERR_EXTENSION => 'آپلود توسط یک افزونه PHP متوقف شد.',
            default => 'آپلود فایل ناموفق بود (کد خطا: '.$file->getError().').',
        };
    }

    private function deleteFileIfOwned(Media $media): void
    {
        if ($media->disk === 'public' && $media->path && ! str_starts_with($media->path, '/') && ! str_starts_with($media->path, 'http')) {
            Storage::disk('public')->delete($media->path);
        }
    }

    /** @return array{0: string, 1: string} */
    private function decodeDataUrl(string $dataUrl): array
    {
        if (! preg_match('/^data:image\/(png|jpe?g|webp);base64,/', $dataUrl, $matches)) {
            abort(422, 'فرمت تصویر نامعتبر است.');
        }

        $ext = strtolower($matches[1]) === 'jpeg' ? 'jpg' : strtolower($matches[1]);
        $binary = base64_decode(Str::after($dataUrl, ','), true);
        if ($binary === false) {
            abort(422, 'داده تصویر نامعتبر است.');
        }

        return [$ext, $binary];
    }

    /** @return array{0: ?int, 1: ?int} */
    private function imageSizeFromPath(string $absolutePath): array
    {
        if (! is_file($absolutePath)) {
            return [null, null];
        }

        $info = @getimagesize($absolutePath);

        return $info ? [(int) $info[0], (int) $info[1]] : [null, null];
    }

    /** @return array{0: ?int, 1: ?int} */
    private function imageSizeFromBinary(string $binary): array
    {
        $info = @getimagesizefromstring($binary);

        return $info ? [(int) $info[0], (int) $info[1]] : [null, null];
    }

}
