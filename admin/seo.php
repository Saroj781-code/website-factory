<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\ExportUrls;
use Engine\OgImage;
use Engine\SchemaForm;
use Engine\Seo;

// SEO tab: site settings (title patterns, description, share image, tracking, verification,
// custom code), SEO of every page, and redirects of old addresses.
// POST: save_site | save_page | add_redirect | delete_redirect | refresh_og

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
$self = admin_url('seo.php', ['site' => $siteId]);
$errors = [];

if (is_post()) {
    csrf_verify();
    switch (input('action')) {
        case 'save_site':
            [$seo, $errors] = Seo::clean($_POST['seo'] ?? []);
            if ($errors) {
                break; // re-render with the posted values
            }
            SeoRepository::save($siteId, $seo);
            $site = SiteRepository::find($siteId);
            SeoRepository::ogImages($site, ExportRepository::data($site));
            flash('success', 'SEO settings saved. Share image updated.');
            redirect($self);

        case 'refresh_og':
            SeoRepository::ogImages($site, ExportRepository::data($site));
            flash('success', 'Share images updated.');
            redirect($self);

        case 'save_page':
            $page = PageRepository::find(input_int('id'));
            if (!$page || (int) $page['site_id'] !== $siteId) {
                abort(404, 'Page not found.');
            }
            SeoRepository::savePage((int) $page['id'], Seo::cleanEntry((array) ($_POST['page'] ?? [])));
            flash('success', "SEO of “{$page['title']}” saved.");
            redirect($self . '#page-' . $page['id']);

        case 'add_redirect':
            if ($message = RedirectRepository::addManual($siteId, input('from'), input('to'))) {
                flash('danger', $message);
            } else {
                flash('success', 'Redirect added — it is written into the next export.');
            }
            redirect($self . '#redirects');

        case 'delete_redirect':
            RedirectRepository::delete($siteId, input_int('id'));
            flash('success', 'Redirect removed.');
            redirect($self . '#redirects');

        default:
            abort(400, 'Unknown action.');
    }
}

$seo = $errors ? array_merge(SeoRepository::settings($site), array_map(fn ($v) => is_string($v) ? trim($v) : $v, (array) ($_POST['seo'] ?? []))) : SeoRepository::settings($site);
$info = SiteRepository::info($siteId);
$pages = PageRepository::forSite($siteId);
$items = ItemRepository::forSite($siteId);
$detail = Engine\Renderer::create(new ExportUrls(), 'export')->detailTypes($site);
$redirects = RedirectRepository::resolve(RedirectRepository::forSite($siteId), $pages, $items, $detail);
$publish = ExportRepository::settings($site);
$siteUrl = Seo::siteUrl($site);
$shownUrl = $siteUrl ?: 'https://your-domain/';
$vars = ['site' => $site['name'], 'city' => trim((string) ($info['city'] ?? '')) ?: (string) ($info['client_city'] ?? ''), 'tagline' => trim((string) ($info['tagline'] ?? ''))];
$og = new OgImage(APP_ROOT);
$ogFile = $og->find($siteId, 'site');
$ogFonts = $og->fonts('default') !== null || glob(APP_ROOT . '/assets/og-fonts/*.ttf');
$form = new SchemaForm();
$field = fn (string $name) => ' id="seo-' . $name . '" name="seo[' . $name . ']" value="' . e((string) $seo[$name]) . '"';
$invalid = fn (string $name) => isset($errors[$name]) ? ' is-invalid' : '';
$err = fn (string $name) => isset($errors[$name]) ? '<div class="invalid-feedback d-block">' . e($errors[$name]) . '</div>' : '';

