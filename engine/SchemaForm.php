<?php
declare(strict_types=1);

namespace Engine;

/**
 * Turns a section schema into:
 *  - an admin form (Bootstrap 5 markup)             render()
 *  - clean, typed content_json from POST data        clean()
 *  - default content for a new section               defaults()
 *  - stored content completed with defaults          normalize()
 *
 * Errors are keyed by dotted path: "heading", "items.2.title", "primary_cta.value".
 */
final class SchemaForm
{
    private const TEXT_MAX = 255;
    private const TEXTAREA_MAX = 2000;
    private const RICHTEXT_MAX = 10000;
    private const CTA_LABEL_MAX = 60;

    /** @param string $assetBase base URL used to show thumbnails of local image paths */
    /** @var array<string,string> "media:ID" => thumbnail URL (set by pages that show image fields) */
    private array $mediaThumbs = [];
    /** @var array<string, string> */
    private array $documents = [];

    public function __construct(private readonly string $assetBase = '')
    {
    }

    /** @var array<string, array<int,string>> item type => [category id => name] */
    private array $itemCategories = [];
    /** @var array<string,int> item type => number of items */
    private array $itemCounts = [];

    /** Category choices and counts for "items" fields. */
    public function withItems(array $categoriesByType, array $counts): self
    {
        $this->itemCategories = $categoriesByType;
        $this->itemCounts = $counts;
        return $this;
    }

    /** Thumbnails for media library references in image/gallery fields. */
    /** PDF documents of the site for "document" fields: id => label (SiteDocuments::options). */
    public function withDocuments(array $options): self
    {
        $this->documents = $options;
        return $this;
    }

    /** A date value: "2026-10-01" as it is; "-3d" / "+7d" (blueprint sample dates) → that many days from today. */
    public static function date(string $value): string
    {
        return preg_match('/^([+-]\d{1,3})d$/', trim($value), $m) ? date('Y-m-d', (int) strtotime($m[1] . ' days')) : $value;
    }

    public function withMediaThumbs(array $thumbs): self
    {
        $this->mediaThumbs = $thumbs;
        return $this;
    }

    // -----------------------------------------------------------------
    // Defaults & normalisation
    // -----------------------------------------------------------------

    public function defaults(array $fields): array
    {
        return $this->normalize($fields, []);
    }

    /** Fill every schema field; values missing from $content fall back to defaults. */
    public function normalize(array $fields, array $content): array
    {
        $out = [];
        foreach ($fields as $f) {
            if ($f['type'] === 'heading') {
                continue; // form subheading, holds no data
            }
            $name = $f['name'];
            $out[$name] = array_key_exists($name, $content)
                ? $this->normalizeValue($f, $content[$name])
                : $this->defaultValue($f);
        }
        return $out;
    }

    private function defaultValue(array $f): mixed
    {
        $default = $f['default'] ?? null;
        return match ($f['type']) {
            'number'   => $default,
            'toggle'   => (bool) $default,
            'select'   => (string) ($default ?? array_key_first($f['options'])),
            'richtext' => Sanitizer::richtext((string) ($default ?? '')),
            'cta'      => $this->normalizeCta(is_array($default) ? $default : []),
            'repeater' => array_map(fn ($item) => $this->normalize($f['fields'], is_array($item) ? $item : []), $default ?? []),
            'gallery'  => [],
            'items'    => ItemPresenter::normalizeConfig([], is_array($default) ? $default : []),
            default    => (string) ($default ?? ''),
        };
    }

    private function normalizeValue(array $f, mixed $value): mixed
    {
        return match ($f['type']) {
            'number'   => is_int($value) || is_float($value) ? $value : null,
            'toggle'   => (bool) $value,
            'cta'      => $this->normalizeCta(is_array($value) ? $value : []),
            'gallery'  => array_values(array_filter(is_array($value) ? $value : [], fn ($v) => is_string($v) && $v !== '')),
            'items'    => ItemPresenter::normalizeConfig($value, is_array($f['default'] ?? null) ? $f['default'] : []),
            'repeater' => array_values(array_map(
                fn ($item) => $this->normalize($f['fields'], $item),
                array_filter(is_array($value) ? $value : [], 'is_array')
            )),
            default    => is_scalar($value) ? (string) $value : '',
        };
    }

