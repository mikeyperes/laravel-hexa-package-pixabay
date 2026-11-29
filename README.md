# laravel-hexa-package-pixabay

Search Pixabay for photos and convert provider results to the package’s shared photo shape.

## Identity

- Kind · Laravel package
- Package slug · `pixabay`
- Composer · `hexawebsystems/laravel-hexa-package-pixabay`
- PHP namespace · `hexa_package_pixabay`
- Version · `2.0.7`
- Requires PHP · `^8.2`
- Installed on · Publish

## Features

- Use the raw page or call `PixabayService::searchPhotos()` in `src/Services/PixabayService.php` with a query, page size, and page number.
- Use `PixabayService::testApiKey()` to check provider access.

## How it is used

These routes use the application’s authenticated web and role middleware.

| Route | Name |
| --- | --- |
| `GET /raw-pixabay` | `pixabay.index` |
| `POST /pixabay/search` | `pixabay.search` |

## Settings

- Supply `pixabay` / `api_key` through the Hexa Core credential vault.

## What it calls

Pixabay photo API and Hexa Core credential storage, package registry, and outbound HTTP client.

## Code layout

- `src/` contains the provider and package implementation.
- `routes/` registers the package’s web routes.
- `config/` holds package defaults.
- `resources/` contains the package views and any browser assets.

## Tests

Coverage lives in `tests/Feature/PixabayServiceTest.php`.

From the Publish application root, run `vendor/bin/phpunit packages/hexawebsystems/laravel-hexa-package-pixabay/tests`.