$pageTitle = 'SEO';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
$siteTab = 'seo';
require __DIR__ . '/partials/site_tabs.php';
?>
<?php if ($errors): ?><div class="alert alert-danger">Please fix the highlighted fields.</div><?php endif; ?>
<?php if ($siteUrl === ''): ?>
    <div class="alert alert-warning small"><i class="bi bi-exclamation-triangle"></i> No domain yet — canonical links, share images, structured data URLs and sitemap.xml need it.
        Set it in <a href="<?= e(admin_url('publish.php', ['site' => $siteId])) ?>">Publish settings</a>.</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-xl-7">
        <form method="post" action="<?= e($self) ?>" novalidate data-unsaved>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_site">

            <div class="card shadow-sm mb-3">
                <div class="card-header bg-body fw-semibold"><i class="bi bi-search"></i> Search engines</div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold small" for="seo-title_pattern">Title pattern</label>
                        <input class="form-control<?= $invalid('title_pattern') ?>"<?= $field('title_pattern') ?> maxlength="120" placeholder="{page} | {site}">
                        <div class="form-text">Placeholders: <code>{page}</code> <code>{site}</code> <code>{city}</code> <code>{tagline}</code>. Example:
                            <strong data-pattern-preview="seo-title_pattern" data-vars="<?= e(json_encode($vars + ['page' => 'About us'], JSON_UNESCAPED_UNICODE)) ?>"></strong></div>
                        <?= $err('title_pattern') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small" for="seo-home_title">Home page title</label>
                        <input class="form-control<?= $invalid('home_title') ?>"<?= $field('home_title') ?> maxlength="120" placeholder="{site} — {tagline}">
                        <div class="form-text">Example: <strong data-pattern-preview="seo-home_title" data-vars="<?= e(json_encode($vars + ['page' => 'Home'], JSON_UNESCAPED_UNICODE)) ?>"></strong></div>
                        <?= $err('home_title') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small" for="seo-description">Default description</label>
                        <textarea class="form-control" id="seo-description" name="seo[description]" rows="3" maxlength="300" placeholder="<?= e($vars['tagline']) ?>"><?= e($seo['description']) ?></textarea>
                        <div class="form-text">Used by pages without their own description. Empty: the tagline.</div>
                    </div>
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label class="form-label fw-semibold small" for="seo-price_range">Price range</label>
                            <input class="form-control"<?= $field('price_range') ?> maxlength="40" placeholder="₹₹ or ₹200–₹800">
                        </div>
                        <?php if ($site['business_type'] === 'restaurant'): ?>
                        <div class="col-sm-6">
                            <label class="form-label fw-semibold small" for="seo-cuisine">Cuisine</label>
                            <input class="form-control"<?= $field('cuisine') ?> maxlength="120" placeholder="North Indian, Chinese">
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="form-text">Business details for Google (structured data) come from Business info: type <strong><?= e(Engine\JsonLd::TYPES[$site['business_type']] ?? 'LocalBusiness') ?></strong>, address, phone, hours, social links, branches.</div>
                </div>
            </div>

            <div class="card shadow-sm mb-3">
                <div class="card-header bg-body fw-semibold"><i class="bi bi-share"></i> Share image (WhatsApp, Facebook)</div>
                <div class="card-body">
                    <div class="row g-3 align-items-start">
                        <div class="col-md-6">
                            <?php if ($ogFile): ?>
                                <img class="wf-og-preview" src="<?= e(url($ogFile) . '?v=' . filemtime(APP_ROOT . '/' . $ogFile)) ?>" alt="Current share image">
                            <?php else: ?>
                                <div class="wf-og-preview d-flex align-items-center justify-content-center text-secondary small p-3">Made on save / export</div>
                            <?php endif; ?>
                            <div class="form-text">1200×630. Pages and detail pages with their own photo use that instead.</div>
                        </div>
                        <div class="col-md-6">
                            <?= $form->render([
                                ['name' => 'og_image', 'type' => 'image', 'label' => 'Own share image', 'help' => 'Empty: made automatically from the home page photo, logo and brand colour.'],
                                ['name' => 'og_text', 'type' => 'toggle', 'label' => 'Business name on the automatic image'],
                            ], ['og_image' => $seo['og_image'], 'og_text' => (bool) $seo['og_text']], array_filter(['og_image' => $errors['og_image'] ?? null]), '', 'seo') ?>
                            <?php if (!$ogFonts): ?>
                                <div class="form-text text-warning-emphasis"><i class="bi bi-info-circle"></i> No font for image text yet (assets/og-fonts/) — the automatic image shows photo + logo only.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card shadow-sm mb-3">
                <div class="card-header bg-body fw-semibold"><i class="bi bi-graph-up"></i> Tracking &amp; verification <span class="fw-normal small text-secondary">— only in the exported site, never in the preview</span></div>
                <div class="card-body">
                    <div class="row g-3">
                        <?php foreach ([
                            'ga4' => ['Google Analytics 4', 'G-XXXXXXXXXX'], 'gtm' => ['Google Tag Manager', 'GTM-XXXXXXX'], 'pixel' => ['Meta Pixel ID', '123456789012345'],
                            'google_verify' => ['Google Search Console verification', 'content value, or paste the whole meta tag'], 'bing_verify' => ['Bing verification', 'content value, or paste the whole meta tag'],
                        ] as $name => [$label, $ph]): ?>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold small" for="seo-<?= $name ?>"><?= e($label) ?></label>
                                <input class="form-control font-monospace<?= $invalid($name) ?>"<?= $field($name) ?> placeholder="<?= e($ph) ?>" autocomplete="off" spellcheck="false">
                                <?= $err($name) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-text mb-3">No cookie banner is added. With Tag Manager, set Analytics up inside GTM instead of filling both.</div>
                    <?= $form->render([
                        ['name' => 'delay_tracking', 'type' => 'toggle', 'label' => 'Delay tracking scripts',
                         'help' => 'Analytics / Tag Manager / Pixel load on the visitor’s first tap, scroll or key press, or 3 seconds after the page has loaded. Keeps the site fast; every visit is still counted.'],
                    ], ['delay_tracking' => (bool) $seo['delay_tracking']], [], '', 'seo') ?>
                    <?php foreach (['head_code' => 'Custom code in &lt;head&gt;', 'body_code' => 'Custom code before &lt;/body&gt;'] as $name => $label): ?>
                        <div class="mb-3">
                            <label class="form-label fw-semibold small" for="seo-<?= $name ?>"><?= $label ?></label>
                            <textarea class="form-control font-monospace small<?= $invalid($name) ?>" id="seo-<?= $name ?>" name="seo[<?= $name ?>]" rows="4" spellcheck="false" placeholder="&lt;script&gt;…&lt;/script&gt;"><?= e($seo[$name]) ?></textarea>
                            <?= $err($name) ?>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-text">Pasted as-is into every exported page — only use code from services you trust.</div>
                </div>
            </div>

            <div class="d-flex gap-2 mb-4 wf-sticky-actions">
                <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> Save SEO settings</button>
            </div>
        </form>
    </div>

    <div class="col-xl-5">
        <div class="card shadow-sm mb-3">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-files"></i> Pages</div>
            <div class="list-group list-group-flush">
                <?php foreach ($pages as $p):
                    $entry = Seo::entry($p['seo_json'] ?? null);
                    $isHome = $p['slug'] === 'home';
                    $seoName = 'page';
                    $seoValues = $entry;
                    $seoImage = true;
                    $seoTitle = Seo::title($isHome ? $seo['home_title'] : $seo['title_pattern'], $vars + ['page' => $p['title']]);
                    $seoDescription = Seo::excerpt($seo['description'] ?: $vars['tagline']);
                    $seoUrl = $shownUrl . ExportUrls::pageDir($p);
                    $state = $entry['noindex'] ? '<span class="badge text-bg-secondary">noindex</span>' : (($entry['title'] || $entry['description']) ? '<span class="badge text-bg-success">custom</span>' : '<span class="badge text-bg-light border">default</span>');
                ?>
                    <details class="list-group-item" id="page-<?= (int) $p['id'] ?>"<?= query_int('page') === (int) $p['id'] ? ' open' : '' ?>>
                        <summary class="d-flex align-items-center gap-2">
                            <span class="fw-semibold"><?= e($p['title']) ?></span>
                            <span class="small text-secondary font-monospace">/<?= e($isHome ? '' : $p['slug'] . '/') ?></span>
                            <span class="ms-auto"><?= $state ?></span>
                        </summary>
                        <form method="post" action="<?= e($self) ?>" class="pt-3" novalidate>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="save_page">
                            <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                            <?php require __DIR__ . '/partials/seo_fields.php'; ?>
                            <button class="btn btn-sm btn-outline-primary mt-3" type="submit"><i class="bi bi-check-lg"></i> Save page SEO</button>
                        </form>
                    </details>
                <?php endforeach; ?>
            </div>
            <div class="card-footer bg-body small text-secondary">Detail pages (menu, products …) have their SEO in the Content tab, on each item.</div>
        </div>

        <div class="card shadow-sm mb-3" id="redirects">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-signpost-split"></i> Redirects</div>
            <div class="card-body">
                <p class="small text-secondary mb-2">When a page or item slug changes, its old address is kept here automatically. Each export writes a small page at the old address that forwards visitors (and Google) to the new one.</p>
                <form method="post" action="<?= e($self) ?>" class="row g-2 align-items-end">
                    <?= csrf_field() ?><input type="hidden" name="action" value="add_redirect">
                    <div class="col-sm-5"><label class="form-label small mb-1" for="r-from">Old address</label><input class="form-control form-control-sm font-monospace" id="r-from" name="from" placeholder="old-page/ or services.html" required></div>
                    <div class="col-sm-5"><label class="form-label small mb-1" for="r-to">New address</label><input class="form-control form-control-sm font-monospace" id="r-to" name="to" placeholder="contact/ , / or https://…" required></div>
                    <div class="col-sm-2"><button class="btn btn-sm btn-outline-primary w-100" type="submit">Add</button></div>
                </form>
            </div>
            <?php if ($redirects): ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead class="table-light"><tr><th>Old</th><th>Now goes to</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($redirects as $r): ?>
                            <tr>
                                <td class="font-monospace">/<?= e($r['from']) ?> <span class="badge text-bg-light border"><?= e($r['kind']) ?></span></td>
                                <td class="font-monospace">
                                    <?php if ($r['to'] === null): ?><span class="text-secondary">— skipped (target gone or same address)</span>
                                    <?php else: ?><?= e(preg_match('#^https?://#', $r['to']) ? $r['to'] : '/' . $r['to']) ?><?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <form method="post" action="<?= e($self) ?>" class="d-inline" data-confirm="Remove the redirect from /<?= e($r['from']) ?>?" data-confirm-button="Remove">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="delete_redirect"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger" title="Remove"><i class="bi bi-trash"></i></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="card shadow-sm mb-3">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-file-earmark-code"></i> sitemap.xml &amp; robots.txt</div>
            <div class="card-body small">
                <p class="mb-2">Written into every export. The sitemap lists every page and detail page that is not <em>noindex</em>, with full addresses from the domain.</p>
                <?php if ($siteUrl === ''): ?>
                    <p class="text-warning-emphasis mb-0"><i class="bi bi-exclamation-triangle"></i> Without a domain only robots.txt is written (no sitemap).</p>
                <?php else: ?>
                    <p class="mb-0">Sitemap address for Search Console: <code><?= e($siteUrl) ?>sitemap.xml</code></p>
                <?php endif; ?>
                <?php if ($publish['base_path'] !== '/'): ?>
                    <p class="text-warning-emphasis mt-2 mb-0"><i class="bi bi-info-circle"></i> The site is in a subfolder (<?= e($publish['base_path']) ?>). Search engines read robots.txt only at the domain root — submit the sitemap in Search Console instead.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/partials/media_picker.php'; ?>
<script src="<?= e(asset('admin/seo.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
