# Laravel Media

Laravel 13 media library API for PHP 8.3+. Includes folder management,
file uploads, cropped image uploads, search, metadata updates and bulk actions.
The Vue picker and editor are separate packages.

## Installation

```sh
composer require omid.sandi/laravel-media:1.0.0
```

## Setup after Composer installation

Use a fresh database schema without existing `media` or `media_folders` tables.
The migration refuses to overwrite those tables.

```sh
php artisan vendor:publish --tag=omid-media
php artisan migrate
php artisan storage:link
```

Publishing enables routes under `/admin/media`. Review `config/omid-media.php`
for middleware, prefix and upload limits. Use the local public disk with the
`uploads` directory reserved for this shared library. Do not upload private files.

Define Laravel gates for `media.browse`, `media.upload`, `media.update` and
`media.delete`. Grant access only to trusted administrators: permissions apply
to the entire library. Cropped uploads can replace existing files.

Check the routes with `php artisan route:list --path=admin/media`.
Send authenticated requests with `Accept: application/json` and use CSRF
protection for writes. Start with `GET /admin/media/browse` or
`GET /admin/media/folders-tree`. See `routes.php` for all actions.
