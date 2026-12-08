<?php namespace HumlnetCreative\Pages\Models;

use October\Rain\Database\Model;
use October\Rain\Database\Traits\SoftDelete;
use October\Rain\Database\Traits\Multisite;
use October\Rain\Database\Traits\SimpleTree;
use October\Rain\Database\Traits\Sortable;
use Illuminate\Support\Str;
use Cms\Classes\Page as CmsPage;
use Cms\Classes\Theme;
use HumlnetCreative\Pages\Services\DraftStateService;
use HumlnetCreative\Pages\Services\PageMutationGuard;
use HumlnetCreative\Pages\Services\PageUrlPolicy;

class BuilderPage extends Model
{
    use SoftDelete;
    use SimpleTree;
    use Sortable;
    use Multisite;

    public $table = 'humlnetcreative_pages_builder_pages';
    public $propagatable = [];
    protected $guarded = [];
    protected $dates = ['deleted_at', 'draft_started_at', 'published_at'];
    protected $jsonable = ['style'];
    protected array $revisionAuditChanges = [];
    protected bool $revisionWasNew = false;
    public $rules = [
        'title' => 'required|max:160',
        'slug' => ['max:160', 'regex:/^(?:[a-z0-9]+(?:-[a-z0-9]+)*)?$/i'],
    ];

    public function beforeSave()
    {
        $this->revisionWasNew = !$this->exists;
        app(PageMutationGuard::class)->assertWritable($this);
        if (!$this->uuid) {
            $this->uuid = (string) Str::uuid();
        }
        if ($this->is_home) {
            $this->parent_id = null;
            $this->slug = '';
            $this->assertOnlyHomePage();
        }
        if (!$this->is_home && !$this->slug) {
            $this->slug = Str::slug($this->title);
        }
        $this->assertParentIsValid();
        $this->fullslug = $this->buildFullslug();
        app(PageUrlPolicy::class)->assertAvailable($this->fullslug, (bool) $this->is_home);
        $this->assertFullslugIsUnique();

        foreach (['title', 'slug', 'fullslug', 'parent_id', 'is_home', 'is_published', 'sort_order', 'style', 'meta_title', 'meta_description'] as $attribute) {
            if ($this->isDirty($attribute)) {
                $this->revisionAuditChanges[$attribute] = [
                    'from' => $this->getOriginal($attribute),
                    'to' => $this->getAttribute($attribute),
                ];
            }
        }
    }

    public function afterSave()
    {
        if ($this->revisionWasNew && !$this->section_containers()->where('kind', SectionContainer::KIND_ROOT)->exists()) {
            DraftStateService::withoutTracking(fn() => SectionContainer::create([
                'page_id' => $this->id,
                'kind' => SectionContainer::KIND_ROOT,
                'title' => 'Hlavní obsah',
                'sort_order' => 1,
                'width_units' => 4,
                'vertical_align' => 'top',
                'block_spacing' => 'standard',
                'style' => [],
            ]));
        }
        if (isset($this->revisionAuditChanges['fullslug'])) {
            foreach ($this->children as $child) {
                $child->fullslug = $child->buildFullslug();
                $child->save();
            }
        }
        if ($this->revisionWasNew || $this->revisionAuditChanges) {
            app(DraftStateService::class)->touch(
                (int) $this->id,
                $this->revisionWasNew ? 'draft.created' : 'page.changed',
                $this,
                ['changes' => $this->revisionAuditChanges],
            );
        }
        $this->revisionWasNew = false;
        $this->revisionAuditChanges = [];
    }

    public $hasMany = [
        'sections' => [Section::class, 'key' => 'page_id', 'order' => 'sort_order'],
        'section_containers' => [SectionContainer::class, 'key' => 'page_id', 'order' => 'sort_order'],
        'revisions' => [PageRevision::class, 'key' => 'page_id', 'order' => 'version desc'],
    ];

    public function getRootContainerAttribute(): ?SectionContainer
    {
        if ($this->relationLoaded('section_containers')) {
            return $this->section_containers->firstWhere('kind', SectionContainer::KIND_ROOT);
        }

        return $this->section_containers()->where('kind', SectionContainer::KIND_ROOT)->first();
    }
    public $belongsTo = [
        'published_revision' => [PageRevision::class, 'key' => 'published_revision_id'],
    ];

    /** Published Builder pages exposed to SEO Storm's dynamic sitemap generator. */
    public function scopeSitemap($query)
    {
        return $query->where('published_is_published', true)
            ->whereNotNull('published_revision_id')
            ->where('is_home', false)
            ->orderBy('published_sort_order');
    }

    /** Keep sitemap URLs on the published projection while a URL draft exists. */
    public function getSitemapFullslugAttribute(): string
    {
        return (string) ($this->published_fullslug ?: $this->fullslug);
    }

