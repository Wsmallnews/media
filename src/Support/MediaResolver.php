<?php

namespace Wsmallnews\Media\Support;

use Wsmallnews\Media\Models\Media;
use Wsmallnews\Support\Features\Site\SiteContext;

/**
 * Request-scoped path → Media record cache used by explicit lookups (resolvedUrl(), downloadUrl(),
 * keys outside the value contract). Default media_url()/media_urls() do not touch this cache.
 */
class MediaResolver
{
    /**
     * @var array<string, Media|null>
     */
    protected array $cache = [];

    /**
     * 批量预热：一次 whereIn 解析全部 path（未命中的记为负缓存）。
     *
     * @param  array<int, mixed>  $paths
     */
    public function cacheByPath(array $paths): void
    {
        $paths = array_values(array_unique(array_filter(
            $paths,
            fn (mixed $path): bool => is_string($path) && $path !== '',
        )));

        $missing = [];
        foreach ($paths as $path) {
            if (! array_key_exists($this->cacheKey($path), $this->cache)) {
                $missing[$path] = true;
            }
        }

        if ($missing === []) {
            return;
        }

        Utils::getMediaModel()::query()
            ->siteContext()
            ->whereIn('path', array_keys($missing))
            ->get()
            ->each(fn (Media $media) => $this->cache[$this->cacheKey($media->path)] = $media);

        foreach (array_keys($missing) as $path) {
            $this->cache[$this->cacheKey($path)] ??= null;
        }
    }

    /**
     * 单个 path 解析（缓存优先；miss 自动回表并回填）。
     */
    public function resolve(string $path): ?Media
    {
        $cacheKey = $this->cacheKey($path);

        if (! array_key_exists($cacheKey, $this->cache)) {
            $this->cacheByPath([$path]);
        }

        return $this->cache[$cacheKey];
    }

    protected function cacheKey(string $path): string
    {
        $context = app(SiteContext::class);

        return ($context->siteKey() ?? '') . '|' . (string) ($context->tenantId() ?? '') . '|' . $path;
    }
}
