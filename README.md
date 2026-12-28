# Omidsandi Laravel Media

A Laravel media-library API for storing and organizing public images, video, audio, and documents. It provides uploads, folders, search, metadata updates, bulk moves, and image-crop uploads. The package does not include a browser interface; connect these endpoints to your own admin UI, editor, or media picker.

| | |
| --- | --- |
| Composer | [`omid.sandi/laravel-media`](https://packagist.org/packages/omid.sandi/laravel-media) |
| Source | [GitHub repository](https://github.com/omidsandi/laravel-media) |
| Requirements | PHP 8.3+, Laravel 13 |
| License | Proprietary; see the license terms supplied by the package owner before redistribution. |

## Contents

- [Install](#install)
- [Configure](#configure)
- [Authorization](#authorization)
- [Storage and uploads](#storage-and-uploads)
- [HTTP API](#http-api)
- [Models](#models)
- [Troubleshooting](#troubleshooting)
- [For maintainers](#for-maintainers)

## Install

Install a published version with Composer:

```bash
composer require omid.sandi/laravel-media
```

To pin a release explicitly:

```bash
composer require omid.sandi/laravel-media:2.0.0
```

Version 2.0.0 uses the canonical `Omidsandi\Media` PHP namespace. When upgrading from version 1, update application imports and any custom Composer PSR-4 mapping, then rebuild the autoloader:

```bash
composer dump-autoload
```

The Composer package name remains `omid.sandi/laravel-media`.

Laravel discovers `Omidsandi\Media\MediaServiceProvider` through the package metadata. No manual provider registration is needed in a standard Laravel 13 application.

Publish the configuration and migration, then run the migration:

```bash
php artisan vendor:publish --tag=omid-media
php artisan migrate
php artisan storage:link
```

The publish command copies `config.php` to `config/omid-media.php` and the package migration into the application's migrations directory. Review the generated config before exposing the routes.

> **Existing database warning:** this package owns the `media` and `media_folders` table names. Its migration stops if either table already exists. Back up the database and resolve table ownership before migrating; do not rename or drop existing tables without a reviewed data migration.

## Configure

The published `config/omid-media.php` has these defaults:

```php
return [
    'routes' => true,
    'prefix' => 'admin/media',
    'middleware' => ['web', 'auth'],
    'limits' => [],
];
```

- `routes` enables or disables the package routes.
- `prefix` changes the route prefix. With the default, the browse endpoint is `/admin/media/browse`.
- `middleware` controls the middleware applied to all package endpoints. Keep authentication enabled and add any application-specific middleware you need.
- `limits` overrides upload size and extension rules by media type. Unspecified values use the defaults below.

Example custom limits:

```php
'limits' => [
    'image' => [
        'max_mb' => 30,
        'extensions' => ['jpg', 'jpeg', 'png', 'webp'],
    ],
    'document' => [
        'max_mb' => 15,
        'extensions' => ['pdf', 'docx', 'xlsx'],
    ],
],
```

Allowed types are `image`, `video`, `audio`, `document`, and `all`. Each `max_mb` value is clamped to 1–512 MB. An empty or invalid extension list falls back to that type's defaults.

Default upload rules:

| Type | Extensions | Maximum |
| --- | --- | ---: |
| `image` | jpg, jpeg, png, gif, webp, svg, bmp | 20 MB |
| `video` | mp4, webm, mov, mpeg, avi | 100 MB |
| `audio` | mp3, wav, ogg, m4a | 50 MB |
| `document` | pdf, doc, docx, xls, xlsx, csv, txt | 20 MB |
| `all` | The extensions above | 100 MB |

The `image` type also uses Laravel's image validation. Other types validate the configured extension and size. Set PHP's `upload_max_filesize` and `post_max_size` high enough for the chosen limits; the smaller server limit wins.

## Authorization

Every endpoint is protected by a Laravel `can` gate in addition to the configured middleware. Define these four abilities in your application using its own role or permission system:

| Ability | Allows |
| --- | --- |
| `media.browse` | Browse files and folders |
| `media.upload` | Upload files and cropped images |
| `media.update` | Edit metadata, create/update folders, and move files |
| `media.delete` | Delete files and folders |

Example using an application's existing `hasRole()` method (adapt the role check to your app):

```php
use Illuminate\Support\Facades\Gate;
use App\Models\User;

$isMediaAdministrator = static fn (User $user): bool => $user->hasRole('administrator');

Gate::define('media.browse', $isMediaAdministrator);
Gate::define('media.upload', $isMediaAdministrator);
Gate::define('media.update', $isMediaAdministrator);
Gate::define('media.delete', $isMediaAdministrator);
```

These gates apply to the entire media library. Do not grant them to public or untrusted users. If the application uses different permissions for reading, uploading, editing, and deleting, define each ability separately.

The default `web` middleware uses Laravel sessions and CSRF protection. Browser clients should send the session cookie and CSRF token for write requests. API clients should use the application's authenticated session/token middleware and follow its CSRF requirements.

## Storage and uploads

Files are stored on Laravel's `public` disk under `uploads/`, including files placed in folders. The migration records the disk, relative path, original filename, MIME type, size, image dimensions when available, alt text, and folder. Public URLs are returned as `media.url` and are generated through Laravel's storage URL handling.

Use a local public disk for this package's current upload implementation. Make sure the disk is writable and `php artisan storage:link` has been run. Do not place confidential files in this public library.

On the first browse or folder-tree request, the package creates folder records for existing directories under `storage/app/public/uploads`. It does not automatically import every existing file. The package's `MediaLibrarySync` service has explicit sync methods if an application needs to reconcile files and database records.

Uploading an image crop accepts PNG, JPEG, or WebP data URLs. When `media_id` is supplied, the existing media record is updated and its old file is deleted if that record points to a file on the public disk. Make sure the client intends to replace that item before sending `media_id`.

## HTTP API

The examples below use the default `/admin/media` prefix. Replace it if `config/omid-media.php` changes `prefix`. All endpoints require the configured middleware and the listed gate. JSON requests should send `Accept: application/json`; send `Content-Type: application/json` for JSON bodies and use `multipart/form-data` for regular uploads.

| Method | Path | Gate | Purpose |
| --- | --- | --- | --- |
| `GET` | `/admin/media/browse` | `media.browse` | Search and paginate media |
| `GET` | `/admin/media/folders-tree` | `media.browse` | Return the nested folder tree |
| `POST` | `/admin/media/upload` | `media.upload` | Upload a file |
| `POST` | `/admin/media/upload-cropped` | `media.upload` | Create or replace a cropped image |
| `PUT` | `/admin/media/{media}` | `media.update` | Update filename, alt text, or folder |
| `POST` | `/admin/media/bulk-move` | `media.update` | Move multiple media records |
| `POST` | `/admin/media/folders` | `media.update` | Create a folder |
| `PUT` | `/admin/media/folders/{folder}` | `media.update` | Rename or move a folder |
| `DELETE` | `/admin/media/{media}` | `media.delete` | Delete a media record and its owned public file |
| `POST` | `/admin/media/bulk-destroy` | `media.delete` | Delete multiple media records and their owned public files |
| `DELETE` | `/admin/media/folders/{folder}` | `media.delete` | Delete a folder record |

### Browse media

`GET /admin/media/browse` accepts these query parameters:

| Parameter | Values | Behavior |
| --- | --- | --- |
| `search` | Text | Matches `filename`, `path`, or `alt`; a search checks all folders. |
| `folder_id` | `root`, `all`, or a folder ID | Defaults to `root`. `root` returns top-level media; `all` includes all folders. |
| `type` | `image`, `video`, `audio`, `document`, `all` | Filters by file type. Defaults to `all`. |
| `images_only` | Boolean | Legacy fallback that selects `image` when `type` is not supplied or valid. |
| `per_page` | 1–500 | Page size; defaults to 36. |
| `page` | Positive integer | Laravel paginator page. |

Example:

```http
GET /admin/media/browse?folder_id=all&type=image&search=logo&per_page=24&page=1
Accept: application/json
```

The response contains `media` (a Laravel paginated result whose `data` entries have the shape below), `type`, `type_options`, `current_folder`, and `breadcrumbs`.

```json
{
  "id": 42,
  "folder_id": 3,
  "path": "uploads/brand/logo.png",
  "url": "https://example.com/storage/uploads/brand/logo.png",
  "filename": "logo.png",
  "mime": "image/png",
  "size": 24510,
  "width": 640,
  "height": 240,
  "alt": "Company logo",
  "kind": "image",
  "is_image": true,
  "is_video": false,
  "is_audio": false,
  "created_at": "2026-12-28T16:00:00+00:00"
}
```

`width`, `height`, `mime`, and `size` can be `null` when they cannot be determined. The paginator includes Laravel's normal `current_page`, `data`, `last_page`, `per_page`, `total`, and link metadata.

### List folders

`GET /admin/media/folders-tree` returns `{ "folders": [...] }`. Each folder includes `id`, `parent_id`, `name`, `slug`, `path`, `media_count`, and recursively nested `children`.

### Upload a file

Send a `multipart/form-data` request with `file`; optional fields are `alt`, `folder_id`, and `type`:

```bash
curl -X POST "https://example.com/admin/media/upload" \
  -H "Accept: application/json" \
  -H "X-CSRF-TOKEN: YOUR_CSRF_TOKEN" \
  -b "YOUR_SESSION_COOKIE" \
  -F "file=@./logo.png" \
  -F "alt=Company logo" \
  -F "folder_id=3" \
  -F "type=image"
```

Success returns HTTP `201` with `{ "media": { ... } }`. Do not include literal session or CSRF credentials in source control or public examples.

### Upload a cropped image

Send JSON to `POST /admin/media/upload-cropped`:

```json
{
  "image": "data:image/png;base64,BASE64_IMAGE_DATA",
  "filename": "profile-photo.png",
  "alt": "Profile photo",
  "folder_id": 3
}
```

To replace an existing media item, also include its `media_id`. The endpoint validates the data URL as PNG, JPEG, or WebP and returns HTTP `201` with `{ "media": { ... } }`.

### Update media metadata or move files

`PUT /admin/media/{media}` accepts any of these optional fields:

```json
{
  "filename": "new-name.png",
  "alt": "Updated description",
  "folder_id": 3
}
```

Use `folder_id: null` to move the media to the root. To move several records at once, send `POST /admin/media/bulk-move`:

```json
{
  "ids": [42, 43],
  "folder_id": 3
}
```

The bulk move response reports `moved` and the destination `folder_id`.

### Manage folders

Create a folder with `POST /admin/media/folders`:

```json
{
  "name": "Brand assets",
  "parent_id": null
}
```

Set `parent_id` to create a child folder. Rename or move a folder with `PUT /admin/media/folders/{folder}` and the same `name` and `parent_id` fields. Use `parent_id: null` for the root.

Deleting a folder deletes its database folder record. It does not recursively delete its files from disk. Media directly assigned to that folder is moved to its parent (or the root). Back up or move content before deleting folders if you need to preserve a specific folder structure.

### Delete media

Delete one record with `DELETE /admin/media/{media}`. For a JSON/AJAX request, success returns `{ "ok": true }`. A normal browser request redirects back with a success message.

Delete a selection with `POST /admin/media/bulk-destroy`:

```json
{
  "ids": [42, 43]
}
```

The response returns `{ "ok": true, "deleted": 2 }`. These operations delete the associated file only when the record points to a relative path on the `public` disk.

### Errors

Validation failures return Laravel's standard `422` JSON validation response when the request asks for JSON. Authentication, authorization, and CSRF failures use the statuses produced by the configured Laravel middleware (commonly `401`, `403`, or `419`). Check the Laravel application log for server-side storage or database errors.

## Models

The package exposes `Omidsandi\Media\Media` and `Omidsandi\Media\MediaFolder` Eloquent models. `Media` includes `folder()`, the polymorphic `owner()` relationship, `scopeOwnedBy($query, $model)`, `isOwnedBy($model)`, and public URL/path helpers. The upload endpoints in this package do not assign an owner automatically; applications that need ownership should attach it in their own authorized application flow.

Example:

```php
use Omidsandi\Media\Media;

$media = Media::query()->findOrFail($id);
$publicUrl = $media->url();
$belongsToUser = $media->isOwnedBy($user);
```

## Troubleshooting

**Composer cannot find the package**

- Confirm the package name is exactly `omid.sandi/laravel-media`.
- Refresh dependency metadata with `composer clear-cache` and retry `composer require omid.sandi/laravel-media`.
- Confirm the release tag exists in the public GitHub repository and the Packagist package page lists that version.

**Routes return 404**

- Confirm `routes` is `true` in `config/omid-media.php`.
- Check the configured prefix and run `php artisan route:list --path=admin/media` (adjust the path if the prefix changed).
- Clear cached configuration after changing config: `php artisan config:clear`.

**Requests return 403**

Define the four `media.*` gates and check that the authenticated user passes the gate for the requested operation.

**Migration refuses to run**

The package found a pre-existing `media` or `media_folders` table. Identify its owner and plan a backup and compatibility migration before installing this package's schema.

**Uploads fail despite package limits**

Check `upload_max_filesize`, `post_max_size`, reverse-proxy limits, storage permissions, and the `public` disk configuration. The effective upload limit is the lowest limit in the request path.

## For maintainers

Consumers install from Packagist and read this README on either Packagist or GitHub. Maintainers should develop in the GitHub repository, commit the package changes, push them, and create a version tag such as `v2.0.1`. Packagist reads release versions from Git tags. The repository's Packagist GitHub connection is configured to update the package after pushes; verify the package page after publishing a release.

Before a release:

1. Update the package source and this documentation together.
2. Run `composer validate --strict` from the package root.
3. Review the diff and confirm `composer.json` has the intended package name, PHP/Laravel requirements, and autoload metadata.
4. Commit and push the release changes to GitHub.
5. Create and push a semantic version tag, for example `git tag v2.0.1` followed by `git push origin v2.0.1`.
6. Confirm the version appears on Packagist and install it in a clean Laravel application before announcing it.

For the full maintainer and release checklist, see [CONTRIBUTING.md](CONTRIBUTING.md).