    /** Supplies Builder pages and compatible CMS templates to Page Finder. */
    public static function getMenuTypeInfo(string $type): array
    {
        if ($type !== 'builder-page') {
            return [];
        }

        $theme = Theme::getEditTheme() ?: Theme::getActiveTheme();
        $cmsPages = [];

        if ($theme) {
            foreach (CmsPage::listInTheme($theme, true) as $cmsPage) {
                if (!$cmsPage->hasComponent('builderPage')) {
                    continue;
                }

                $properties = $cmsPage->getComponentProperties('builderPage');
                if (!preg_match('/^\s*\{\{\s*:[a-zA-Z0-9_]+\s*\}\}\s*$/', (string) ($properties['value'] ?? ''))) {
                    continue;
                }

                $cmsPages[] = $cmsPage;
            }
        }

        return [
            'nesting' => false,
            'dynamicItems' => false,
            'references' => static::listPageFinderOptions(),
            'cmsPages' => $cmsPages,
        ];
    }

    /** Resolves a Page Finder selection to the selected Builder page URL. */
    public static function resolveMenuItem($item, string $url, Theme $theme): ?array
    {
        if ($item->type !== 'builder-page' || !$item->reference || !$item->cmsPage) {
            return null;
        }

        $page = static::where('uuid', $item->reference)->first();
        if (!$page && ctype_digit((string) $item->reference)) {
            // Backwards compatibility for Page Finder values saved before UUID references.
            $page = static::find((int) $item->reference);
        }
        if (!$page || !$page->published_revision_id || !$page->published_is_published) {
            return null;
        }

        $pageUrl = static::getPageFinderUrl((string) $item->cmsPage, $page, $theme);
        if (!$pageUrl) {
            return null;
        }

        return [
            'url' => $pageUrl,
            'isActive' => mb_strtolower($pageUrl) === mb_strtolower($url),
            'mtime' => $page->published_at,
        ];
    }

    protected static function listPageFinderOptions(): array
    {
        $pages = static::where('published_is_published', true)
            ->whereNotNull('published_revision_id')
            ->with('published_revision')
            ->orderBy('published_sort_order')
            ->get();
        $byParent = $pages->groupBy(fn(self $page) => (int) ($page->published_parent_id ?: 0));

        $iterator = function(int $parentId) use (&$iterator, $byParent): array {
            $result = [];
            foreach ($byParent->get($parentId, collect()) as $page) {
                $children = $iterator((int) $page->id);
                $publishedTitle = (string) data_get($page->published_revision?->snapshot, 'page.title', $page->title);
                $result[$page->uuid] = $children
                    ? ['title' => $publishedTitle, 'items' => $children]
                    : $publishedTitle;
            }

            return $result;
        };

        return $iterator(0);
    }

    protected static function getPageFinderUrl(string $pageCode, self $page, Theme $theme): ?string
    {
        $cmsPage = CmsPage::loadCached($theme, $pageCode);
        if (!$cmsPage || !$cmsPage->hasComponent('builderPage')) {
            return null;
        }

        $properties = $cmsPage->getComponentProperties('builderPage');
        if (!preg_match('/^\s*\{\{\s*:([a-zA-Z0-9_]+)\s*\}\}\s*$/', (string) ($properties['value'] ?? ''), $matches)) {
            return null;
        }

        return CmsPage::url($cmsPage->getBaseFileName(), [$matches[1] => $page->published_fullslug]);
    }

    protected function buildFullslug(): string
    {
        if ($this->is_home) {
            return '';
        }
        $prefix = $this->parent ? trim($this->parent->fullslug, '/') : '';
        return trim($prefix . '/' . $this->slug, '/');
    }

    protected function assertOnlyHomePage(): void
    {
        $query = static::where('is_home', true)->where('id', '<>', $this->id ?: 0);
        is_null($this->site_id) ? $query->whereNull('site_id') : $query->where('site_id', $this->site_id);
        if ($query->exists()) {
            throw new \ValidationException(['is_home' => 'Tento web již má úvodní stránku.']);
        }
    }

    protected function assertFullslugIsUnique(): void
    {
        $query = static::where('fullslug', $this->fullslug)->where('id', '<>', $this->id ?: 0);
        is_null($this->site_id) ? $query->whereNull('site_id') : $query->where('site_id', $this->site_id);
        if ($query->exists()) {
            throw new \ValidationException(['slug' => 'Stránka se stejnou cestou už na tomto webu existuje.']);
        }
    }

    protected function assertParentIsValid(): void
    {
        if (!$this->parent_id) {
            return;
        }

        $parentId = (int) $this->parent_id;
        while ($parentId) {
            if ($this->exists && $parentId === (int) $this->id) {
                throw new \ValidationException(['parent' => 'Stránku nelze vložit pod ni samotnou ani pod jejího potomka.']);
            }
            $parentId = (int) (static::withoutGlobalScopes()->whereKey($parentId)->value('parent_id') ?: 0);
        }
    }
}
