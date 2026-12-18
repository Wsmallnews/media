<?php

namespace Wsmallnews\Media\Support;

use Wsmallnews\Media\Models\Media;
use Wsmallnews\Support\Features\Site\SiteContext;

/**
 * Path → Media 记录的请求级解析缓存（scoped 单例，随请求销毁）。
 *
 * MediaValue 的反查全部经这里走：
 * - resolve() 缓存命中零查询；miss 时单查一次并回填（含负缓存，查不到也记，防重复回表）；
 * - cacheByPath() 一次 whereIn 预热一批 path——列表场景用 media_resolve() / Collection::resolveMedia()
 *   显式调用（单条自动降级、整页显式预热的分工见 UploadsMedia 的 docblock）。
 *
 * 查询口径与 Media::findByPath() 一致（当前站点 + 租户 scope）；缓存按站点和租户分桶，
 * 同一请求内上下文切换也不会串数据。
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
