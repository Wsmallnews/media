# wsmallnews/media

Media library for Filament: a library page, a picker modal and two form fields (`MediaPicker`, `FilePicker`), backed by a single upload pipeline.

## Core concepts

- **Upload once, record always** — every upload goes through `MediaManager` (write file → read dimensions → insert `sn_media` → return a value object). No orphan files.
- **`path` is the identity** — the relative path is generated once (`sn/{site}/media/{type}/{Ymd}/{md5}.{ext}`) and never changes. Renaming only touches the display `name`; moving between directories only touches `directory_id`.
- **Deleting a record never deletes the file** — there is no reference counting and no prune job. Clean up files yourself if a record is gone.
- **Value object contract** — business columns store `{path, name, mime, size, width, height}` (an array of them for multi-value fields; array order is the order). Rendering needs no query. Plain path strings are still supported through the `media()` presenter.
- **URL transforms** — `media_url($value, 400)` appends a resize parameter for the current disk's provider (Aliyun OSS, Tencent COS, Qiniu, Huawei OBS, Amazon S3); local disks serve the original file. No pre-generation, no queue.
- **Any file type** — image / video / audio / PDF / Office / archive / unknown. Width and height are only computed for images.
- **Site and tenancy** — one library per site: `sn_media` and `sn_media_directories` are scoped by `site`, and `team_id` adds tenant isolation inside that site. The unique key is `dedupe_key` over `(site, team_id, path)`, so the same path can repeat in different tenants but not within one tenant. Uploads require a SiteContext; there is no `site = null` bucket.

## Installation

```bash
composer require wsmallnews/media
php artisan media:install
```

## Form fields

```php
use Wsmallnews\Media\Filament\Forms\FilePicker;
use Wsmallnews\Media\Filament\Forms\MediaPicker;
use Wsmallnews\Support\Support\Utils as SupportUtils;

// Pick from the library (single value)
MediaPicker::make('image')->directory(SupportUtils::getFileDirectory('shop/product'))

// Multiple values, drag to reorder
MediaPicker::make('gallery')->multiple()->directory(SupportUtils::getFileDirectory('shop/product'))

// 3:1 trigger shape
MediaPicker::make('banner')->ratio(3)->acceptImages()

// PDF only
MediaPicker::make('certificate')->acceptedMimes(['application/pdf'])

// Upload directly, without touching the library
FilePicker::make('proof')->directory(SupportUtils::getFileDirectory('shop/contracts'))->acceptedMimes(['application/pdf']);
```

`directory()` is a physical path at the disk root. A path returned by `SupportUtils::getFileDirectory()` already contains `sn/{site}/...`; any other valid relative path is used verbatim (for example `aaa/bbb`), without a site prefix. The helper above produces `sn/{site}/shop/{type}/{Ymd}`.

Shared options: `multiple()`, `ratio()`, `acceptedMimes()`, `directory()`, `maxCount()`, `itemsLayout('grid'|'list')`, `triggerSize()`, `triggerIcon()`, `triggerLabel()`, `previewInfo()`, `imagePreview()`, `storePath()`.

`MediaPicker` adds modal options (`pickerSlideOver()`, `pickerWidth()`, …); `FilePicker` adds direct-upload options (`disk()`, `storageOnly()`, …).

## Rendering

```blade
{{-- Presenter: value object, path string or model --}}
<img src="{{ media($product->image)->url(400) }}" alt="{{ media($product->image)->alt }}">

{{-- Force download with the original filename --}}
<a href="{{ media($award->certificate)->downloadUrl() }}">Download</a>

{{-- Legacy plain-path columns work too --}}
<img src="{{ media_url($options['icon_src'], 64) }}">
```

## Storage layout

```
sn/{site}/media/{type}/{Ymd}/{md5(content)}.{ext}
```

`type` is omitted when the media field has no subdirectory, so the base layout is `sn/{site}/media/{Ymd}`. A caller-supplied directory is used as-is at the disk root; its string is validated but it is not forced under `sn/{site}`. Custom directories are not given an appended date.

Uploading identical content on the same day in the same site and tenant reuses the existing record (same `site + team_id + path`, enforced by `dedupe_key`); another tenant, site or day becomes a new record. Moving a file between directories does **not** move it on disk.

## Library page and demo

`MediaPlugin` registers the library page in the panel; its navigation options come from the plugin declaration, not module config.

The package also ships an official demo page (`MediaDemo`, slug `media-demo`) that puts every `MediaPicker` / `FilePicker` capability on one screen. It writes to no business table and is **not registered by default**: add `MediaDemo::class` to the panel's `pages()` together with the matching `use` statement when you want to try it locally.

## Configuration

`config/sn/media.php`:

| Key | Description |
| --- | --- |
| `disk` | Active disk for all uploads (default `public`) |
| `allowed_disks` | Extra selectable disks for the field-level `disk()` option |
| `visibility` | Upload visibility (`public` / `private`) |
| `max_size` | Max upload size in KB; `null` = unlimited (still bounded by PHP / Livewire) |
| `mimes` | Lowercase extension whitelist; `null` = unlimited. Executable extensions are always rejected, SVG/HTML stay closed by default |
| `transforms.providers` | Resize templates per object storage; `null` = serve the original |
| `transforms.disks` | Disk name → provider key, overrides driver inference (needed for OBS) |
| `download_url_ttl` / `preview_url_ttl` | Temporary URL lifetime in minutes |
| `models.media` | Replaceable Media model |
| `panel_register` | Pages registered by `MediaPlugin` |

## Limits

- Deleting a media record leaves the physical file in place — by design.
- Width and height are only stored for images; other types report `null`.
- `formatSize()` renders `—` when a path cannot be resolved back to a record; that is expected, not a bug.

## License

MIT
