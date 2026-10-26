<?php
declare(strict_types=1);

namespace Engine;

use Twig\Environment;
use Twig\Markup;

/**
 * Site + page + sections + Business info + theme → one complete HTML page.
 *
 * Pure: takes already-loaded rows, touches no database, so the same code
 * serves the admin preview and (later) the static exporter.
 */
final class Renderer
{
    public const DAYS = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];

    public function __construct(
        private readonly Environment $twig,
        private readonly SectionRegistry $registry,
        private readonly ThemeCompiler $theme,
        private readonly SchemaForm $form,
        private readonly UrlStrategy $urls,
        private readonly string $mode = 'preview',
        private readonly ?LayoutRegistry $layouts = null,
    ) {
    }

    /** Same renderer, different link strategy (the exporter renders each page at its own folder depth). */
    public function withUrls(UrlStrategy $urls): self
    {
        $copy = new self($this->twig, $this->registry, $this->theme, $this->form, $urls, $this->mode, $this->layouts);
        $copy->trackUrl = $this->trackUrl;
        return $copy;
    }

    /** @var array<int, array> media rows of the site being rendered */
    private array $media = [];
    /** @var array<string, array{title: string, bytes: int, url: string}> PDF documents of the site being rendered */
    private array $documents = [];

    private ?ItemPresenter $items = null;

    /** Where an exported DEMO site reports that it was opened (Phase 6A-3); '' = it reports nothing. */
    private string $trackUrl = '';

    /** Exports of sites in Demo mode carry a small beacon to this address. Previews and real sites never do. */
    public function trackDemoViews(string $url): self
    {
        $this->trackUrl = preg_match('#^https?://[^\s"<>]+$#', $url) ? $url : '';
        return $this;
    }

    public static function create(UrlStrategy $urls, string $mode = 'preview'): self
    {
        return new self(
            TwigFactory::create(APP_ROOT, APP_ENV === 'local'),
            SectionRegistry::instance(),
            ThemeCompiler::instance(),
            new SchemaForm(),
            $urls,
            $mode,
            LayoutRegistry::instance(),
        );
    }

    /**
     * Everything the <head> needs for a theme: the CSS blocks and the <body> classes.
     * Also used by the Design tab to swap styles in the preview without a reload.
     * @param string[] $scripts Indian scripts present on the page (FontLibrary::detectScripts)
     * @return array{fonts_css:string, theme_css:string, preset_css:string, custom_css:string, classes:string}
     */
    public function themeAssets(array $resolved, array $scripts, bool $withAltScheme = false): array
    {
        $fonts = $this->theme->fonts();
        $themeCss = $this->theme->css($resolved) . ($withAltScheme ? $this->theme->altCss($resolved) : '');
        $t = $resolved['tokens'];
        return [
            'font_preloads' => $fonts->preloads(
                [$t['font-heading'], (int) $t['weight-heading']],
                [$t['font-body'], (int) $t['weight-body']],
                fn (string $path) => $this->urls->asset($path),
                $resolved['custom_fonts']
            ),
            'fonts_css'  => $fonts->css(
                $this->theme->fontUses($resolved),
                $scripts,
                $resolved['tokens']['font-devanagari'],
                fn (string $path) => $this->urls->asset($path),
                $resolved['custom_fonts']
            ),
            'theme_css'  => $themeCss,
            'preset_css' => $this->theme->presetCss($resolved['base_preset']),
            'custom_css' => $resolved['custom_css'],
            'classes'    => implode(' ', $resolved['classes']),
        ];
    }

    /** All user-visible text of a page, for script detection. */
    public static function pageText(array $site, array $info, array $pages, array $sections): string
    {
        $parts = [(string) $site['name'], (string) ($info['tagline'] ?? ''), (string) ($info['address'] ?? '')];
        foreach ($pages as $p) {
            $parts[] = (string) $p['title'];
        }
        foreach ($sections as $s) {
            $parts[] = (string) ($s['content_json'] ?? '');
        }
        return implode(' ', $parts);
    }

    /**
     * @param array $site     sites row
     * @param array $info     site_info row (JSON columns may be strings or arrays) + optional "city"
     * @param array $pages    all pages of the site (for the menu)
     * @param array $page     the page being rendered
     * @param array $sections section rows of that page, in order
     */
    /**
     * @param array $media media library rows of the site keyed by id (MediaRepository::map), for media:ID images
     * @param array $items          all items of the site (ItemRepository::forSite), for "items" fields
     * @param array $itemCategories all item categories of the site
     */
    /**
     * @param array|null $homeSections sections of the home page: on other pages of a single-page
     *                                 site (legal pages) the menu links to the home page's sections
     */
    public function render(array $site, array $info, array $pages, array $page, array $sections, ?array $customPreset = null, array $media = [], array $items = [], array $itemCategories = [], ?array $homeSections = null): string
    {
        $ctx = $this->context($site, $info, $customPreset, $media, $items, $itemCategories);
        [$views, $usedTypes, $sectionsCss] = $this->buildViews($sections, $ctx);

        // Single-page sites (one menu page) get a menu of the home page's sections.
        $menu = $this->menu($pages, (string) $page['slug']);
        if (count($menu) <= 1) {
            if (($page['slug'] ?? '') === 'home' || $homeSections === null) {
                $menu = $this->anchorMenu($views, '') ?: $menu;
            } else {
                [$homeViews] = $this->buildViews($homeSections, $ctx);
                $menu = $this->anchorMenu($homeViews, $this->urls->page(['slug' => 'home'])) ?: $menu;
            }
        }

        $entry = Seo::entry($page['seo_json'] ?? null);
        $isHome = ($page['slug'] ?? '') === 'home';
        $title = $entry['title'] ?: $this->title($ctx, $isHome ? $ctx['seo']['home_title'] : $ctx['seo']['title_pattern'], (string) $page['title']);
        $description = $entry['description'] ?: $this->defaultDescription($ctx);
        $path = ExportUrls::pageDir($page);

        $jsonLd = [];
        if ($isHome) {
            $jsonLd[] = JsonLd::business($site, $ctx['info'], $info, $ctx['seo'], $ctx['siteUrl'], $description,
                $this->ogUrl($ctx, 'site'), $this->absolute($ctx, $this->mediaPath((string) ($info['logo'] ?? ''))));
        } elseif ($ctx['siteUrl'] !== '') {
            $jsonLd[] = JsonLd::breadcrumb([['name' => $site['name'], 'url' => $ctx['siteUrl']], ['name' => (string) $page['title'], 'url' => $ctx['siteUrl'] . $path]]);
        }

        return $this->assemble($ctx, $pages, $views, $usedTypes, $sectionsCss, $menu, [
            'title'            => (string) $page['title'],
            'slug'             => (string) $page['slug'],
            'meta_title'       => $title,
            'meta_description' => $description,
            'seo'              => $this->head($ctx, $path, $title, $description, $entry['noindex'], ['page-' . (int) ($page['id'] ?? 0), 'site'], 'website', $jsonLd, $isHome),
        ], self::pageText($site, $info, $pages, $sections));
    }

    /**
     * Detail page of one item (/products/{slug}/ …), with the site's header, footer and theme.
     * @param array $homeSections sections of the home page — for the in-page menu of single-page sites
     */
    public function renderItem(array $site, array $info, array $pages, array $homeSections, array $item, ?array $customPreset = null, array $media = [], array $items = [], array $itemCategories = []): string
    {
        $ctx = $this->context($site, $info, $customPreset, $media, $items, $itemCategories);
        $view = $this->items->one($item);
        $types = ItemTypes::instance();
        $type = $types->get((string) $item['type']);

        // Facts from the type's extra fields ("Serves: 2", "Qualification: MBBS") — shown as a list.
        $facts = [];
        foreach ($types->extra((string) $item['type']) as $f) {
            $text = trim((string) ($view['extra_text'][$f['name']] ?? ''));
            // Shown elsewhere on the page (second-language name) or saying nothing ("Not specified").
            $skip = in_array($f['name'], ['icon', 'highlighted', 'name_alt'], true) || ($f['name'] === 'diet' && ($view['extra']['diet'] ?? '') === 'none');
            if ($text !== '' && !$skip) {
                $facts[] = ['label' => $f['label'], 'text' => $text];
            }
        }
        // Related: same type and category (or same type), active, up to 4.
        $related = array_values(array_filter($items, fn ($i) => $i['type'] === $item['type'] && (int) $i['id'] !== (int) $item['id']
            && $i['status'] !== 'hidden' && (!$item['category_id'] || (int) $i['category_id'] === (int) $item['category_id'])));
        usort($related, fn ($a, $b) => [empty($a['images']), (int) $a['sort']] <=> [empty($b['images']), (int) $b['sort']]); // with photos first
        $related = array_map(fn ($i) => $this->items->one($i), array_slice($related, 0, 4));

        [$homeViews] = $this->buildViews($homeSections, $ctx);
        $homeUrl = $this->urls->page(['slug' => 'home']);
        $menu = $this->menu($pages, '');
        if (count($menu) <= 1) {
            $menu = $this->anchorMenu($homeViews, $homeUrl) ?: $menu;
        }
        // "Menu", "Products"…: back to the home section that lists this type, when there is one.
        $listing = null;
        foreach ($homeViews as $v) {
            if (!$v['missing'] && ($v['type'] === ItemPresenter::SECTION_FOR_TYPE[$item['type']] ?? '')) {
                $listing = $homeUrl . '#' . $v['anchor'];
                break;
            }
        }

        $name = $view['name'];
        $entry = Seo::entry($item['seo_json'] ?? null);
        $title = $entry['title'] ?: $this->title($ctx, $ctx['seo']['title_pattern'], $name);
        $description = $entry['description'] ?: ($view['short'] !== '' ? Seo::excerpt($view['short']) : Seo::excerpt((string) $view['long'])) ?: $this->defaultDescription($ctx);
        $segment = $this->detailTypes($site)[$item['type']] ?? $item['type'];
        $path = $segment . '/' . $item['slug'] . '/';

        $jsonLd = [];
        if ($ctx['siteUrl'] !== '') {
            $jsonLd[] = JsonLd::breadcrumb([['name' => $site['name'], 'url' => $ctx['siteUrl']], ['name' => $name, 'url' => $ctx['siteUrl'] . $path]]);
            $images = array_values(array_filter(array_map(fn ($v) => $this->absolute($ctx, $this->mediaPath((string) $v)), array_slice($item['images'] ?? [], 0, 4))));
            $jsonLd[] = JsonLd::item($view, $ctx['siteUrl'] . $path, $images, $description);
        }

        return $this->assemble($ctx, $pages, [], ['detail' => true], '', $menu, [
            'title'            => $name,
            'slug'             => (string) $item['slug'],
            'meta_title'       => $title,
            'meta_description' => $description,
            'seo'              => $this->head($ctx, $path, $title, $description, $entry['noindex'], ['item-' . (int) $item['id'], 'site'],
                                      $item['type'] === 'product' ? 'product' : 'website', $jsonLd),
        ], $name . ' ' . $view['short'], [
            'template' => 'detail.twig',
            'd'        => $view,
            'type'     => ['key' => (string) $item['type'], 'label' => (string) ($type['label'] ?? ''), 'plural' => (string) ($type['plural'] ?? '')],
            'facts'    => $facts,
            'related'  => $related,
            'listing'  => $listing,
        ]);
    }

    /** 404 page with the site's look. Links are made by the UrlStrategy (absolute base path for exports). */
    public function renderNotFound(array $site, array $info, array $pages, array $homeSections, ?array $customPreset = null, array $media = [], array $items = [], array $itemCategories = []): string
    {
        $ctx = $this->context($site, $info, $customPreset, $media, $items, $itemCategories);
        [$homeViews] = $this->buildViews($homeSections, $ctx);
        $menu = $this->menu($pages, '');
        if (count($menu) <= 1) {
            $menu = $this->anchorMenu($homeViews, $this->urls->page(['slug' => 'home'])) ?: $menu;
        }
        return $this->assemble($ctx, $pages, [], ['notfound' => true], '', $menu, [
            'title' => 'Page not found', 'slug' => '404', 'meta_title' => 'Page not found | ' . $site['name'], 'meta_description' => '',
            'seo'   => $this->head($ctx, null, '', '', true, [], 'website', []),
        ], (string) $site['name'], ['template' => 'notfound.twig']);
    }

    /** Everything every page of a site needs: theme, prepared Business info, placeholders, presenters. */
    private function context(array $site, array $info, ?array $customPreset, array $media, array $items, array $itemCategories): array
    {
        $this->media = $media;
        $this->documents = [];
        foreach ((array) ($this->decode($site['settings_json'] ?? null)['documents'] ?? []) as $d) {
            $id = is_array($d) ? (string) ($d['id'] ?? '') : '';
            if (preg_match('/^[a-f0-9]{16}$/', $id) && is_file(APP_ROOT . '/uploads/site-' . (int) $site['id'] . '/docs/' . $id . '.pdf')) {
                $this->documents[$id] = ['title' => (string) ($d['title'] ?? 'Document'), 'bytes' => (int) ($d['bytes'] ?? 0),
                    'url' => $this->urls->asset('uploads/site-' . (int) $site['id'] . '/docs/' . $id . '.pdf')];
            }
        }
        Region::set($region = Region::of($site)); // currency, phone rules, timezone of this site
        $placeholders = $this->placeholders($site, $info);
        $infoView = $this->prepareInfo($site, $info, $placeholders);
        $detail = $this->detailTypes($site);
        $this->items = new ItemPresenter($items, $itemCategories, fn (string $v) => $this->image($v), $infoView, $placeholders,
            fn (array $row) => isset($detail[$row['type']]) ? $this->urls->item($detail[$row['type']], (string) $row['slug'], (int) $row['id']) : null);
        return [
            'site'     => $site,
            'info'     => $infoView,
            'rawInfo'  => $info,
            'items'    => $items,
            'ph'       => $placeholders,
            'resolved' => $this->theme->resolve($this->decode($site['theme_json'] ?? null), $customPreset),
            'seo'      => Seo::settings($this->decode($site['settings_json'] ?? null)),
            'siteUrl'  => Seo::siteUrl($site),
            'demo'     => ($site['status'] ?? '') === 'demo',
            'region'   => $region,
        ];
    }

    /** Title from a pattern ({page} | {site} …). */
    private function title(array $ctx, string $pattern, string $page): string
    {
        return Seo::title($pattern, ['page' => $page, 'site' => $ctx['site']['name'], 'city' => $ctx['info']['city'], 'tagline' => $ctx['info']['tagline']]);
    }

    private function defaultDescription(array $ctx): string
    {
        return Seo::excerpt($ctx['seo']['description'] ?: $ctx['info']['tagline']);
    }

    /**
     * Everything SEO in <head> (and the tracking code at the end of <body>).
     * @param ?string  $path    page path inside the site ("" home, "about/"), null for the 404 page
     * @param string[] $ogKeys  share image keys to try, in order (OgImage files)
     */
    private function head(array $ctx, ?string $path, string $title, string $description, bool $noindex, array $ogKeys, string $ogType, array $jsonLd, bool $isHome = false): array
    {
        $url = $path !== null && $ctx['siteUrl'] !== '' ? $ctx['siteUrl'] . $path : '';
        $image = '';
        foreach ($ogKeys as $key) {
            if ($image = $this->ogUrl($ctx, $key)) {
                break;
            }
        }
        if ($ctx['demo']) {
            $noindex = true; // demo sites are never indexed (robots.txt says Disallow too)
        }
        $tracking = $this->mode === 'export' && !$ctx['demo'] ? Seo::tracking($ctx['seo']) : ['head' => '', 'body' => '', 'body_end' => ''];
        return [
            'canonical'    => $noindex ? '' : $url,
            'robots'       => $ctx['demo'] ? 'noindex, nofollow' : ($noindex ? 'noindex, follow' : ''),
            'og'           => $path === null ? null : [
                'type' => $ogType, 'title' => $title, 'description' => $description, 'url' => $url, 'image' => $image,
                'site_name' => (string) $ctx['site']['name'],
            ],
            'verification' => $isHome ? Seo::verification($ctx['seo']) : [],
            'jsonld'       => new Markup(JsonLd::scripts($jsonLd), 'UTF-8'),
            'head_code'    => new Markup($tracking['head'], 'UTF-8'), // IDs validated by Seo::clean; custom code is the admin's own
            'body_code'    => new Markup($tracking['body'], 'UTF-8'),
            'body_end'     => new Markup($tracking['body_end'], 'UTF-8'),
        ];
    }

    /** Absolute URL of a generated share image ('' without a domain or file). */
    private function ogUrl(array $ctx, string $key): string
    {
        $file = $ctx['siteUrl'] !== '' ? (new OgImage(APP_ROOT))->find((int) $ctx['site']['id'], $key) : null;
        return $file ? $ctx['siteUrl'] . $file : '';
    }

    /** Site-root-relative path → absolute URL ('' without a domain). */
    private function absolute(array $ctx, ?string $path): string
    {
        return $path && $ctx['siteUrl'] !== '' ? $ctx['siteUrl'] . ltrim($path, '/') : '';
    }

    /** File of a media:ID image for sharing / structured data: the largest normal variant. */
    private function mediaPath(string $value): ?string
    {
        $m = ($id = UrlRules::mediaId(trim($value))) ? ($this->media[$id] ?? null) : null;
        if (!$m) {
            return null;
        }
        $best = null;
        foreach ($m['variants'] as $v) {
            if (empty($v['wide']) && (!$best || (int) $v['w'] > (int) $best['w'])) {
                $best = $v;
            }
        }
        return $best['path'] ?? $m['path'];
    }

    /**
     * Item types with detail pages switched on (Publish tab): type => URL segment.
     * @return array<string, string>
     */
    public function detailTypes(array $site): array
    {
        $out = [];
        foreach ((array) ($this->decode($site['settings_json'] ?? null)['publish']['detail'] ?? []) as $type => $d) {
            $segment = strtolower(trim((string) ($d['segment'] ?? '')));
            if (!empty($d['on']) && isset(ItemPresenter::SECTION_FOR_TYPE[$type]) && preg_match('/^[a-z0-9][a-z0-9-]{0,40}$/', $segment)) {
                $out[$type] = $segment;
            }
        }
        return $out;
    }

    /** @return array{0: array, 1: array<string,bool>, 2: string} [views, used section types, sections CSS] */
    private function buildViews(array $sections, array $ctx): array
    {
        $placeholders = $ctx['ph'];
        $infoView = $ctx['info'];
        $resolved = $ctx['resolved'];
        $views = [];
        $usedTypes = [];
        $anchors = [];
        $sectionsCss = '';
        $styleFields = SectionStyle::fields();

        foreach ($sections as $row) {
            if (!(int) $row['is_enabled']) {
                continue;
            }
            $type = (string) $row['type'];
            $variant = (string) $row['variant'];
            $definition = $this->registry->get($type);
            if ($definition === null || !$this->registry->hasVariant($type, $variant)) {
                $views[] = ['missing' => true, 'id' => (int) $row['id'], 'type' => $type, 'variant' => $variant];
                continue;
            }

            $stored = json_decode((string) ($row['content_json'] ?? ''), true);
            $content = $this->form->normalize($definition['fields'], is_array($stored) ? $stored : []);

            // Section Style tab (style_json + custom_css), scoped to this section.
            $style = $this->form->normalize($styleFields, $this->decode($row['style_json'] ?? null));
            $isFirst = !array_filter($views, fn ($v) => !$v['missing']);
            $compiled = SectionStyle::compile((int) $row['id'], $style, (string) ($row['custom_css'] ?? ''), $resolved['tokens'], fn (string $v, bool $wide = false) => $this->backgroundUrl($v, $wide), $isFirst);
            $prepared = $this->prepare($definition['fields'], $content, $placeholders, $infoView);

            // "expire": {"list": "offers", "date": "ends"} — drop entries whose end date has passed
            // (India time). site.js repeats this in the browser for exported pages.
            if (($exp = $definition['expire'] ?? null) && is_array($prepared[$exp['list']] ?? null)) {
                $prepared[$exp['list']] = array_values(array_filter(
                    $prepared[$exp['list']],
                    fn ($o) => ($o[$exp['date']] ?? '') === '' || $o[$exp['date']] >= $infoView['date']
                ));
            }

            // Sections fed by the Content tab ("hide_if_empty": ["library"]) are left out of the
            // real site while that list is empty; the admin preview shows a hint instead.
            if ($this->mode !== 'preview' && $this->isEmptyList($definition, $prepared, $infoView)) {
                continue;
            }
            $sectionsCss .= $compiled['css'] !== '' ? $compiled['css'] . "\n" : '';

            // First section of a type gets the type as its id (#contact), later ones #contact-2 …
            $anchors[$type] = ($anchors[$type] ?? 0) + 1;
            $views[] = [
                'missing'        => false,
                'id'             => (int) $row['id'],
                'anchor'         => $anchors[$type] === 1 ? $type : $type . '-' . $anchors[$type],
                'type'           => $type,
                'variant'        => $variant,
                'template'       => $this->registry->template($type, $variant),
                'classes'        => trim(implode(' ', array_merge(["s s-{$type} s-{$type}--{$variant}", match ((string) ($row['visibility'] ?? 'all')) {
                    'desktop' => 'only-desktop',
                    'mobile'  => 'only-mobile',
                    default   => '',
                }], $compiled['classes']))),
                'divider_top'    => new Markup($compiled['divider_top'], 'UTF-8'),
                'divider_bottom' => new Markup($compiled['divider_bottom'], 'UTF-8'),
                'first'          => $isFirst, // first visible section: its images load eagerly
                'menu_label'     => trim((string) $style['menu_label']),
                'menu_hide'      => !empty($style['menu_hide']),
                'preview'        => $this->mode === 'preview',
                'c'              => $prepared,
            ];
            $usedTypes[$type] = true;
        }
        return [$views, $usedTypes, $sectionsCss];
    }

    /**
     * CSS, header/footer, fonts and the page template around a body of section views
     * (or a detail / 404 body).
     * @param array<string,bool> $usedTypes section types on the page, plus "detail" / "notfound" for those bodies
     * @param array|null         $body      ['template' => 'detail.twig', …vars] for non-section pages
     */
    private function assemble(array $ctx, array $pages, array $views, array $usedTypes, string $sectionsCss, array $menu, array $pageMeta, string $pageText, ?array $body = null): string
    {
        $site = $ctx['site'];
        $info = $ctx['rawInfo'];
        $infoView = $ctx['info'];
        $resolved = $ctx['resolved'];
        $placeholders = $ctx['ph'];

        $css = (string) @file_get_contents(APP_ROOT . '/layouts/base.css');
        $sectionsJs = '';
        foreach (array_keys($usedTypes) as $type) {
            if ($type === 'detail' || $type === 'notfound') {
                $css .= "\n/* {$type} page */\n" . (string) @file_get_contents(APP_ROOT . "/layouts/{$type}.css");
                if ($type === 'detail') { // photo gallery on detail pages uses the gallery lightbox
                    $sectionsJs .= "\n/* lightbox */\n" . $this->registry->js('gallery');
                    $css .= "\n" . CssPrune::byVariants($this->registry->css('gallery'), ['s-gallery' => ['none']]);
                }
                continue;
            }
            $js = $this->registry->js($type);
            $sectionsJs .= $js !== '' ? "\n/* section: {$type} */\n" . $js : '';
            $css .= "\n/* section: {$type} */\n" . $this->registry->css($type);
        }
        // Menu item photos open in the gallery lightbox: bring it along when the page has no gallery.
        $menuPhotos = array_filter($views, fn ($v) => !$v['missing'] && $v['type'] === 'menu' && !empty($v['c']['show_photos']));
        if ($menuPhotos && !isset($usedTypes['gallery'])) {
            $sectionsJs .= "\n/* lightbox */\n" . $this->registry->js('gallery');
            $css .= "\n" . CssPrune::byVariants($this->registry->css('gallery'), ['s-gallery' => ['none']]);
        }

        $layouts = $this->layouts ?? LayoutRegistry::instance();
        $css .= "\n/* header, footer, site elements */\n" . $layouts->css();

        $chrome = $this->chrome($layouts, $this->decode($site['settings_json'] ?? null), $resolved, $placeholders, $infoView, $views);
        // Exported pages carry only the CSS of the variants they use.
        if ($this->mode !== 'preview') {
            $keep = ['site-header' => [$chrome['header']['variant']], 'site-footer' => [$chrome['footer']['variant']]];
            foreach ($views as $v) {
                if (!$v['missing']) {
                    $keep['s-' . $v['type']][] = $v['variant'];
                }
            }
            $css = CssPrune::byVariants($css, $keep);
        }
        // Design style (Editorial, Bento …): its rules live under body.ds-{key}; kept whole (they are small).
        $styleKey = (string) ($this->decode($site['settings_json'] ?? null)['design_style'] ?? '');
        $styleCss = $styleKey !== '' ? DesignStyles::css($styleKey) : '';
        if ($styleCss !== '') {
            $css .= "\n/* design style: {$styleKey} */\n" . $styleCss;
        }

        $assets = $this->themeAssets(
            $resolved,
            // Indian scripts on the page (fonts are added only for those): page text + Content-tab item names.
            FontLibrary::detectScripts($pageText . ' ' . implode(' ', array_column($ctx['items'], 'name'))
                . ' ' . implode(' ', array_map(fn ($i) => (string) ($i['extra']['name_alt'] ?? ''), $ctx['items']))),
            $chrome['e']['dark_toggle']
        );

        TwigExtension::resetIcons();
        $html = $this->twig->render('page.twig', [
            'mode'      => $this->mode,
            'site'      => ['id' => (int) $site['id'], 'name' => (string) $site['name'], 'slug' => (string) $site['slug']],
            'page'      => $pageMeta,
            'body'      => $body,
            'menu'      => $menu,
            'header'    => $chrome['header'],
            'footer'    => $chrome['footer'],
            'e'         => $chrome['e'],
            'elements_template' => $chrome['elements_template'],
            'site_js'   => new Markup((string) @file_get_contents(APP_ROOT . '/layouts/site.js'), 'UTF-8'),
            'sections_js' => new Markup($sectionsJs, 'UTF-8'), // script.js of the section types on this page (no "</script" allowed)
            'home_url'  => $this->urls->page(['slug' => 'home']),
            'legal_links' => $this->legalLinks($pages),
            'demo'      => $ctx['demo'],
            'track_url' => $this->mode === 'export' && $ctx['demo'] ? $this->trackUrl : '',
            'region'    => ['og_locale' => $ctx['region']->og_locale, 'timezone' => $ctx['region']->timezone, 'utc_offset' => $ctx['region']->utc_offset],
            'info'      => $infoView,
            'sections'  => $views,
            'theme_css'    => new Markup($assets['theme_css'], 'UTF-8'),
            'fonts_css'    => new Markup($assets['fonts_css'], 'UTF-8'),
            'font_preloads' => $assets['font_preloads'],
            'preset_css'   => new Markup($assets['preset_css'], 'UTF-8'),
            'custom_css'   => new Markup($assets['custom_css'], 'UTF-8'), // sanitized by CssSanitizer
            'body_classes' => $assets['classes'] . ($styleCss !== '' ? ' ds-' . $styleKey : ''),
            'css'       => new Markup($css, 'UTF-8'),
            'sections_css' => new Markup($sectionsCss, 'UTF-8'), // built from validated values + CssSanitizer
            'year'      => date('Y'),
        ]);

        // Demo sites say so when they show sample (stock) photos.
        $note = $ctx['demo'] && StockPhotos::used(StockPhotos::stems($this->media, APP_ROOT), $html) ? '<span class="footer-demo-note">Sample images — for demonstration only.</span>' : '';
        $html = str_replace('<!--wf-demo-note-->', $note, $html);

        $html = str_replace('<!--wf-image-preload-->', TwigExtension::imagePreload(), $html);

        // Every icon() used on the page, once, as <symbol>s at the top of <body>.
        return str_replace('<!--wf-icon-sprite-->', TwigExtension::iconSprite(), $html);
    }

    /** Published legal pages (privacy, terms …) for the footer. */
    private function legalLinks(array $pages): array
    {
        $out = [];
        foreach ($pages as $p) {
            if (($p['type'] ?? '') === 'legal' && ($p['status'] ?? 'published') === 'published') {
                $out[] = ['title' => (string) $p['title'], 'url' => $this->urls->page($p)];
            }
        }
        return $out;
    }

    private const SOCIAL = [
        'facebook' => 'Facebook', 'instagram' => 'Instagram', 'youtube' => 'YouTube', 'twitter-x' => 'X (Twitter)',
        'linkedin' => 'LinkedIn', 'pinterest' => 'Pinterest', 'telegram' => 'Telegram', 'google' => 'Google reviews',
    ];

    /**
     * Header, footer and site elements from sites.settings_json, ready for templates.
     * Variant: the site's choice, else the preset's default.
     */
    private function chrome(LayoutRegistry $layouts, array $settings, array $resolved, Placeholders $ph, array $info, array $views): array
    {
        $parts = [];
        foreach (['header' => $resolved['header'], 'footer' => $resolved['footer'], 'elements' => ''] as $part => $presetDefault) {
            $fields = $layouts->fields($part);
            $stored = is_array($settings[$part]['settings'] ?? null) ? $settings[$part]['settings'] : [];
            $raw = $this->form->normalize($fields, $stored);
            $variant = $layouts->variant($part, (string) ($settings[$part]['variant'] ?? ''), $presetDefault);
            $parts[$part] = [
                'variant'  => $variant,
                'template' => $layouts->template($part, $variant),
                'raw'      => $raw,
                'c'        => $this->prepare($fields, $raw, $ph, $info),
            ];
        }

        // Header
        $h = $parts['header'];
        $first = $views[0] ?? null;
        $overHero = $first !== null && !$first['missing'] && $first['type'] === 'hero' && in_array($first['variant'], ['v2', 'v13'], true); // full-screen photo heroes
        $menuStyle = in_array($h['raw']['mobile_menu'] ?? '', ['slide', 'fullscreen', 'dropdown'], true) ? $h['raw']['mobile_menu'] : 'slide';
        $header = [
            'template' => $h['template'],
            'variant'  => $h['variant'],
            'h'        => $h['c'],
            'logo_h'   => max(24, min(96, (int) ($h['raw']['logo_height'] ?? 42))),
            'classes'  => implode(' ', array_filter([
                'menu-' . $menuStyle,
                !empty($h['raw']['sticky']) ? 'is-sticky' : '',
                !empty($h['raw']['shrink']) ? 'has-shrink' : '',
                $overHero ? 'is-over-hero' : '',
            ])),
        ];

        // Footer
        $f = $parts['footer'];
        $creditUrl = trim((string) ($f['raw']['credit_url'] ?? ''));
        $footer = [
            'template'   => $f['template'],
            'variant'    => $f['variant'],
            'f'          => $f['c'],
            'social'     => $info['social'], // social links live in Business info since Phase 4A
            'copyright'  => str_replace('{year}', date('Y'), (string) ($f['c']['copyright'] ?? '')),
            'credit_url' => UrlRules::isHttpUrl($creditUrl) ? $creditUrl : '',
        ];

        // Site elements
        $e = $parts['elements']['raw'];
        $message = (string) ($parts['elements']['c']['whatsapp_message'] ?? '');
        $waHref = $info['whatsapp'] ? $info['whatsapp']['href'] . ($message !== '' ? '?text=' . rawurlencode($message) : '') : '';
        $callHref = $info['phone']['href'] ?? '';
        $targets = [
            'whatsapp'  => [$waHref, 'whatsapp', 'WhatsApp', true],
            'call'      => [$callHref, 'telephone', 'Call', false],
            'direction' => [$info['map_link'], 'geo-alt', 'Directions', true],
        ];

        $floating = [];
        $floatingMode = (string) ($e['floating'] ?? 'whatsapp');
        foreach (['whatsapp', 'call'] as $type) {
            if (($floatingMode === $type || $floatingMode === 'both') && $targets[$type][0] !== '') {
                $floating[] = ['type' => $type, 'href' => $targets[$type][0], 'icon' => $targets[$type][1], 'external' => $targets[$type][3],
                               'label' => $type === 'whatsapp' ? 'Chat on WhatsApp' : 'Call us'];
            }
        }

        $bar = [];
        if (!empty($e['bottom_bar'])) {
            foreach ($e['bottom_bar_items'] ?? [] as $item) {
                $action = (string) ($item['action'] ?? '');
                if (!isset($targets[$action]) || $targets[$action][0] === '') {
                    continue; // e.g. no WhatsApp number in Business info
                }
                [$href, $icon, $defaultLabel, $external] = $targets[$action];
                $label = $ph->text(trim((string) ($item['label'] ?? '')));
                $bar[] = ['action' => $action, 'href' => $href, 'icon' => $icon, 'label' => $label !== '' ? $label : $defaultLabel, 'external' => $external];
            }
        }

        $announcement = null;
        $text = $ph->text(trim((string) ($e['announce_text'] ?? '')));
        $end = (string) ($e['announce_end'] ?? '');
        if (!empty($e['announce']) && $text !== '' && ($end === '' || $end >= date('Y-m-d'))) {
            $link = trim((string) ($e['announce_link'] ?? ''));
            $bg = ColorEngine::normalize((string) ($e['announce_bg'] ?? ''));
            $color = ColorEngine::normalize((string) ($e['announce_color'] ?? '')) ?? ($bg !== null ? ColorEngine::bestText($bg) : null);
            $announcement = [
                'text'     => $text,
                'href'     => UrlRules::isLink($link) ? $link : '',
                'external' => UrlRules::isHttpUrl($link),
                'start'    => (string) ($e['announce_start'] ?? ''),
                'end'      => $end,
                'style'    => ($bg !== null ? "--announce-bg: {$bg};" : '') . ($color !== null ? " --announce-color: {$color};" : ''),
            ];
        }

        // Emergency bar: two numbers a visitor in a hurry can tap. A number left empty comes from Business info.
        $emergency = [];
        if (!empty($e['emergency'])) {
            $fallback = [$info['phones'][0]['display'] ?? '', $info['phones'][1]['display'] ?? ($info['phones'][0]['display'] ?? '')];
            foreach ([['emergency', 'telephone-fill', '24×7 Emergency'], ['ambulance', 'truck', 'Ambulance']] as $i => [$key, $icon, $defaultLabel]) {
                $number = trim((string) ($e[$key . '_phone'] ?? '')) ?: (string) $fallback[$i];
                $digits = UrlRules::phoneDigits($number);
                if ($digits !== '') {
                    $emergency[] = ['kind' => $key, 'icon' => $icon, 'label' => $ph->text(trim((string) ($e[$key . '_label'] ?? ''))) ?: $defaultLabel,
                                    'display' => $number, 'href' => 'tel:' . $digits];
                }
            }
        }

        $side = ($e['floating_side'] ?? 'right') === 'left' ? 'left' : 'right';
        return [
            'header'            => $header,
            'footer'            => $footer,
            'elements_template' => $parts['elements']['template'],
            'e'                 => [
                'floating_items'   => $floating,
                'floating_side'    => $side,
                'bottom_bar_items' => $bar,
                'announcement'     => $announcement,
                'emergency'        => $emergency,
                'back_to_top'      => !empty($e['back_to_top']),
                'back_to_top_side' => $floating && $side === 'right' ? 'left' : 'right',
                'dark_toggle'      => !empty($e['dark_toggle']),
            ],
        ];
    }

    /**
     * Nothing to show on the real site:
     *  - "hide_if_empty": fields (an items list, or a repeater) with no entries. Items fields in
     *    sections with a "source" select (manual / library) only count when the library is chosen.
     *  - "requires_info": Business info values that are empty (e.g. no map / no opening hours).
     */
    private function isEmptyList(array $definition, array $c, array $info): bool
    {
        foreach ($definition['hide_if_empty'] ?? [] as $field) {
            if (str_contains($field, '.')) { // "items.document": hidden unless an entry has a document
                [$list, $sub] = explode('.', $field, 2);
                if (!array_filter((array) ($c[$list] ?? []), fn ($row) => is_array($row) && !empty($row[$sub]))) {
                    return true;
                }
                continue;
            }
            if (str_contains($field, '|')) { // "logos|chips": lists of different variants — hidden only when all are empty
                if (!array_filter(explode('|', $field), fn ($f) => !empty($c[$f]))) {
                    return true;
                }
                continue;
            }
            $value = $c[$field] ?? null;
            if (is_array($value) && isset($value['items'])) {
                if ($value['items'] === [] && (!isset($c['source']) || $c['source'] === 'library')) {
                    return true;
                }
            } elseif ($value === [] && (!isset($c['source']) || $c['source'] !== 'library')) {
                return true;
            }
        }
        foreach ($definition['requires_info'] ?? [] as $key) {
            if (empty($info[$key])) {
                return true;
            }
        }
        return false;
    }

    /** Menu of in-page anchors for single-page sites. */
    /** @param string $prefix '' on the page itself, the home URL from other pages ("../#menu") */
    /** Types marked "in_menu": false (hero, call-to-action, map, branches …) only with their own menu label; a title already listed is not repeated. */
    private function anchorMenu(array $views, string $prefix): array
    {
        $items = [];
        $seen = [];
        foreach ($views as $v) {
            $def = $this->registry->get($v['type']);
            if ($v['missing'] || $v['menu_hide'] || ($v['menu_label'] === '' && !$def['in_menu'])) {
                continue;
            }
            $title = $v['menu_label'] !== '' ? $v['menu_label'] : $def['menu_title'];
            $key = mb_strtolower(trim($title));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $items[] = [
                'title'  => $title,
                'url'    => $prefix . '#' . $v['anchor'],
                'active' => false,
            ];
        }
        return $items;
    }

    private function placeholders(array $site, array $info): Placeholders
    {
        $phones = $this->phoneList($info);
        return new Placeholders([
            'business' => (string) $site['name'],
            'phone'    => $phones[0]['display'] ?? '',
            'whatsapp' => (string) ($info['whatsapp'] ?? ''),
            'email'    => (string) ($info['email'] ?? ''),
            'address'  => (string) ($info['address'] ?? ''),
            'city'     => $this->city($info),
            'tagline'  => (string) ($info['tagline'] ?? ''),
            'year'     => date('Y'), // "Admissions open {year}"
        ]);
    }

    /** The site's own city (Business info), else the client's city. */
    private function city(array $info): string
    {
        $city = trim((string) ($info['city'] ?? ''));
        return $city !== '' ? $city : trim((string) ($info['client_city'] ?? ''));
    }

    /** Phones as [{label, display, href}] — accepts the old ["98765…"] format too. */
    private function phoneList(array $info): array
    {
        $out = [];
        foreach ($this->decode($info['phones_json'] ?? null) as $p) {
            $number = trim((string) (is_array($p) ? ($p['number'] ?? '') : $p));
            if ($number !== '') {
                $out[] = [
                    'label'   => is_array($p) ? trim((string) ($p['label'] ?? '')) : '',
                    'display' => $number,
                    'href'    => 'tel:' . UrlRules::phoneDigits($number),
                ];
            }
        }
        return $out;
    }

    /** Business info shaped for templates: links already built, empty values removed. */
    private function prepareInfo(array $site, array $info, Placeholders $ph): array
    {
        $phones = $this->phoneList($info);
        $whatsapp = trim((string) ($info['whatsapp'] ?? ''));
        $wa = UrlRules::whatsappNumber($whatsapp);
        $email = trim((string) ($info['email'] ?? ''));
        $address = trim((string) ($info['address'] ?? ''));
        $city = $this->city($info);
        $pincode = trim((string) ($info['pincode'] ?? ''));
        $fullAddress = trim($address . ($city !== '' && !str_contains($address, $city) ? ", {$city}" : '') . ($pincode !== '' ? " {$pincode}" : ''), ", \n");

        // Opening hours (Asia/Kolkata), only days that have something to show.
        $week = BusinessHours::normalize($this->decode($info['hours_json'] ?? null));
        $hours = [];
        foreach (BusinessHours::DAYS as $key => $day) {
            $label = BusinessHours::label($week[$key]);
            if ($label !== '') {
                $hours[] = ['key' => $key, 'day' => $day, 'short' => substr($day, 0, 3), 'text' => $label,
                            'closed' => $week[$key]['closed'], 'slots' => $week[$key]['slots']];
            }
        }

        $holidayData = $this->decode($info['holiday_json'] ?? null);
        $holiday = BusinessHours::holidayActive($holidayData) ? [
            'message' => $ph->text(trim((string) ($holidayData['message'] ?? '')) ?: 'We are closed today.'),
            'until'   => (string) ($holidayData['until'] ?? ''),
        ] : null;

        $mapEmbed = UrlRules::mapEmbed((string) ($info['map_url'] ?? ''));
        $lat = is_numeric($info['lat'] ?? null) ? (float) $info['lat'] : null;
        $lng = is_numeric($info['lng'] ?? null) ? (float) $info['lng'] : null;
        $query = $lat !== null && $lng !== null ? "{$lat},{$lng}" : $fullAddress;
        if ($mapEmbed === '' && $query !== '') {
            $mapEmbed = 'https://maps.google.com/maps?q=' . rawurlencode($query) . '&output=embed';
        }

        $social = [];
        foreach ($this->decode($info['social_json'] ?? null) as $network => $s) {
            // [{network, url}] list, or {network: url} map
            [$network, $url] = is_array($s) ? [(string) ($s['network'] ?? ''), (string) ($s['url'] ?? '')] : [(string) $network, (string) $s];
            $url = trim($url);
            if (isset(self::SOCIAL[$network]) && UrlRules::isHttpUrl($url)) {
                $social[] = ['url' => $url, 'icon' => $network, 'label' => self::SOCIAL[$network]];
            }
        }

        $branches = [];
        foreach ($this->decode($info['branches_json'] ?? null) as $b) {
            if (!is_array($b) || trim((string) ($b['name'] ?? '')) === '') {
                continue;
            }
            $bAddress = trim((string) ($b['address'] ?? ''));
            $bPhone = trim((string) ($b['phone'] ?? ''));
            $branches[] = [
                'name'      => trim((string) $b['name']),
                'address'   => $bAddress,
                'phone'     => $bPhone !== '' ? ['display' => $bPhone, 'href' => 'tel:' . UrlRules::phoneDigits($bPhone)] : null,
                'hours'     => trim((string) ($b['hours'] ?? '')),
                'map_embed' => UrlRules::mapEmbed((string) ($b['map_url'] ?? '')) ?: ($bAddress !== '' ? 'https://maps.google.com/maps?q=' . rawurlencode($bAddress) . '&output=embed' : ''),
                'map_link'  => $bAddress !== '' ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($bAddress) : '',
            ];
        }

        // Favicons are generated into uploads/site-{id}/favicon/ when Business info is saved.
        $favicons = [];
        $faviconDir = 'uploads/site-' . (int) $site['id'] . '/favicon';
        if (is_file(APP_ROOT . "/{$faviconDir}/favicon-32.png")) {
            $v = '?v=' . filemtime(APP_ROOT . "/{$faviconDir}/favicon-32.png");
            foreach (MediaProcessor::FAVICON_SIZES as $size) {
                $favicons[] = ['size' => $size, 'url' => $this->urls->asset("{$faviconDir}/favicon-{$size}.png") . $v];
            }
        }

        return [
            'business'  => (string) $site['name'],
            'tagline'   => trim((string) ($info['tagline'] ?? '')),
            'logo'      => $this->image(trim((string) ($info['logo'] ?? ''))),
            'logo_dark' => $this->image(trim((string) ($info['logo_dark'] ?? ''))),
            'favicons'  => $favicons,
            'phones'    => $phones,
            'phone'     => $phones[0] ?? null,
            'whatsapp'  => $wa !== '' ? ['display' => $whatsapp, 'href' => 'https://wa.me/' . $wa] : null,
            'email'     => $email !== '' ? ['display' => $email, 'href' => 'mailto:' . $email] : null,
            'address'   => $fullAddress,
            'city'      => $city,
            'pincode'   => $pincode,
            'map_embed' => $mapEmbed,
            // The place's own Google Maps link when Business info has one, else a search for the address.
            'map_link'  => UrlRules::directionsLink((string) ($this->decode($site['settings_json'] ?? null)['directions_url'] ?? ''))
                ?: ($query !== '' ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($query) : ''),
            'hours'     => $hours,
            'hours_week' => $week,
            'hours_data' => json_encode(BusinessHours::compact($week)), // for the browser's "Open now" check
            'open'      => BusinessHours::status($week, $holiday !== null),
            'today'     => strtolower(BusinessHours::now()->format('D')),
            'date'      => BusinessHours::now()->format('Y-m-d'), // India date, for offer end dates
            'holiday'   => $holiday,
            'social'    => $social,
            'branches'  => $branches,
        ];
    }

    /** Content values → template-ready values (placeholders, URLs, CTA links, safe HTML). */
    private function prepare(array $fields, array $content, Placeholders $ph, array $info): array
    {
        $out = [];
        foreach ($fields as $f) {
            if ($f['type'] === 'heading') {
                continue;
            }
            $value = $content[$f['name']];
            $out[$f['name']] = match ($f['type']) {
                'text', 'textarea' => $ph->text((string) $value),
                'richtext'         => new Markup($ph->html((string) $value), 'UTF-8'), // sanitized on save
                'html'             => new Markup($ph->html((string) $value), 'UTF-8'), // Sanitizer::customHtml on save
                'image'            => $this->image((string) $value),
                'gallery'          => array_values(array_filter(array_map(fn ($v) => $this->image((string) $v), (array) $value))),
                'cta'              => $this->cta($value, $ph, $info),
                'repeater'         => array_map(fn ($item) => $this->prepare($f['fields'], $item, $ph, $info), $value),
                'items'            => $this->items?->present($f['item_type'], $value) ?? ['items' => [], 'categories' => []],
                'document'         => $this->documents[(string) $value] ?? null,
                'date'             => SchemaForm::date((string) $value),
                default            => $value,
            };
        }
        return $out;
    }

    private function cta(array $cta, Placeholders $ph, array $info): array
    {
        $value = trim($cta['value']);
        $external = false;
        switch ($cta['type']) {
            case 'whatsapp':
                $number = UrlRules::whatsappNumber($value);
                $href = $number !== '' ? 'https://wa.me/' . $number : ($info['whatsapp']['href'] ?? '');
                $external = true;
                break;
            case 'call':
                $href = $value !== '' ? 'tel:' . UrlRules::phoneDigits($value) : ($info['phone']['href'] ?? '');
                break;
            case 'scroll':
                $href = $value !== '' ? '#' . ltrim($value, '#') : '';
                break;
            default: // link
                $href = UrlRules::isLink($value) ? $value : '';
                $external = UrlRules::isHttpUrl($value);
        }
        $label = $ph->text($cta['label']);
        return [
            'label'    => $label,
            'type'     => $cta['type'],
            'href'     => $href,
            'external' => $external,
            'enabled'  => $label !== '' && $href !== '',
        ];
    }

    /**
     * Image value → ImageRef ("" when empty/invalid). media:ID resolves through the
     * library rows given to render(): original + WebP variants for srcset, real size.
     */
    private function image(string $value): ImageRef|string
    {
        $value = trim($value);
        if ($value === '' || !UrlRules::isImage($value)) {
            return '';
        }
        if ($id = UrlRules::mediaId($value)) {
            $m = $this->media[$id] ?? null;
            if ($m === null) {
                return ''; // deleted or belongs to another site
            }
            // WebP variants (400/800/1600, + a wide one ≤2400 for full-width use). The original is
            // used only when no variant covers its size (small images, SVG) — exports stay light.
            $v = '?v=' . (strtotime((string) ($m['updated_at'] ?? '')) ?: 1);
            $sources = [];
            foreach ($m['variants'] as $variant) {
                $sources[] = ['w' => (int) $variant['w'], 'url' => $this->urls->asset($variant['path']) . $v, 'wide' => !empty($variant['wide']) || (int) $variant['w'] > 1600];
            }
            usort($sources, fn ($a, $b) => $a['w'] <=> $b['w']);
            $normal = array_values(array_filter($sources, fn ($s) => !$s['wide']));
            $original = $this->urls->asset($m['path']) . $v;
            $width = (int) ($m['width'] ?? 0);
            if ($normal && $width > end($normal)['w'] && $width <= 1600) {
                $sources[] = ['w' => $width, 'url' => $original, 'wide' => false]; // no variant as big as the original
                usort($sources, fn ($a, $b) => $a['w'] <=> $b['w']);
                $normal[] = end($sources);
            }
            $src = $normal ? end($normal)['url'] : $original;
            return new ImageRef($src, $sources, $width ?: null, $m['height'] ? (int) $m['height'] : null, (string) ($m['alt'] ?? ''), $id);
        }
        return new ImageRef(UrlRules::isHttpUrl($value) ? $value : $this->urls->asset($value));
    }

    /** URL for a CSS background: the 1600px variant, or with $wide the 2400px one (large screens). */
    private function backgroundUrl(string $value, bool $wide = false): ?string
    {
        $img = $this->image($value);
        if (!$img instanceof ImageRef) {
            return null;
        }
        foreach (array_reverse($img->sources) as $s) {
            if ($wide ? !empty($s['wide']) : empty($s['wide'])) {
                return $s['url'];
            }
        }
        return $wide ? null : $img->src;
    }

    private function menu(array $pages, string $current): array
    {
        $items = array_filter($pages, fn ($p) => (int) $p['in_menu'] === 1 && ($p['status'] ?? 'published') === 'published');
        usort($items, fn ($a, $b) => [(int) $a['sort'], (int) $a['id']] <=> [(int) $b['sort'], (int) $b['id']]);
        return array_map(fn ($p) => [
            'title'  => (string) $p['title'],
            'url'    => $this->urls->page($p),
            'active' => $p['slug'] === $current,
        ], array_values($items));
    }

    private function decode(mixed $json): array
    {
        if (is_array($json)) {
            return $json;
        }
        $data = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        return is_array($data) ? $data : [];
    }
}
