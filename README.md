# wsmallnews/media

Media library for Filament: a library page, a picker modal and two form fields (`MediaPicker`, `FilePicker`), backed by a single upload pipeline.

## Core concepts

- **One upload pipeline** — every upload goes through `MediaManager` (validate → write file → read image dimensions → optionally insert `sn_media` → return a value object). Library uploads (`MediaPicker`, `FilePicker` without `storageOnly()`) always create a record; `FilePicker::storageOnly()` writes the file only and leaves ownership/cleanup to the business field.
- **`path` is the identity** — the relative path is generated once (`sn/{site}/media/{type}/{Ymd}/{md5}.{ext}`) and never changes. Renaming only touches the display `name`; moving between directories only touches `directory_id`.
- **Deleting a record never deletes the file** — there is no reference counting and no prune job. Clean up files yourself if a record is gone.
- **Value object contract** — business columns store `{disk, path, name, mime, size, width, height}` (an array of them for multi-value fields; array order is the order). `disk` is part of the value so default URL/path helpers never need to query `sn_media`. Plain path strings (legacy fields, `storePath()`, and `MediaCast::path`) carry no disk and fall back to the active disk; for a legacy path pointing at another disk, pass the disk explicitly to `media_path()` or keep the full value object.
- **Default URL is zero-query** — `media_url()` / `MediaValue::url()` / `media_urls()` compute URLs from the value's `disk` (falling back to the active disk) and active filesystem config without querying `sn_media`. Public disks return direct links (with the provider resize parameter for `$width`); private cloud disks return temporary URLs; private local disks use the signed `sn-media.file` preview route with the current `SiteContext`. Width transforms apply only to direct public URLs; external `http(s)://` and `data:` values pass through unchanged.
- **Explicit record lookups** — `resolvedUrl()` reads the media record to honor its real disk/site/tenant context, and `downloadUrl()` reads it for the media id/original filename. Both query unless the path is already in the request cache; use `media_preload()` only for lists that render those explicit methods (it accepts a model, paginator or iterable and supports nested fields such as `options.icon_src`). Missing records fall back to the default `url()`.
- **Local path reads** — `media_path($value, ?$disk)` / `localPath()` returns the absolute filesystem path for local disks (for server-side private files such as payment certificates) without a URL, signature, or database query. It returns `null` for external URLs and cloud disks. Do not generate a temporary URL for internal certificate reads.
- **Galleries keep their stored shape** — `media_urls()` returns `array<int, string>` for flat galleries and `['type' => 'grouped', 'groups' => [['name' => ?string, 'values' => array<int, string>], ...]]` for grouped galleries; pass `$gallery->all()` when a flat list across every group is needed.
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

`MediaPicker` adds modal options (`pickerSlideOver()`, `pickerWidth()`, …, `pickerViewMode()`, `pickerSortBy()`); `FilePicker` adds direct-upload options (`disk()`, `storageOnly()`).

- Default fields store the full value object including `disk`; `storePath()` stores only the path string (disk falls back to active disk on read).
- `FilePicker::storageOnly()` writes to disk without creating `sn_media`; private storage-only files have no signed preview route (the field returns no preview URL). Read them server-side with `media_path($value)` / `media($value)->localPath()`.

## Rendering

```blade
{{-- Default URL: value disk or active disk, zero database query --}}
<img src="{{ media($product->image)->url(400) }}" alt="{{ media($product->image)->alt }}">

{{-- Explicit record lookup: real disk/site/tenant (query unless preloaded) --}}
<img src="{{ media($product->image)->resolvedUrl(400) }}" alt="">

{{-- Force download with the original filename (query unless preloaded) --}}
<a href="{{ media($award->certificate)->downloadUrl() }}">Download</a>

{{-- Server-side local path: no URL, signature or query; pass disk for path-only private values --}}
@php($certificatePath = media_path($order->certificate, 'local'))

{{-- Legacy plain-path columns fall back to the active disk --}}
<img src="{{ media_url($options['icon_src'], 64) }}">

{{-- Flat or grouped galleries keep their stored shape --}}
@php($galleryUrls = media_urls($product->images, 400))

{{-- Only explicit resolvedUrl()/downloadUrl() lists need prewarming --}}
@php
    media_preload($downloads, ['certificate']);
    $certificateUrls = $downloads->map(fn ($download) => media($download->certificate)->resolvedUrl(200));
@endphp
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
| `download_url_ttl` / `preview_url_ttl` | Temporary URL lifetime in minutes for `downloadUrl()` and private previews |
| `models.media` | Replaceable Media model |
| `panel_register` | Pages registered by `MediaPlugin` |

## Limits

- Deleting a media record leaves the physical file in place — by design.
- Width and height are only stored for images; other types report `null`.
- `formatSize()` renders `—` when a path cannot be resolved back to a record; that is expected, not a bug.

## License

MIT
