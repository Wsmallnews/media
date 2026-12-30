<?php

namespace Wsmallnews\Media\Filament;

use Wsmallnews\Media\Filament\Pages\MediaPage;
use Wsmallnews\Support\Filament\Resources\ResourceBundle;

/**
 * Panel components of the media package, registered as one unit by a site-owning plugin.
 */
final class MediaBundle extends ResourceBundle
{
    public static function make(): static
    {
        return parent::make()
            ->pages([
                MediaPage::class,
            ]);
    }
}