    private function normalizeCta(array $cta): array
    {
        $type = (string) ($cta['type'] ?? 'link');
        return [
            'label' => (string) ($cta['label'] ?? ''),
            'type'  => isset(SectionRegistry::CTA_TYPES[$type]) ? $type : 'link',
            'value' => (string) ($cta['value'] ?? ''),
        ];
    }

    // -----------------------------------------------------------------
    // Validation / cleaning
    // -----------------------------------------------------------------

    /** @return array{0: array, 1: array<string,string>} [content, errors] */
    public function clean(array $fields, mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $content = [];
        $errors = [];
        foreach ($fields as $f) {
            if ($f['type'] !== 'heading') {
                $content[$f['name']] = $this->cleanField($f, $input[$f['name']] ?? null, $f['name'], $errors);
            }
        }
        return [$content, $errors];
    }

    private function cleanField(array $f, mixed $raw, string $path, array &$errors): mixed
    {
        $label = $f['label'];
        $required = !empty($f['required']);

        switch ($f['type']) {
            case 'text':
            case 'textarea':
                $isText = $f['type'] === 'text';
                $value = $this->plain(is_string($raw) ? $raw : '', !$isText);
                $max = (int) ($f['max'] ?? ($isText ? self::TEXT_MAX : self::TEXTAREA_MAX));
                if ($required && $value === '') {
                    $errors[$path] = "{$label} is required.";
                } elseif (mb_strlen($value) > $max) {
                    $errors[$path] = "{$label} must be at most {$max} characters.";
                }
                return $value;

            case 'richtext':
                $value = Sanitizer::richtext(is_string($raw) ? $raw : '');
                $text = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $max = (int) ($f['max'] ?? self::RICHTEXT_MAX);
                if ($required && $text === '') {
                    $errors[$path] = "{$label} is required.";
                } elseif (mb_strlen($text) > $max) {
                    $errors[$path] = "{$label} must be at most {$max} characters.";
                }
                return $text === '' ? '' : $value;

            case 'number':
                $raw = is_string($raw) ? trim($raw) : $raw;
                if ($raw === null || $raw === '') {
                    if ($required) {
                        $errors[$path] = "{$label} is required.";
                    }
                    return null;
                }
                if (!is_numeric($raw)) {
                    $errors[$path] = "{$label} must be a number.";
                    return null;
                }
                $value = str_contains((string) $raw, '.') ? (float) $raw : (int) $raw;
                if (isset($f['min']) && $value < $f['min']) {
                    $errors[$path] = "{$label} must be at least {$f['min']}.";
                } elseif (isset($f['max']) && $value > $f['max']) {
                    $errors[$path] = "{$label} must be at most {$f['max']}.";
                }
                return $value;

            case 'select':
                $value = is_string($raw) ? $raw : '';
                if ($value === '' && array_key_exists('', $f['options']) && !$required) {
                    return ''; // an explicit "none" option
                }
                if ($value === '') {
                    if ($required) {
                        $errors[$path] = "{$label} is required.";
                    }
                    return (string) ($f['default'] ?? '');
                }
                if (!array_key_exists($value, $f['options'])) {
                    $errors[$path] = "{$label} has an invalid value.";
                    return (string) ($f['default'] ?? array_key_first($f['options']));
                }
                return $value;

            case 'toggle':
                return in_array($raw, ['1', 'on', 'true', 1, true], true);

            case 'document': // the id of one of the site's PDF documents
                $value = is_string($raw) ? trim($raw) : '';
                if ($value !== '' && !preg_match('/^[a-f0-9]{16}$/', $value)) {
                    $errors[$path] = "{$label}: choose one of the site’s documents.";
                    return '';
                }
                if ($required && $value === '') {
                    $errors[$path] = "{$label} is required.";
                }
                return $value;

            case 'color':
                $value = is_string($raw) ? trim($raw) : '';
                if ($value === '') {
                    if ($required) {
                        $errors[$path] = "{$label} is required.";
                    }
                    return '';
                }
                $hex = ColorEngine::normalize($value);
                if ($hex === null) {
                    $errors[$path] = "{$label}: use a colour like #2563eb.";
                    return '';
                }
                return $hex;

            case 'date':
                $value = is_string($raw) ? trim($raw) : '';
                if ($value === '') {
                    if ($required) {
                        $errors[$path] = "{$label} is required.";
                    }
                    return '';
                }
                if (preg_match('/^[+-]\d{1,3}d$/', $value)) {
                    return $value; // relative (blueprints): days from the day it is used — see self::date()
                }
                if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    $errors[$path] = "{$label}: use a date like 2026-10-01.";
                    return '';
                }
                return $value;

            case 'image':
                $value = $this->plain(is_string($raw) ? $raw : '', false);
                if ($required && $value === '') {
                    $errors[$path] = "{$label} is required.";
                } elseif ($value !== '' && (mb_strlen($value) > 500 || !UrlRules::isImage($value))) {
                    $errors[$path] = "{$label}: choose from the media library, or use an https:// image URL.";
                }
                return $value;

            case 'gallery':
                $items = array_values(array_filter(
                    array_map(fn ($v) => is_string($v) ? trim($v) : '', is_array($raw) ? $raw : []),
                    fn ($v) => $v !== ''
                ));
                $max = (int) ($f['max_items'] ?? 30);
                foreach ($items as $v) {
                    if (mb_strlen($v) > 500 || !UrlRules::isImage($v)) {
                        $errors[$path] = "{$label}: one of the images is not valid.";
                        $items = array_values(array_filter($items, fn ($x) => UrlRules::isImage($x)));
                        break;
                    }
                }
                if ($required && !$items) {
                    $errors[$path] = "{$label}: add at least one image.";
                } elseif (count($items) > $max) {
                    $errors[$path] = "{$label} can have at most {$max} images.";
                    $items = array_slice($items, 0, $max);
                }
                return $items;

            case 'html':
                $raw = is_string($raw) ? trim($raw) : '';
                $max = (int) ($f['max'] ?? 20000);
                if (strlen($raw) > $max) {
                    $errors[$path] = "{$label} is too long (max " . number_format($max) . ' characters).';
                    return '';
                }
                $value = $raw === '' ? '' : Sanitizer::customHtml($raw);
                if ($required && $value === '') {
                    $errors[$path] = "{$label} is required.";
                }
                return $value;

            case 'items':
                $raw = is_array($raw) ? $raw : [];
                $value = ItemPresenter::normalizeConfig($raw);
                if (isset($raw['limit']) && $raw['limit'] !== '' && (!is_numeric($raw['limit']) || (int) $raw['limit'] < 0 || (int) $raw['limit'] > ItemPresenter::MAX_LIMIT)) {
                    $errors["{$path}.limit"] = "{$label}: show between 0 (all) and " . ItemPresenter::MAX_LIMIT . ' items.';
                }
                if ($value['source'] === 'category' && $value['category'] === '') {
                    $errors["{$path}.category"] = "{$label}: choose a category.";
                }
                return $value;

            case 'cta':
                return $this->cleanCta($f, is_array($raw) ? $raw : [], $path, $errors);

            case 'repeater':
                $items = array_values(array_filter(is_array($raw) ? $raw : [], 'is_array'));
                $min = (int) ($f['min_items'] ?? 0);
                $max = (int) ($f['max_items'] ?? 50);
                if (count($items) < $min) {
                    $errors[$path] = "{$label} needs at least {$min} item(s).";
                } elseif (count($items) > $max) {
                    $errors[$path] = "{$label} can have at most {$max} item(s).";
                    $items = array_slice($items, 0, $max);
                }
                $out = [];
                foreach ($items as $i => $item) {
                    $clean = [];
                    foreach ($f['fields'] as $sub) {
                        $clean[$sub['name']] = $this->cleanField($sub, $item[$sub['name']] ?? null, "{$path}.{$i}.{$sub['name']}", $errors);
                    }
                    $out[] = $clean;
                }
                return $out;
        }
        return null;
    }

    private function cleanCta(array $f, array $raw, string $path, array &$errors): array
    {
        $label = $this->plain(is_string($raw['label'] ?? null) ? $raw['label'] : '', false);
        $type = is_string($raw['type'] ?? null) && isset(SectionRegistry::CTA_TYPES[$raw['type']]) ? $raw['type'] : 'link';
        $value = $this->plain(is_string($raw['value'] ?? null) ? $raw['value'] : '', false);

        if (!empty($f['required']) && $label === '') {
            $errors["{$path}.label"] = "{$f['label']}: button text is required.";
        } elseif (mb_strlen($label) > self::CTA_LABEL_MAX) {
            $errors["{$path}.label"] = "{$f['label']}: button text must be at most " . self::CTA_LABEL_MAX . ' characters.';
        }

        if ($label !== '' || $value !== '') {
            $problem = match ($type) {
                'link'     => $value === '' || !UrlRules::isLink($value) ? 'enter a link like https://…, /page, #section or mailto:…' : null,
                'scroll'   => !preg_match('/^#?[A-Za-z][A-Za-z0-9_-]*$/', $value) ? 'enter a section id like contact' : null,
                'whatsapp',
                'call'     => $value !== '' && !preg_match('/^\+?[0-9][0-9\s\-()]{6,19}$/', $value) ? 'enter a valid phone number (or leave empty to use Business info)' : null,
            };
            if ($problem !== null) {
                $errors["{$path}.value"] = "{$f['label']}: {$problem}.";
            }
        }
        if ($type === 'scroll') {
            $value = ltrim($value, '#');
        }
        return ['label' => $label, 'type' => $type, 'value' => $value];
    }

    /** Strip control characters; single-line values also lose line breaks. */
    private function plain(string $value, bool $multiline): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace($multiline ? '/[^\P{C}\n\t]/u' : '/\p{C}/u', '', $value) ?? '';
        return trim($value);
    }

    // -----------------------------------------------------------------
    // Form rendering
    // -----------------------------------------------------------------

    /**
     * @param string $variant current variant — fields limited to other variants are marked
     */
    public function render(array $fields, array $content, array $errors = [], string $variant = '', string $prefix = 'content'): string
    {
        $content = $this->normalize($fields, $content);
        $html = '';
        foreach ($fields as $f) {
            if ($f['type'] === 'heading') {
                $html .= '<h4 class="wf-form-heading">' . self::h($f['label'])
                    . (!empty($f['help']) ? ' <span class="fw-normal text-secondary">— ' . self::h($f['help']) . '</span>' : '') . '</h4>';
                continue;
            }
            $html .= $this->renderField($f, $content[$f['name']], "{$prefix}[{$f['name']}]", $f['name'], $errors, $variant);
        }
        return $html;
    }

    private function renderField(array $f, mixed $value, string $name, string $path, array $errors, string $variant): string
    {
        $id = 'f-' . trim(preg_replace('/[^a-z0-9_]+/i', '-', $name) ?? '', '-');
        $error = $errors[$path] ?? null;
        $invalid = $error !== null ? ' is-invalid' : '';
        $label = self::h($f['label']) . (!empty($f['required']) ? ' <span class="text-danger">*</span>' : '');

        $hint = '';
        if (!empty($f['variants'])) {
            $active = $variant === '' || in_array($variant, $f['variants'], true);
            $hint = ' <span class="badge ' . ($active ? 'text-bg-light' : 'text-bg-warning') . '" data-variant-hint="' . self::h(implode(' ', $f['variants'])) . '" title="Saved for all variants, shown only in these">'
                . 'only ' . self::h(implode(', ', $f['variants'])) . '</span>';
        }

        $attrs = ' id="' . $id . '" name="' . self::h($name) . '"'
            . (isset($f['placeholder']) ? ' placeholder="' . self::h($f['placeholder']) . '"' : '');

        $control = match ($f['type']) {
            'text'     => '<input type="text" class="form-control' . $invalid . '"' . $attrs . ' value="' . self::h($value) . '" maxlength="' . (int) ($f['max'] ?? self::TEXT_MAX) . '">',
            'textarea' => '<textarea class="form-control' . $invalid . '"' . $attrs . ' rows="' . (int) ($f['rows'] ?? 3) . '" maxlength="' . (int) ($f['max'] ?? self::TEXTAREA_MAX) . '">' . self::h($value) . '</textarea>',
            'richtext' => $this->richtextControl($id, $name, (string) $value, $invalid),
            'number'   => '<input type="number" step="any" class="form-control' . $invalid . '"' . $attrs . ' value="' . self::h($value) . '"'
                . (isset($f['min']) ? ' min="' . self::h($f['min']) . '"' : '') . (isset($f['max']) ? ' max="' . self::h($f['max']) . '"' : '') . '>',
            'select'   => '<select class="form-select' . $invalid . '"' . $attrs . '>' . $this->options($f['options'], (string) $value) . '</select>',
            'toggle'   => '<input type="hidden" name="' . self::h($name) . '" value="0">'
                . '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="' . $id . '" name="' . self::h($name) . '" value="1"' . ($value ? ' checked' : '') . '>'
                . '<label class="form-check-label" for="' . $id . '">' . $label . $hint . '</label></div>',
            'image'    => $this->imageControl($attrs, (string) $value, $invalid),
            'gallery'  => $this->galleryControl($id, $name, (array) $value, $invalid),
            'color'    => '<div class="input-group">'
                . '<input type="color" class="form-control form-control-color" value="' . self::h($value !== '' ? $value : ($f['placeholder'] ?? '#000000')) . '" data-color-picker aria-label="' . self::h($f['label']) . ' picker">'
                . '<input type="text" class="form-control font-monospace' . $invalid . '"' . $attrs . ' value="' . self::h($value) . '" maxlength="7" data-color-text'
                . (isset($f['placeholder']) ? '' : ' placeholder="Theme default"') . '>'
                . '<button class="btn btn-outline-secondary" type="button" data-color-clear title="Use theme default"><i class="bi bi-x-lg"></i></button>'
                . '</div>',
            'date'     => '<input type="date" class="form-control' . $invalid . '"' . $attrs . ' value="' . self::h($value) . '">',
            'document' => '<select class="form-select' . $invalid . '"' . $attrs . '>' . $this->options(['' => '— none —'] + $this->documents + ($value !== '' && !isset($this->documents[$value]) ? [(string) $value => '(deleted document)'] : []), (string) $value) . '</select>'
                . '<div class="form-text">PDF files are added on the site’s <strong>Documents</strong> tab.</div>',
            'cta'      => $this->ctaControl($id, $name, $path, $value, $errors),
            'items'    => $this->itemsControl($f, $id, $name, $path, $value, $errors),
            'html'     => '<textarea class="form-control font-monospace small' . $invalid . '"' . $attrs . ' rows="' . (int) ($f['rows'] ?? 12) . '" spellcheck="false">' . self::h($value) . '</textarea>'
                . '<div class="form-text">Cleaned on save: no scripts or forms; iframes only from YouTube and Google Maps.</div>',
            'repeater' => $this->repeaterControl($f, $value, $name, $path, $errors, $variant),
            default    => '',
        };

        $showIf = !empty($f['show_if']) && is_array($f['show_if'])
            ? ' data-show-if="' . self::h(json_encode($f['show_if'])) . '" data-show-prefix="' . self::h(preg_replace('/\[[^\[\]]*\]$/', '', $name)) . '"' : '';
        $html = '<div class="mb-3 wf-field wf-field-' . $f['type'] . '" data-field="' . self::h($path) . '"' . $showIf . '>';
        if ($f['type'] !== 'toggle') {
            $html .= '<label class="form-label fw-semibold small" for="' . $id . '">' . $label . $hint . '</label>';
        }
        $html .= $control;
        if ($error !== null) {
            $html .= '<div class="invalid-feedback d-block">' . self::h($error) . '</div>';
        }
        if (!empty($f['help'])) {
            $html .= '<div class="form-text">' . self::h($f['help']) . '</div>';
        }
        return $html . '</div>';
    }

    private function richtextControl(string $id, string $name, string $value, string $invalid): string
    {
        $buttons = [
            ['bold', 'bi-type-bold', 'Bold'],
            ['italic', 'bi-type-italic', 'Italic'],
            ['underline', 'bi-type-underline', 'Underline'],
            ['formatBlock:h3', 'bi-type-h3', 'Heading'],
            ['formatBlock:p', 'bi-paragraph', 'Paragraph'],
            ['insertUnorderedList', 'bi-list-ul', 'Bullet list'],
            ['insertOrderedList', 'bi-list-ol', 'Numbered list'],
            ['createLink', 'bi-link-45deg', 'Link'],
            ['removeFormat', 'bi-eraser', 'Clear formatting'],
        ];
        $toolbar = '';
        foreach ($buttons as [$cmd, $icon, $title]) {
            $toolbar .= '<button type="button" class="btn btn-sm btn-light" data-rte-cmd="' . $cmd . '" title="' . $title . '" aria-label="' . $title . '"><i class="bi ' . $icon . '"></i></button>';
        }
        $clean = Sanitizer::richtext($value);
        return '<div class="wf-rte" data-rte>'
            . '<div class="wf-rte-toolbar btn-group flex-wrap mb-1" role="toolbar">' . $toolbar . '</div>'
            . '<div class="form-control wf-rte-area' . $invalid . '" contenteditable="true" role="textbox" aria-multiline="true" aria-labelledby="' . $id . '">' . $clean . '</div>'
            . '<textarea class="d-none" id="' . $id . '" name="' . self::h($name) . '" data-rte-input>' . self::h($clean) . '</textarea>'
            . '</div>';
    }

    /** Admin thumbnail URL for an image value ('' if none). */
    private function thumb(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (UrlRules::isMediaRef($value)) {
            return $this->mediaThumbs[$value] ?? '';
        }
        return UrlRules::isHttpUrl($value) ? $value : rtrim($this->assetBase, '/') . '/' . $value;
    }

    private function imageControl(string $attrs, string $value, string $invalid): string
    {
        $src = $this->thumb($value);
        return '<div class="d-flex gap-2 align-items-start" data-image-field>'
            . '<img class="wf-thumb' . ($src === '' ? ' d-none' : '') . '" src="' . self::h($src) . '" alt="" data-image-preview data-asset-base="' . self::h(rtrim($this->assetBase, '/')) . '">'
            . '<input type="text" class="form-control' . $invalid . '"' . $attrs . ' value="' . self::h($value) . '" data-image-input placeholder="Choose from library, or paste https://…">'
            . '<button type="button" class="btn btn-outline-primary text-nowrap" data-media-pick title="Choose from media library"><i class="bi bi-images"></i> Choose</button>'
            . '</div>';
    }

    private function galleryControl(string $id, string $name, array $items, string $invalid): string
    {
        $html = '<div class="wf-gallery' . ($invalid !== '' ? ' is-invalid' : '') . '" id="' . $id . '" data-gallery data-name="' . self::h($name) . '[]">'
            . '<div class="wf-gallery-items" data-gallery-items>';
        foreach ($items as $value) {
            $html .= '<div class="wf-gallery-item" data-gallery-item>'
                . '<img src="' . self::h($this->thumb($value)) . '" alt="">'
                . '<input type="hidden" name="' . self::h($name) . '[]" value="' . self::h($value) . '">'
                . '<button type="button" class="wf-gallery-remove" data-gallery-remove title="Remove"><i class="bi bi-x-lg"></i></button>'
                . '</div>';
        }
        return $html . '</div><button type="button" class="btn btn-sm btn-outline-primary mt-2" data-media-pick data-multiple><i class="bi bi-plus-lg"></i> Add images</button>'
            . '<div class="form-text">Drag to reorder.</div></div>';
    }

    private function ctaControl(string $id, string $name, string $path, array $cta, array $errors): string
    {
        $labelErr = $errors["{$path}.label"] ?? null;
        $valueErr = $errors["{$path}.value"] ?? null;
        return '<div class="row g-2">'
            . '<div class="col-sm-5"><input type="text" class="form-control form-control-sm' . ($labelErr ? ' is-invalid' : '') . '" id="' . $id . '" name="' . self::h($name) . '[label]" value="' . self::h($cta['label']) . '" placeholder="Button text (empty = hidden)" maxlength="' . self::CTA_LABEL_MAX . '">'
            . ($labelErr ? '<div class="invalid-feedback">' . self::h($labelErr) . '</div>' : '') . '</div>'
            . '<div class="col-sm-3"><select class="form-select form-select-sm" name="' . self::h($name) . '[type]" aria-label="Action">' . $this->options(SectionRegistry::CTA_TYPES, $cta['type']) . '</select></div>'
            . '<div class="col-sm-4"><input type="text" class="form-control form-control-sm' . ($valueErr ? ' is-invalid' : '') . '" name="' . self::h($name) . '[value]" value="' . self::h($cta['value']) . '" placeholder="Number / URL / section id" aria-label="Value">'
            . ($valueErr ? '<div class="invalid-feedback">' . self::h($valueErr) . '</div>' : '') . '</div>'
            . '</div><div class="form-text">WhatsApp / Call: empty uses the Business info number. Scroll: section id, e.g. <code>contact</code>.</div>';
    }

    /** Source / category / how many / sort for a list of items from the Content tab. */
    private function itemsControl(array $f, string $id, string $name, string $path, array $v, array $errors): string
    {
        $type = (string) $f['item_type'];
        $categories = $this->itemCategories[$type] ?? [];
        $count = $this->itemCounts[$type] ?? null;
        $catErr = $errors["{$path}.category"] ?? null;
        $limitErr = $errors["{$path}.limit"] ?? null;
        $n = self::h($name);
        $plural = ItemTypes::instance()->get($type)['plural'] ?? $type;
        $note = $count === null ? '' : ($count === 0
            ? '<span class="text-warning-emphasis">No ' . self::h(mb_strtolower($plural)) . ' yet</span> — add them in the <strong>Content</strong> tab.'
            : self::h($count . ' ' . mb_strtolower($plural)) . ' in the <strong>Content</strong> tab. Hidden items are never shown.');
        return '<div class="row g-2" id="' . $id . '" data-items-field>'
            . '<div class="col-sm-4"><select class="form-select form-select-sm" name="' . $n . '[source]" aria-label="Which items" data-items-source>' . $this->options(ItemPresenter::SOURCES, $v['source']) . '</select></div>'
            . '<div class="col-sm-4' . ($v['source'] === 'category' ? '' : ' d-none') . '" data-items-category><select class="form-select form-select-sm' . ($catErr ? ' is-invalid' : '') . '" name="' . $n . '[category]" aria-label="Category">'
            . '<option value="">— Category —</option>' . $this->options($categories, $v['category']) . '</select>'
            . ($catErr ? '<div class="invalid-feedback">' . self::h($catErr) . '</div>' : '') . '</div>'
            . '<div class="col-sm-2"><input type="number" min="0" max="' . ItemPresenter::MAX_LIMIT . '" class="form-control form-control-sm' . ($limitErr ? ' is-invalid' : '') . '" name="' . $n . '[limit]" value="' . (int) $v['limit'] . '" title="How many (0 = all)" aria-label="How many (0 = all)">'
            . ($limitErr ? '<div class="invalid-feedback">' . self::h($limitErr) . '</div>' : '') . '</div>'
            . '<div class="col-sm-4 col-md"><select class="form-select form-select-sm" name="' . $n . '[sort]" aria-label="Sort">' . $this->options(ItemPresenter::SORTS, $v['sort']) . '</select></div>'
            . '</div><div class="form-text">How many: 0 = all. ' . $note . '</div>';
    }

    private function repeaterControl(array $f, array $items, string $name, string $path, array $errors, string $variant): string
    {
        $html = '<div class="wf-repeater" data-repeater data-max="' . (int) ($f['max_items'] ?? 50) . '">'
            . '<div class="d-flex flex-column gap-2" data-repeater-items>';
        foreach ($items as $i => $item) {
            $html .= $this->repeaterItem($f, $item, "{$name}[{$i}]", "{$path}.{$i}", $errors, $variant);
        }
        $html .= '</div>'
            . '<template data-repeater-template>'
            . $this->repeaterItem($f, $this->normalize($f['fields'], []), "{$name}[__INDEX__]", "{$path}.__INDEX__", [], $variant)
            . '</template>'
            . '<button type="button" class="btn btn-sm btn-outline-primary mt-2" data-repeater-add><i class="bi bi-plus-lg"></i> Add ' . self::h($f['item_label'] ?? 'item') . '</button>'
            . '</div>';
        return $html;
    }

    private function repeaterItem(array $f, array $item, string $name, string $path, array $errors, string $variant): string
    {
        $title = '';
        foreach ($f['fields'] as $sub) {
            if ($sub['type'] === 'text' && is_string($item[$sub['name']] ?? null) && $item[$sub['name']] !== '') {
                $title = $item[$sub['name']];
                break;
            }
        }
        $body = '';
        foreach ($f['fields'] as $sub) {
            $body .= $this->renderField($sub, $item[$sub['name']], "{$name}[{$sub['name']}]", "{$path}.{$sub['name']}", $errors, $variant);
        }
        return '<div class="card wf-repeater-item" data-repeater-item>'
            . '<div class="card-header py-1 px-2 d-flex align-items-center gap-1 small">'
            . '<span class="text-truncate fw-semibold me-auto" data-item-title>' . self::h($title !== '' ? $title : ($f['item_label'] ?? 'Item')) . '</span>'
            . '<button type="button" class="btn btn-sm btn-link px-1" data-repeater-up title="Move up"><i class="bi bi-arrow-up"></i></button>'
            . '<button type="button" class="btn btn-sm btn-link px-1" data-repeater-down title="Move down"><i class="bi bi-arrow-down"></i></button>'
            . '<button type="button" class="btn btn-sm btn-link px-1 text-danger" data-repeater-remove title="Remove"><i class="bi bi-x-lg"></i></button>'
            . '</div><div class="card-body p-2">' . $body . '</div></div>';
    }

    private function options(array $options, string $selected): string
    {
        $html = '';
        foreach ($options as $value => $label) {
            $value = (string) $value;
            $html .= '<option value="' . self::h($value) . '"' . ($value === $selected ? ' selected' : '') . '>' . self::h($label) . '</option>';
        }
        return $html;
    }

    private static function h(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
