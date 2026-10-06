<?php
declare(strict_types=1);

use Engine\SchemaForm;
use Engine\SectionRegistry;
use Engine\SectionStyle;
use Engine\StockPhotos;
use Engine\UrlRules;

/**
 * Copy a section or a whole page to another site (Phase 7A-2).
 *
 * Texts: between two sites of the same client they are copied as they are. To a site of ANOTHER
 * client the source business's own name, phone, WhatsApp, e-mail, address and city become
 * {business} {phone} … (filled from the target's Business info); what cannot be replaced — staff
 * and reviewer names, local places, other numbers and links — is listed in $textWarnings.
 *
 * Photos: between two sites of the same client every photo used is copied into the target's
 * Media library (by hash, no double files). To a site of ANOTHER client only stock photos travel;
 * the source client's own photos are left out (the field is emptied) and listed in the warnings.
 *
 * Item lists lose their category (categories belong to a site). A global block arrives as an
 * ordinary section.
 */
final class SectionCopier
{
    /** @var array<int, array> media rows of the source site */
    private array $media;
    /** @var array<string, string> hash => stock path */
    private array $stock;
    /** @var array<int, int> source media id => target media id */
    private array $copied = [];
    /** @var string[] photos left out */
    public array $warnings = [];
    /** @var string[] texts to check by hand (another client's site only) */
    public array $textWarnings = [];
    public int $photos = 0;
    public int $textsChanged = 0;
    /** @var ?array Blueprint::copyGuard() of the source — null between sites of one client */
    private ?array $guard = null;

    public function __construct(private readonly array $source, private readonly array $target)
    {
        $this->media = MediaRepository::map((int) $source['id']);
        $this->stock = StockPhotos::hashes(APP_ROOT);
        $this->guard = $this->sameClient() ? null : Blueprint::copyGuard($source);
    }

    public function sameClient(): bool
    {
        return (int) $this->source['client_id'] === (int) $this->target['client_id'];
    }

    /** @return int new section id (at the end of the target page); 0 when it could not be copied */
    public function section(array $section, int $targetPageId, string $pageTitle = ''): int
    {
        $registry = SectionRegistry::instance();
        $def = $registry->get((string) $section['type']);
        $label = ($pageTitle !== '' ? $pageTitle . ' › ' : '') . ($def['label'] ?? $section['type']);
        $form = new SchemaForm();

        if (!$def) { // its media references could not be found, so it cannot be copied safely
            $this->warnings[] = $label . ': section type is not installed — not copied';
            return 0;
        }
        $content = json_decode((string) ($section['content_json'] ?? ''), true) ?: [];
        {
            $local = Blueprint::localFields((string) $section['type']);
            $content = Blueprint::mapFields($def['fields'], $form->normalize($def['fields'], $content), function (string $type, mixed $v, array $f) use ($label, $local) {
                $where = $label . ' › ' . ($f['label'] ?? $f['name']);
                if ($this->guard && in_array($f['name'], $local, true) && trim((string) $v) !== '') {
                    $this->textWarnings[] = $where . ': local places “' . mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', (string) $v)), 0, 60, '…') . '”';
                }
                return match ($type) {
                    'text', 'textarea', 'richtext', 'html' => $this->text((string) $v, $where),
                    'cta'     => $this->cta($v, $where),
                    'image'   => $this->image((string) $v, $label . ' › ' . ($f['label'] ?? $f['name'])),
                    'gallery' => array_values(array_filter(array_map(fn ($x) => $this->image((string) $x, $label . ' › ' . ($f['label'] ?? $f['name'])), (array) $v))),
                    'items'   => is_array($v) ? array_merge($v, ['category' => '', 'source' => ($v['source'] ?? '') === 'category' ? 'all' : ($v['source'] ?? 'all')]) : $v,
                    default   => $v,
                };
            });
        }

        $styleFields = SectionStyle::fields();
        $style = Blueprint::mapFields($styleFields, $form->normalize($styleFields, json_decode((string) ($section['style_json'] ?? ''), true) ?: []), function (string $type, mixed $v, array $f) use ($label) {
            return $type === 'image' ? $this->image((string) $v, $label . ' › Style › ' . ($f['label'] ?? $f['name'])) : $v;
        });

        $id = SectionRepository::create($targetPageId, (string) $section['type'], (string) $section['variant'], $content);
        SectionRepository::saveAll($id, $content, $style, (string) ($section['visibility'] ?? 'all'), (string) ($section['custom_css'] ?? ''));
        if (!(int) $section['is_enabled']) {
            SectionRepository::update($id, ['is_enabled' => 0]);
        }
        return $id;
    }

