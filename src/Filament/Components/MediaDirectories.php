<?php

namespace Wsmallnews\Media\Filament\Components;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Wsmallnews\FilamentNestedset\Filament\Components\SidebarNestedset;
use Wsmallnews\Media\Models\MediaDirectory;
use Wsmallnews\Media\Support\Utils;
use Wsmallnews\Support\Features\Site\SiteContext;
use Wsmallnews\Support\Filament\Concerns\AuthorizesPanelActions;
use Wsmallnews\Support\Filament\Concerns\HasPartition;

class MediaDirectories extends SidebarNestedset
{
    use AuthorizesPanelActions;
    use HasPartition;

    protected static ?string $model = MediaDirectory::class;

    protected static ?int $level = MediaDirectory::MAX_DEPTH;

    protected static ?bool $hasFormParentSelect = false;

    public static function getPermissionGroup(): string
    {
        return 'media';
    }

    /**
     * Directories are part of the media library: creating/renaming/reordering them
     * belongs to `update`, deleting them to `delete`.
     */
    protected function getPanelActionAbility(Action $action): ?string
    {
        return match (true) {
            $action instanceof CreateAction, $action instanceof EditAction => 'update',
            $action instanceof DeleteAction => 'delete',
            default => match ($action->getName()) {
                'moveNode', 'fixNestedset' => 'update',
                default => null,
            },
        };
    }

    /**
     * @var array<int, int>
     */
    protected array $nodeCounts = [];

    /**
     * The nested-set tree is one per site. The package already contributes team_id
     * from the current tenant; site is added through the standard nestedScoped hook.
     */
    protected function nestedScoped(): array
    {
        return [
            'site' => app(SiteContext::class)->requireSite('read')->key,
        ];
    }

    public function getNestedset(): Collection
    {
        $tree = parent::getNestedset();

        $this->preloadNodeCounts($tree);

        return $tree;
    }

    protected function getRecordLabel(Model $record): HtmlString | string
    {
        return new HtmlString(
            '<span class="min-w-0 truncate">' . e($record->name) . '</span>'
            . '<span class="sn-media-tree-count">' . ($this->nodeCounts[$record->getKey()] ?? 0) . '</span>'
        );
    }

    /**
     * The sidebar is 224px wide; 11rem keeps the menu inside it, otherwise the floating
     * middleware pushes it out. The string becomes a panel class (see index.css).
     */
    protected function getRowActionsDropdownWidth(): string | Width | null
    {
        return 'sn-media-row-actions-dropdown';
    }

    protected function schema(array $arguments): array
    {
        return [
            Forms\Components\TextInput::make('name')
                ->label(__('sn-media::media.directories.name'))
                ->maxLength(20)
                ->required(),
        ];
    }

    /**
     * Pre-compute cumulative counts after the tree is built.
     */
    protected function preloadNodeCounts(Collection $tree): void
    {
        $directCounts = Utils::getMediaModel()::query()
            ->siteContext()
            ->whereNotNull('directory_id')
            ->toBase()
            ->selectRaw('directory_id, count(*) as c')
            ->groupBy('directory_id')
            ->pluck('c', 'directory_id');

        $this->accumulateCounts($tree, $directCounts);
    }

    /**
     * Recursively accumulate counts: a node's total is its own files plus all descendants'.
     *
     * @param  Collection<int, Model>  $nodes
     * @param  Collection<int, int>  $directCounts
     */
    protected function accumulateCounts(Collection $nodes, Collection $directCounts): int
    {
        $total = 0;

        foreach ($nodes as $node) {
            $self = (int) ($directCounts[$node->getKey()] ?? 0);
            $cumulative = $self + $this->accumulateCounts($node->children, $directCounts);

            $this->nodeCounts[$node->getKey()] = $cumulative;
            $total += $cumulative;
        }

        return $total;
    }
}
