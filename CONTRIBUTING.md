# Contributing and releasing

This repository contains the source package published as [`omid.sandi/laravel-media`](https://packagist.org/packages/omid.sandi/laravel-media). The README is the user guide and is rendered by both GitHub and Packagist. Keep it accurate whenever public behavior changes.

## Before making a change

1. Clone the package repository:

   ```bash
   git clone https://github.com/omidsandi/laravel-media.git
   cd laravel-media
   ```

2. Check the current branch, tags, and package metadata:

   ```bash
   git status --short --branch
   git tag --sort=-version:refname
   composer validate --strict
   ```

3. Keep changes focused. The package's public surface includes its Composer name and constraints, service provider, config keys, route paths and names, gates, request fields, response fields, database schema, and public model helpers.

## Change checklist

- Preserve compatibility with PHP 8.3+ and Laravel 13 unless a deliberate major-version change is being prepared.
- Keep authorization on every route. A new operation needs a clear gate and documentation.
- Keep uploaded files on the configured Laravel `public` disk and account for the package's public-file behavior.
- Treat schema changes carefully. The package uses the `media` and `media_folders` table names and refuses to install over pre-existing tables.
- Update the README when installation, configuration, limits, authorization, routes, payloads, responses, or behavior changes.
- Do not add credentials, production uploads, database dumps, or environment files to Git.
- Run checks in a clean Laravel 13 application that meets the package requirements. Include the commands and result in the change description.

## Publish a release

Packagist derives stable versions from Git tags. A pushed tag such as `v2.0.1` publishes that version; changing only the branch does not create a new stable version. The canonical `Omidsandi\Media` namespace is a breaking change from version 1, so it must ship as version `2.0.0`.

1. Finish and review the source and documentation changes.
2. From the package root, validate the Composer manifest:

   ```bash
   composer validate --strict
   ```

3. Commit the reviewed changes and push the target branch:

   ```bash
   git add composer.json README.md CONTRIBUTING.md src config.php routes.php database
   git commit -m "Describe the package change"
   git push origin main
   ```

   Adjust the staged paths to match the actual change. Do not stage unrelated files.

4. Create a semantic version tag after the release commit is on the remote. For a patch release:

   ```bash
   git tag v2.0.1
   git push origin v2.0.1
   ```

   Use the next appropriate version: patch for compatible fixes, minor for compatible features, and major for breaking public changes. Never move or reuse a published version tag.

5. Confirm the pushed tag points to the intended commit:

   ```bash
   git show --no-patch --decorate v2.0.1
   ```

6. Open the package page on Packagist and confirm the version and source reference. The GitHub hook should trigger a crawl automatically. If the version does not appear, use the package's **Update** action in Packagist and inspect its update log.

7. Verify installation from a clean consumer project:

   ```bash
   composer require omid.sandi/laravel-media:2.0.1
   composer show omid.sandi/laravel-media
   ```

   Then follow the README's publish, migration, storage-link, and authorization steps in a disposable Laravel 13 application.

## Packagist and webhook maintenance

The Packagist package is linked to the public GitHub repository `omidsandi/laravel-media`. Packagist should show **This package is auto-updated** on its package page. If that status changes:

1. Sign in to the Packagist account that maintains the package and confirm the GitHub account is connected.
2. Check GitHub's installed/authorized Packagist application and make sure it can access this repository.
3. Trigger a manual GitHub account hook sync from Packagist and inspect the sync results for `omid.sandi/laravel-media`.
4. If the repository was transferred, renamed, archived, or moved to an organization, verify repository access and the webhook configuration again.

Do not paste Packagist API tokens or GitHub credentials into issues, commits, pull requests, shell transcripts, or this repository. If a manual webhook is ever needed, follow the current instructions on Packagist's [package update guide](https://packagist.org/about#how-to-update-packages) and store its secret only in GitHub's webhook secret field.

## Reporting a problem

Open a GitHub issue with the Laravel and PHP versions, the package version, the endpoint or command involved, the expected behavior, and a sanitized error or response. Remove user data, access tokens, cookies, private paths, and uploaded file contents before posting.

## License and redistribution

The package metadata declares a proprietary license. Ask the package owner for the applicable terms before redistributing, forking for distribution, or incorporating it into another product.
