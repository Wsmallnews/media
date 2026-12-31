<?php

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Model;
use Wsmallnews\Media\Support\MediaGallery;
use Wsmallnews\Media\Support\MediaValue;
use Wsmallnews\Media\Support\MediaValueGroup;

if (! function_exists('media')) {
    /**
     * Attachment presenter: value-object array, relative path, Media model or MediaValue.
     * e.g. media($product->image)->url(400) / ->name / ->downloadUrl().
     */
    function media(mixed $value = null): MediaValue
    {
        return MediaValue::make($value);
    }
}

if (! function_exists('media_url')) {
    /**
     * Preview URL without querying sn_media: uses the value's disk, falling back to the active disk.
     * Accepts a value-object array, relative path, Media model or MediaValue.
     */
    function media_url(mixed $value = null, ?int $width = null): ?string
    {
        return MediaValue::make($value)->url($width);
    }
}

if (! function_exists('media_path')) {
    /**
     * Absolute local filesystem path for server-side reads (private certificates, imports, etc.).
     * Returns null for external URLs or non-local disks; pass $disk for legacy path-only values.
     */
    function media_path(mixed $value = null, ?string $disk = null): ?string
    {
        return MediaValue::make($value)->localPath($disk);
    }
}

if (! function_exists('media_urls')) {
    /**
     * Resolve a collection media field to preview URLs, keeping the stored shape:
     *  - flat gallery:    array<int, string>
     *  - grouped gallery: array{type: 'grouped', groups: array<int, array{name: ?string, values: array<int, string>}>}
     *
     * @return array<int, string>|array{type: 'grouped', groups: array<int, array{name: ?string, values: array<int, string>}>}
     */
    function media_urls(mixed $value = null, ?int $width = null): array
    {
        $gallery = $value instanceof MediaGallery ? $value : MediaGallery::make($value);

        $urlsOf = fn (array $items): array => array_values(array_filter(array_map(
            fn (MediaValue $item): ?string => $item->url($width),
            $items,
        )));

        if ($gallery->isGrouped()) {
            return [
                'type' => 'grouped',
                'groups' => array_map(fn (MediaValueGroup $group): array => [
                    'name' => $group->name(),
                    'values' => $urlsOf($group->values()),
                ], $gallery->groups()),
            ];
        }

        return $urlsOf($gallery->all());
    }
}

if (! function_exists('media_preload')) {
    /**
     * Prewarm the media cache for result sets that call resolvedUrl()/downloadUrl() in a loop:
     * one whereIn covers every path held in the given fields. Unnecessary for media_url()/media_urls().
     */
    function media_preload(mixed $items, array $fields): void
    {
        if ($items instanceof Model) {
            $items = [$items];
        }

        $collection = $items instanceof Paginator
            ? $items->getCollection()
            : collect($items);

        $collection->preloadMedia($fields);
    }
}
