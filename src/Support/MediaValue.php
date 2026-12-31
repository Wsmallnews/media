<?php

namespace Wsmallnews\Media\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Wsmallnews\Media\Models\Media;
use Wsmallnews\Support\Features\Site\SiteContext;

/**
 * Presenter for stored media values (value-object array, bare path, Media model or another value).
 * default URL/local path helpers use the value's disk (falling back to the active disk) without querying sn_media.
 */
class MediaValue
{
    protected ?array $value = null;

    protected ?Media $model = null;

    protected bool $modelResolved = false;

    public function __construct(mixed $value = null)
    {
        if ($value instanceof self) {
            $this->value = $value->value;
            $this->model = $value->model;
            $this->modelResolved = $value->modelResolved;
        } elseif ($value instanceof Media) {
            $this->model = $value;
            $this->modelResolved = true;
            $this->value = $value->toValue();
        } elseif (is_string($value) && $value !== '') {
            $this->value = ['path' => $value];
        } elseif (is_array($value) && ($value['path'] ?? null)) {
            $this->value = $value;
        }
    }

    public static function make(mixed $value = null): self
    {
        return $value instanceof self ? $value : new self($value);
    }

    public function exists(): bool
    {
        return filled($this->value['path'] ?? null);
    }

    public function isImage(): bool
    {
        return str_starts_with((string) ($this->value['mime'] ?? ''), 'image/');
    }

    /**
     * Disk stored in the value; plain path values and legacy values fall back to the active disk.
     */
    public function getDisk(): string
    {
        $disk = $this->value['disk'] ?? null;

        if (is_string($disk) && $disk !== '') {
            return $disk;
        }

        if ($this->modelResolved && is_string($this->model?->disk) && $this->model->disk !== '') {
            return $this->model->disk;
        }

        return Utils::getDisk();
    }

    /**
     * Preview URL without a record lookup: public disks build direct links, private disks sign.
     */
    public function url(?int $width = null): ?string
    {
        $path = $this->value['path'] ?? null;
        if (! $path) {
            return null;
        }

        if ($this->isExternal($path)) {
            return $path;
        }

        $context = app(SiteContext::class);

        return $this->buildUrl(
            $path,
            $this->getDisk(),
            $context->siteKey(),
            (string) ($context->tenantId() ?? 'global'),
            $width,
        );
    }

    /**
     * Preview URL using the media record's real disk and site/tenant context (explicit lookup).
     */
    public function resolvedUrl(?int $width = null): ?string
    {
        $path = $this->value['path'] ?? null;
        if (! $path) {
            return null;
        }

        if ($this->isExternal($path)) {
            return $path;
        }

        $media = $this->media();

        if (! $media) {
            return $this->url($width);
        }

        return $this->buildUrl(
            $path,
            $media->disk ?: Utils::getDisk(),
            $media->site,
            $media->team_id !== null ? (string) $media->team_id : 'global',
            $width,
        );
    }

    /**
     * Absolute local filesystem path for server-side reads; null for external or non-local disks.
     */
    public function localPath(?string $disk = null): ?string
    {
        $path = $this->value['path'] ?? null;
        if (! $path || $this->isExternal($path)) {
            return null;
        }

        $disk = $disk ?: $this->getDisk();

        if (! Utils::isLocalDisk($disk)) {
            return null;
        }

        return Storage::disk($disk)->path($path);
    }

    /**
     * Download URL with the original filename; resolves the media record for its id (explicit lookup).
     */
    public function downloadUrl(): ?string
    {
        if ($media = $this->media()) {
            return URL::temporarySignedRoute(
                'sn-media.download',
                now()->addMinutes((int) Utils::getConfig('download_url_ttl', 10)),
                [
                    'media' => $media,
                    'team_id' => $media->team_id ?? 'global',
                    'site' => $media->site,
                ],
            );
        }

        return $this->url();
    }

    protected function buildUrl(string $path, string $disk, ?string $siteKey, string $teamId, ?int $width): ?string
    {
        if (! $this->diskServesDirectly($disk)) {
            return $this->privatePreviewUrl($path, $disk, $siteKey, $teamId);
        }

        $url = Storage::disk($disk)->url($path);

        $template = $this->resolveResizeTemplate($disk);
        if ($width > 0 && filled($template)) {
            $url .= (str_contains($url, '?') ? '&' : '?') . str_replace('{w}', (string) $width, (string) $template);
        }

        return $url;
    }

    protected function privatePreviewUrl(string $path, string $disk, ?string $siteKey, string $teamId): ?string
    {
        $expiration = now()->addMinutes((int) Utils::getConfig('preview_url_ttl', 10));

        if (! Utils::isLocalDisk($disk)) {
            try {
                return Storage::disk($disk)->temporaryUrl($path, $expiration);
            } catch (\Throwable) {
                // Fall back to the signed file route when the driver has no temporary URLs.
            }
        }

        $parameters = [
            'path' => $path,
            'team_id' => $teamId,
        ];

        if ($siteKey !== null && $siteKey !== '') {
            $parameters['site'] = $siteKey;
        }

        return URL::temporarySignedRoute('sn-media.file', $expiration, $parameters);
    }

    /**
     * Whether the disk can be linked directly (public); private disks need signing.
     */
    protected function diskServesDirectly(string $disk): bool
    {
        if (! is_array(config("filesystems.disks.{$disk}"))) {
            return true;
        }

        return Utils::getDiskVisibility($disk) === 'public';
    }

    protected function isExternal(string $path): bool
    {
        return Str::startsWith($path, ['http://', 'https://', 'data:']);
    }

    /**
     * The media record, resolved lazily through the request-scoped cache (memoized).
     */
    protected function media(): ?Media
    {
        if (! $this->modelResolved) {
            $this->model = app(MediaResolver::class)->resolve((string) ($this->value['path'] ?? ''));
            $this->modelResolved = true;
        }

        return $this->model;
    }

    /**
     * @return array{disk?: string, path?: string, name?: string, mime?: string, size?: int, width?: int|null, height?: int|null}|null
     */
    public function toArray(): ?array
    {
        return $this->value;
    }

    public function __get(string $name): mixed
    {
        // Value object first; fall back to the record for keys it does not carry (alt, legacy disk).
        return $this->value[$name] ?? $this->media()?->{$name};
    }

    protected function resolveResizeTemplate(string $disk): ?string
    {
        $transforms = (array) Utils::getConfig('transforms', []);
        $disks = (array) ($transforms['disks'] ?? []);
        $providers = (array) ($transforms['providers'] ?? []);

        // Explicit disk mapping first (value is a provider key), then infer from the disk driver.
        $providerKey = $disks[$disk] ?? config("filesystems.disks.{$disk}.driver");
        $provider = is_string($providerKey) ? ($providers[$providerKey] ?? null) : null;

        return is_array($provider) ? ($provider['resize'] ?? null) : null;
    }
}