    /** @return array{id: int, slug: string, sections: int} the new page (not in the menu of a site that has the slug already taken: a free slug is used) */
    public function page(array $page): array
    {
        $targetId = (int) $this->target['id'];
        $slug = PageRepository::uniqueSlug($targetId, PageRepository::isHome($page) ? 'home-copy' : (string) $page['slug']);
        return DB::transaction(function () use ($page, $targetId, $slug) {
            $pageId = PageRepository::create($targetId, $this->text((string) $page['title'], 'Page title'), $slug, (bool) $page['in_menu'], (string) ($page['type'] ?? 'normal'));
            $count = 0;
            foreach (SectionRepository::forPage((int) $page['id']) as $s) {
                $count += $this->section($s, $pageId, (string) $page['title']) ? 1 : 0;
            }
            return ['id' => $pageId, 'slug' => $slug, 'sections' => $count];
        });
    }

    /** A text on its way to another client's site: own name / numbers / address → placeholders, the rest is listed. */
    private function text(string $value, string $where): string
    {
        if (!$this->guard || trim($value) === '') {
            return $value;
        }
        $clean = Blueprint::guardText($value, $this->guard);
        $this->textsChanged += $clean !== $value ? 1 : 0;
        foreach (Blueprint::guardLeftovers($clean, $this->guard) as $what) {
            $this->textWarnings[] = $where . ': ' . $what;
        }
        return $clean;
    }

    /** A button: its label like any text; a number or link of the source business is dropped (the target's own is used). */
    private function cta(mixed $v, string $where): mixed
    {
        if (!$this->guard || !is_array($v)) {
            return $v;
        }
        $v['label'] = $this->text((string) ($v['label'] ?? ''), $where);
        $value = (string) ($v['value'] ?? '');
        if ($value !== '' && Blueprint::guardText($value, $this->guard) !== $value) {
            $v['value'] = '';
            $this->textsChanged++;
        } elseif ($value !== '' && Blueprint::guardLeftovers($value, $this->guard)) {
            $this->textWarnings[] = $where . ': button goes to “' . mb_strimwidth($value, 0, 60, '…') . '”';
        }
        return $v;
    }

    /** A "media:N" of the source site → the target's reference, or '' when it may not travel. */
    private function image(string $value, string $where): string
    {
        $id = UrlRules::mediaId($value);
        if (!$id) {
            return $value; // empty, or not a library reference
        }
        if (isset($this->copied[$id])) {
            return $this->copied[$id] ? 'media:' . $this->copied[$id] : '';
        }
        $m = $this->media[$id] ?? null;
        if (!$m) {
            $this->copied[$id] = 0;
            return '';
        }
        $isStock = !empty($m['hash']) && isset($this->stock[$m['hash']]);
        if (!$this->sameClient() && !$isStock) {
            $this->copied[$id] = 0;
            $this->warnings[] = $where . ': “' . ($m['filename'] ?? 'photo') . '” left out';
            return '';
        }
        try {
            $this->copied[$id] = MediaRepository::copyToSite($m, (int) $this->target['id']);
            $this->photos++;
        } catch (Throwable $e) {
            $this->copied[$id] = 0;
            $this->warnings[] = $where . ': “' . ($m['filename'] ?? 'photo') . '” could not be copied (' . $e->getMessage() . ')';
            return '';
        }
        return 'media:' . $this->copied[$id];
    }
}
