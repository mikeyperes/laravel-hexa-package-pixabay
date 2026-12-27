# laravel-hexa-package-pixabay

Searches Pixabay for stock photos and returns every photo in the same set of fields. It does not download, store or choose photos.

## Identity

- Kind: Laravel package
- Package slug: `pixabay`
- Composer name: `hexawebsystems/laravel-hexa-package-pixabay`
- PHP namespace: `hexa_package_pixabay`
- Version: `2.0.8`
- Installed on: Publish

## Required packages and tools

- PHP `^8.2`: the language, declared in `composer.json`.
- Laravel: routes, views and logging. Not declared in `composer.json`.
- Alpine.js: the buttons and forms on the pages, loaded by the host's layout.
- Hexa Core: credential storage, page layout, sign-in and role checks, sidebar links, package card and the protected web client. Not declared in `composer.json`.

## Features

- **Photo search.** `PixabayService::searchPhotos($query, $perPage = 15, $page = 1)` returns `success`, `message` and `data` with `photos`, `total` and `page`. It asks for 3 to 200 photos a page. Main file: `src/Services/PixabayService.php`.
- **Photo fields.** Every photo has `source`, `id`, `url_thumb`, `url_full`, `url_large`, `source_url`, `alt`, `photographer`, `photographer_url`, `width` and `height`, and also `url`, `thumbnail_url`, `preview_url`, `download_url` and `pixabay_url`. `alt` holds the tags Pixabay gives, never the words searched for. Searches ask for photos only, with Pixabay's safe search on.
- **Searches in a batch.** A caller that sends several searches at once builds the request with `searchRequest($query, $perPage, $page, $apiKey = null)`, sends it itself and reads the answer with `parseSearchResponse()`. The result has the same fields as `searchPhotos()`.
- **Key test.** `PixabayService::testApiKey($apiKey = null)` makes one request and reports whether the key works. Without an argument it tests the saved key. No page of this package calls it.

## How it is used

Every route needs a signed-in user whose role allows that route name (`web`, `auth`, `locked`, `system_lock`, `two_factor`, `role`).

| Route | Name | What it does |
| --- | --- | --- |
| `GET /raw-pixabay` | `pixabay.index` | Test page for searches |
| `POST /pixabay/search` | `pixabay.search` | Searches; needs `query`, takes `per_page` (1 to 200) and `page` |

The package has no commands.

## Settings

- The Pixabay key: Hexa Core credential `pixabay` / `api_key`, no default. The package only reads it and has no page to save it; the host application saves it.
- `pixabay.version` in `config/pixabay.php`: the package version.

## Extension points

- `searchRequest()` and `parseSearchResponse()` let a host send the search with its own batch of requests.
- The package offers no events, no contracts and no settings for a host to change.

## What it calls

- Hexa Core: `CredentialService`, `SafeOutboundHttpClient` and `PackageRegistryService`.
- Pixabay, at `pixabay.com`: its image search. No redirects, at most 4 MB and 15 seconds (512 KB and 10 seconds for the key test).

## Code layout

- `src/Services/`: the connection to Pixabay.
- `src/Http/Controllers/`: the pages and their actions.
- `src/Providers/`: the service provider.
- `config/` and `routes/`: defaults and routes.
- `resources/views/`: the test page.
- `tests/`: the tests.

## Tests

Covered: the search request and its limits, the photo fields, that a description never comes from the search words, failures without showing the key, the key test, and that the package starts with every route behind sign-in.

Run from the application root: `php scripts/test-packages.php --package=laravel-hexa-package-pixabay`
