<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Actions — GET: list | add | edit    POST: save | duplicate | archive | unarchive | delete

$self = admin_url('sites.php');
$action = query('action', 'list');
$errors = [];
$site = null;

/** Design presets for the New site form: ['System' => [id => name], 'My presets' => [custom-N => name]]. */
$designPresetOptions = function (): array {
    $options = ['System' => [], 'My presets' => []];
    foreach (Engine\ThemeCompiler::instance()->presets() as $id => $p) {
        $options['System'][$id] = $p['name'];
    }
    foreach (ThemePresetRepository::all() as $row) {
        $options['My presets']['custom-' . $row['id']] = $row['name'];
    }
    return $options;
};

if (is_post()) {
    csrf_verify();
    $id = input_int('id');
    $postAction = input('action');

    if ($postAction === 'save') {
        $existing = $id ? (SiteRepository::find($id) ?? abort(404, 'Site not found.')) : null;

        $data = [
            'client_id'     => input('client_id'),
            'name'          => input('name'),
            'business_type' => input('business_type'),
            'website_type'  => input('website_type'),
            'package'       => input('package'),
            'slug'          => input('slug'),
        ];
        // A new site can start from a blueprint: type, region, pages, sample content and design come from it.
        $blueprintKey = $existing ? '' : input('blueprint');
        $blueprint = $blueprintKey !== '' ? BlueprintRepository::find($blueprintKey) : null;
        if ($blueprint) {
            $data['business_type'] = $blueprint['business_type'];
            $data['website_type'] = $blueprint['website_type'];
        }
        $rules = [
            'client_id'     => 'required|int',
            'name'          => 'required|max:150',
            'business_type' => 'required|in:' . Options::keys(Options::BUSINESS_TYPES),
            'website_type'  => 'required|in:' . Options::keys(Options::WEBSITE_TYPES),
            'package'       => 'required|in:' . Options::keys(Options::PACKAGES),
            'slug'          => 'max:100',
        ];
        if ($existing) {
            $data['status'] = input('status');
            $rules['status'] = 'required|in:' . Options::keys(Options::SITE_STATUSES);
        } else {
            // New sites can start from a system or saved design preset.
            $designPreset = input('design_preset');
            $presetOptions = $designPresetOptions();
            if (!isset($presetOptions['System'][$designPreset]) && !isset($presetOptions['My presets'][$designPreset])) {
                $designPreset = Engine\ThemeCompiler::DEFAULT_PRESET;
            }
        }
        $errors = Validator::validate($data, $rules, ['client_id' => 'Client', 'name' => 'Business name']);
        $region = array_key_exists(input('region'), Engine\Region::options()) ? input('region') : Engine\Region::DEFAULT;
        if ($blueprintKey !== '' && !$blueprint) {
            $errors['blueprint'] = 'That blueprint no longer exists.';
        }

        // New sites need an active client; an existing site may keep its (now archived) client.
        if (!isset($errors['client_id'])) {
            $chosen = ClientRepository::find((int) $data['client_id']);
            $keepsOwnClient = $existing && (int) $existing['client_id'] === (int) $data['client_id'];
            if (!$chosen || ($chosen['archived_at'] && !$keepsOwnClient)) {
                $errors['client_id'] = 'Choose an active client.';
            }
        }

        // Slug: typed value, or derived from the name. Uniqueness is handled by the repository.
        $requestedSlug = slugify($data['slug'] !== '' ? $data['slug'] : $data['name']) ?: 'site';
        $data['slug'] = $requestedSlug;

        if (!$errors) {
            $data['client_id'] = (int) $data['client_id'];
            if ($existing) {
                $savedSlug = SiteRepository::update($id, $data);
                flash('success', 'Site updated.');
            } else {
                ['id' => $id, 'slug' => $savedSlug] = SiteRepository::create($data);
                if ($blueprint) {
                    try {
                        set_time_limit(600); // stock photos are resized into several widths (2–8 s each)
                        $made = Blueprint::apply($blueprint, $id, $blueprintKey);
                        if (($style = input('design_style')) !== '' && Engine\DesignStyles::get($style)) {
                            SiteStyle::apply($id, $style, true, (int) (current_admin()['id'] ?? 0) ?: null, null, false); // a new site: no version needed
                        }
                        $region = input('region_touched') === '1' ? $region : (string) $blueprint['region'];
                        flash('success', "Site created from “{$blueprint['name']}”: {$made['pages']} page(s), {$made['sections']} sections, {$made['items']} sample items, {$made['photos']} stock photos. Fill in Business info next — the publish checklist lists the sample content that is still there.");
                    } catch (Throwable $e) {
                        SiteRepository::delete($id);
                        flash('danger', 'The blueprint could not be applied: ' . $e->getMessage());
                        redirect(admin_url('sites.php', ['action' => 'add']));
                    }
                } else {
                    SiteRepository::saveTheme($id, ['preset' => $designPreset]);
                    flash('success', 'Site created as Draft, with default pages for its website type.');
                }
            }
            // Country: currency, phone rules, timezone (Engine\Region).
            $saved = SiteRepository::find($id);
            $settings = SiteRepository::settings($saved);
            if (($settings['region'] ?? Engine\Region::DEFAULT) !== $region) {
                $settings['region'] = $region;
                SiteRepository::saveSettings($id, $settings);
            }
            // A site from a blueprint starts with its legal pages, in the wording of its country
            // (ones the blueprint brought are kept).
            if (!$existing && $blueprint) {
                Engine\Region::set(Engine\Region::get($region));
                $fresh = SiteRepository::find($id);
                $keys = in_array($fresh['business_type'], Engine\LegalTemplates::REFUND_DEFAULT, true) ? ['privacy', 'terms', 'refund'] : ['privacy', 'terms'];
                if ($legalMade = PageRepository::createLegal($fresh, $keys, false)) {
                    flash('info', 'Legal pages created (' . Engine\Region::options()[$region] . ' wording): ' . implode(', ', $legalMade) . '. Read them once.');
                }
            }
            if ($savedSlug !== $requestedSlug) {
                flash('info', "Slug \"{$requestedSlug}\" was already taken, so \"{$savedSlug}\" was used.");
            }
            redirect(admin_url('sites.php', ['action' => 'edit', 'id' => $id]));
        }

        $action = $existing ? 'edit' : 'add';
        $site = $data + ($existing ?? []) + ['id' => 0, 'status' => 'draft', 'archived_at' => null];
    } else {
        $existing = SiteRepository::find($id) ?? abort(404, 'Site not found.');
        $return = safe_return(input('return'), $self);

        switch ($postAction) {
            case 'onboarding_create':
                $back = admin_url('sites.php', ['action' => 'edit', 'id' => $id]) . '#onboarding';
                if (!Onboarding::tableReady()) {
                    flash('danger', 'Run database/migrations/010_onboarding.sql in phpMyAdmin first.');
                } elseif (($why = Onboarding::problem()) !== '') {
                    flash('danger', $why);
                } else {
                    $link = Onboarding::create($existing, array_map('strval', (array) ($_POST['parts'] ?? [])), input_int('days', Onboarding::DEFAULT_DAYS));
                    flash('success', 'Onboarding link created — it works until ' . format_date($link['expires_at']) . '. Copy it below and send it to the client.');
                }
                redirect($back);

            case 'onboarding_cancel':
                $link = Onboarding::tableReady() ? Onboarding::find($id, input_int('link')) : null;
                if ($link && in_array($link['status'], ['sent', 'submitted'], true)) {
                    Onboarding::cancel((int) $link['id']);
                    $gone = OnboardingSync::discard($link); // whatever was typed or uploaded so far is deleted on the server
                    flash('success', 'Link cancelled.' . ($gone ? ' What the client had entered was deleted on the server.' : ''));
                    if (!$gone) {
                        flash('warning', 'The api app could not be reached, so anything the client entered is still on the server until the link expires.');
                    }
                }
                redirect(admin_url('sites.php', ['action' => 'edit', 'id' => $id]) . '#onboarding');

            case 'duplicate':
                $name = trim(input('name'));
                $client = ClientRepository::find(input_int('client_id'));
                if ($name === '' || mb_strlen($name) > 150 || !$client || $client['archived_at']) {
                    flash('danger', 'Duplicate: give the copy a name (max 150 characters) and choose an active client.');
                    redirect(admin_url('sites.php', ['action' => 'edit', 'id' => $id]) . '#reuse');
                }
                try {
                    set_time_limit(600);
                    $copy = SiteDuplicator::duplicate($existing, (int) $client['id'], $name);
                } catch (Throwable $e) {
                    flash('danger', 'The site could not be copied: ' . $e->getMessage());
                    redirect(admin_url('sites.php', ['action' => 'edit', 'id' => $id]) . '#reuse');
                }
                flash('success', "Copy created as Draft: “{$name}” ({$copy['media']} media file(s) copied). Exports, versions, domain and tracking were not copied.");
                redirect(admin_url('sites.php', ['action' => 'edit', 'id' => $copy['id']]));

            case 'archive':
                SiteRepository::setArchived($id, true);
                flash('success', "Site \"{$existing['name']}\" archived.");
                break;
            case 'unarchive':
                SiteRepository::setArchived($id, false);
                flash('success', "Site \"{$existing['name']}\" restored.");
                break;
            case 'delete':
                $blockers = SiteRepository::deleteBlockers($id);
                if ($blockers) {
                    flash('danger', "Cannot delete \"{$existing['name']}\": " . implode(', ', $blockers) . '. Archive it instead.');
                    break;
                }
                try {
                    SiteRepository::delete($id);
                    flash('success', "Site \"{$existing['name']}\" deleted.");
                } catch (PDOException $e) {
                    flash('danger', "Cannot delete \"{$existing['name']}\" because other records are linked to it. Archive it instead.");
                }
                break;
            default:
                abort(400, 'Unknown action.');
        }
        redirect($return);
    }
}

// ---------------------------------------------------------------------
// Load data for the view
// ---------------------------------------------------------------------
switch ($action) {
    case 'add':
        $site ??= [
            'id' => 0, 'client_id' => (string) (query_int('client_id') ?: ''),'name' => '', 'slug' => '',
            'business_type' => '', 'website_type' => '', 'package' => 'basic', 'status' => 'draft', 'archived_at' => null,
        ];
        $clientOptions = ClientRepository::forSelect();
        $pageTitle = 'New site';
        break;

    case 'edit':
        $site ??= SiteRepository::find(query_int('id')) ?? abort(404, 'Site not found.');
        $clientOptions = ClientRepository::forSelect((int) $site['client_id']);
        $siteBlockers = SiteRepository::deleteBlockers((int) $site['id']);
        $pageTitle = 'Edit site';
        break;

    default:
        $action = 'list';
        $filters = [
            'q'         => query('q'),
            'status'    => array_key_exists(query('status'), Options::SITE_STATUSES) ? query('status') : '',
            'archived'  => in_array(query('archived'), ['archived', 'all'], true) ? query('archived') : 'active',
            'client_id' => query_int('client_id'),
        ];
        $statusCounts = SiteRepository::statusCounts($filters);
        $pager = paginate(SiteRepository::count($filters), query_int('page', 1));
        $rows = SiteRepository::search($filters, $pager['per_page'], $pager['offset']);
        $filterClient = $filters['client_id'] ? ClientRepository::find($filters['client_id']) : null;
        $pageTitle = 'Sites';
}

$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
?>

<?php if ($action === 'list'): ?>
    <ul class="nav nav-pills flex-nowrap overflow-auto mb-3 pb-1">
        <li class="nav-item">
            <a class="nav-link text-nowrap<?= $filters['status'] === '' ? ' active' : '' ?>" href="?<?= e(query_with(['status' => null, 'page' => null])) ?>">
                All <span class="badge text-bg-light"><?= array_sum($statusCounts) ?></span>
            </a>
        </li>
        <?php foreach (Options::SITE_STATUSES as $status => $label): ?>
            <li class="nav-item">
                <a class="nav-link text-nowrap<?= $filters['status'] === $status ? ' active' : '' ?>" href="?<?= e(query_with(['status' => $status, 'page' => null])) ?>">
                    <?= e($label) ?> <span class="badge text-bg-light"><?= $statusCounts[$status] ?></span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>

    <form class="card shadow-sm mb-3" method="get">
        <?php if ($filters['status'] !== ''): ?><input type="hidden" name="status" value="<?= e($filters['status']) ?>"><?php endif; ?>
        <?php if ($filters['client_id']): ?><input type="hidden" name="client_id" value="<?= (int) $filters['client_id'] ?>"><?php endif; ?>
        <div class="card-body row g-2 align-items-end">
            <div class="col-12 col-md-7">
                <label class="form-label small text-secondary mb-1" for="q">Search</label>
                <input class="form-control" type="search" id="q" name="q" value="<?= e($filters['q']) ?>" placeholder="Site name, slug or client">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small text-secondary mb-1" for="archived">Show</label>
                <select class="form-select" id="archived" name="archived" data-autosubmit>
                    <?= select_options(['active' => 'Active', 'archived' => 'Archived', 'all' => 'All'], $filters['archived']) ?>
                </select>
            </div>
            <div class="col-6 col-md-2 d-flex gap-2">
                <button class="btn btn-outline-primary flex-grow-1" type="submit"><i class="bi bi-search"></i> Search</button>
                <?php if ($filters['q'] !== '' || $filters['status'] !== '' || $filters['archived'] !== 'active' || $filters['client_id']): ?>
                    <a class="btn btn-outline-secondary" href="<?= e($self) ?>" title="Clear filters"><i class="bi bi-x-lg"></i></a>
                <?php endif; ?>
            </div>
            <?php if ($filterClient): ?>
                <div class="col-12 small text-secondary">Client: <strong><?= e($filterClient['name']) ?></strong></div>
            <?php endif; ?>
        </div>
    </form>

    <div class="card shadow-sm">
        <div class="card-header bg-body d-flex align-items-center">
            <span class="text-secondary small"><?= $pager['total'] ?> site(s)</span>
            <a class="btn btn-sm btn-primary ms-auto" href="<?= e(admin_url('sites.php', ['action' => 'add'])) ?>"><i class="bi bi-plus-lg"></i> New site</a>
        </div>
        <?php if (!$rows): ?>
            <div class="card-body text-secondary">No sites found.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Site</th>
                        <th class="d-none d-md-table-cell">Client</th>
                        <th class="d-none d-lg-table-cell">Type / Package</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $s): ?>
                        <tr>
                            <td>
                                <a class="fw-semibold" href="<?= e(admin_url('sites.php', ['action' => 'edit', 'id' => $s['id']])) ?>"><?= e($s['name']) ?></a>
                                <div class="small text-secondary"><?= e($s['slug']) ?></div>
                            </td>
                            <td class="d-none d-md-table-cell">
                                <a class="link-secondary" href="<?= e(admin_url('clients.php', ['action' => 'view', 'id' => $s['client_id']])) ?>"><?= e($s['client_name']) ?></a>
                            </td>
                            <td class="d-none d-lg-table-cell small">
                                <?= e(Options::label(Options::BUSINESS_TYPES, $s['business_type'])) ?><br>
                                <span class="text-secondary"><?= e(Options::label(Options::WEBSITE_TYPES, $s['website_type'])) ?> · <?= e(Options::label(Options::PACKAGES, $s['package'])) ?></span>
                            </td>
                            <td><?= status_badge($s['status']) ?><?php if ($s['archived_at']): ?> <?= archived_badge() ?><?php endif; ?></td>
                            <td>
                                <div class="wf-actions">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= e(admin_url('sites.php', ['action' => 'edit', 'id' => $s['id']])) ?>" title="Edit"><i class="bi bi-pencil"></i> <span class="d-none d-md-inline">Edit</span></a>
                                    <?= record_actions($self, (int) $s['id'], $s['name'], (bool) $s['archived_at'], SiteRepository::blockersFromRow($s)) ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pager['pages'] > 1): ?>
                <div class="card-footer bg-body"><?= pagination($pager) ?></div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

<?php else: /* add / edit */ ?>
    <?php if ($site['id']): ?>
        <?php
        $siteTab = 'details';
        $siteActions = record_actions($self, (int) $site['id'], $site['name'], (bool) $site['archived_at'], $siteBlockers, null, $self);
        require __DIR__ . '/partials/site_tabs.php';
        ?>
    <?php endif; ?>

    <?php if (!$clientOptions): ?>
        <div class="alert alert-warning">
            There are no active clients yet. <a href="<?= e(admin_url('clients.php', ['action' => 'add'])) ?>">Add a client</a> first.
        </div>
    <?php else: ?>
        <form class="card shadow-sm" method="post" action="<?= e($self) ?>" novalidate style="max-width: 900px">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int) $site['id'] ?>">
            <div class="card-body row g-3">
                <?php if (!$site['id'] && ($blueprintOptions = BlueprintRepository::options())): ?>
                <div class="col-12">
                    <label class="form-label" for="blueprint">Start from a blueprint</label>
                    <select class="form-select<?= invalid($errors, 'blueprint') ?>" id="blueprint" name="blueprint" data-blueprint-select>
                        <option value="">— Empty site (default pages only) —</option>
                        <?php $chosenBlueprint = is_post() ? input('blueprint') : query('blueprint'); foreach ($blueprintOptions as $group => $options): ?>
                            <optgroup label="<?= e($group) ?>">
                                <?php foreach (BlueprintRepository::all() as $b): if (!isset($options[$b['key']])) continue; ?>
                                    <option value="<?= e($b['key']) ?>" data-business="<?= e($b['business_type']) ?>" data-website="<?= e($b['website_type']) ?>" data-region="<?= e($b['region']) ?>" data-style="<?= e(StylePlan::defaultFor(BlueprintRepository::find($b['key']) ?? [])) ?>"<?= $chosenBlueprint === $b['key'] ? ' selected' : '' ?>><?= e($options[$b['key']]) ?> · <?= (int) $b['pages'] ?> page(s), <?= (int) $b['sections'] ?> sections</option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">A ready site: pages, sections, sample items and design. Business type, website type and region come from the blueprint. <a href="<?= e(admin_url('blueprints.php')) ?>">Manage blueprints</a></div>
                    <?= field_error($errors, 'blueprint') ?>
                    <input type="hidden" name="region_touched" value="0" data-region-touched>
                </div>
                <div class="col-md-6" data-style-row hidden>
                    <label class="form-label" for="design_style">Design style</label>
                    <select class="form-select" id="design_style" name="design_style" data-style-select>
                        <option value="">— The blueprint’s own layout —</option>
                        <?php foreach (Engine\DesignStyles::all() as $k => $st): ?><option value="<?= e($k) ?>"<?= is_post() && input('design_style') === $k ? ' selected' : '' ?>><?= e($st['name']) ?></option><?php endforeach; ?>
                    </select>
                    <div class="form-text">The blueprint’s default style is chosen, with its recommended fonts. <a href="<?= e(admin_url('styles.php')) ?>" target="_blank" rel="noopener">Style Gallery</a></div>
                </div>
                <?php endif; ?>
                <div class="col-md-6">
                    <label class="form-label" for="client_id">Client <span class="text-danger">*</span></label>
                    <select class="form-select<?= invalid($errors, 'client_id') ?>" id="client_id" name="client_id" required>
                        <?= select_options($clientOptions, (string) $site['client_id'], '— Select client —') ?>
                    </select>
                    <?= field_error($errors, 'client_id') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="name">Business name <span class="text-danger">*</span></label>
                    <input class="form-control<?= invalid($errors, 'name') ?>" id="name" name="name" value="<?= e($site['name']) ?>" maxlength="150" required data-slug-source>
                    <?= field_error($errors, 'name') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="business_type">Business type <span class="text-danger">*</span></label>
                    <select class="form-select<?= invalid($errors, 'business_type') ?>" id="business_type" name="business_type" required>
                        <?= select_options(Options::BUSINESS_TYPES, $site['business_type'], '— Select —') ?>
                    </select>
                    <?= field_error($errors, 'business_type') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="website_type">Website type <span class="text-danger">*</span></label>
                    <select class="form-select<?= invalid($errors, 'website_type') ?>" id="website_type" name="website_type" required>
                        <?= select_options(Options::WEBSITE_TYPES, $site['website_type'], '— Select —') ?>
                    </select>
                    <?= field_error($errors, 'website_type') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="package">Package <span class="text-danger">*</span></label>
                    <select class="form-select<?= invalid($errors, 'package') ?>" id="package" name="package" required>
                        <?= select_options(Options::PACKAGES, $site['package']) ?>
                    </select>
                    <?= field_error($errors, 'package') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="region">Region</label>
                    <select class="form-select" id="region" name="region">
                        <?= select_options(Engine\Region::options(), is_post() ? input('region') : Engine\Region::of($site)->code) ?>
                    </select>
                    <div class="form-text">Currency, phone numbers, postal code and time zone of the business.</div>
                </div>
                <?php if ($site['id']): ?>
                    <div class="col-md-6">
                        <label class="form-label" for="status">Status <span class="text-danger">*</span></label>
                        <select class="form-select<?= invalid($errors, 'status') ?>" id="status" name="status" required>
                            <?= select_options(Options::SITE_STATUSES, $site['status']) ?>
                        </select>
                        <?= field_error($errors, 'status') ?>
                    </div>
                <?php else: ?>
                    <div class="col-md-6">
                        <label class="form-label" for="design_preset">Design preset</label>
                        <select class="form-select" id="design_preset" name="design_preset">
                            <?php foreach ($designPresetOptions() as $group => $options): if (!$options) continue; ?>
                                <optgroup label="<?= e($group) ?>">
                                    <?= select_options($options, input('design_preset', Engine\ThemeCompiler::DEFAULT_PRESET)) ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Can be changed any time in the Design tab.</div>
                    </div>
                <?php endif; ?>
                <div class="col-12">
                    <label class="form-label" for="slug">Slug</label>
                    <input class="form-control font-monospace<?= invalid($errors, 'slug') ?>" id="slug" name="slug" value="<?= e($site['slug']) ?>" maxlength="100" data-slug-target>
                    <div class="form-text text-primary d-none" data-slug-hint><i class="bi bi-info-circle"></i> Slug save karne par automatically banega.</div>
                    <div class="form-text">Auto-filled from the business name. Lowercase letters, numbers and hyphens; a number is added if it's already used.</div>
                    <?= field_error($errors, 'slug') ?>
                </div>
                <?php if ($site['id']): ?>
                    <div class="col-12 small text-secondary">
                        Preview key: <code><?= e($site['preview_slug'] ?? '') ?></code> ·
                        Created <?= e(format_date($site['created_at'] ?? null, 'd M Y, H:i')) ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="card-footer bg-body d-flex gap-2">
                <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> <?= $site['id'] ? 'Save changes' : 'Create site' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e($self) ?>">Cancel</a>
            </div>
        </form>

        <?php if ($site['id']): ?>
        <?php
        $onboardingProblem = !Onboarding::tableReady() ? 'Run database/migrations/010_onboarding.sql in phpMyAdmin to use onboarding links.' : Onboarding::problem();
        $onboardingLinks = Onboarding::tableReady() ? Onboarding::forSite($site) : [];
        ?>
        <div class="card shadow-sm mt-4" id="onboarding" style="max-width: 900px">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-send"></i> Client onboarding link</div>
            <div class="card-body">
                <p class="small text-secondary">A form the client fills in on their phone: business details, hours, social links, logo, photos and the price list. You then <strong>Sync</strong> it here, look it over and apply it to this site.</p>
                <?php if ($onboardingProblem !== ''): ?>
                    <div class="alert alert-warning small mb-0"><?= e($onboardingProblem) ?></div>
                <?php else: ?>
                    <form method="post" action="<?= e(admin_url('sites.php')) ?>" class="row g-3 align-items-end">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="onboarding_create">
                        <input type="hidden" name="id" value="<?= (int) $site['id'] ?>">
                        <div class="col-12">
                            <div class="form-label">Ask for</div>
                            <?php foreach (Onboarding::PARTS as $part => $partLabel): ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="ob-<?= e($part) ?>" name="parts[]" value="<?= e($part) ?>" checked>
                                    <label class="form-check-label" for="ob-<?= e($part) ?>"><?= e($partLabel) ?></label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="col-auto">
                            <label class="form-label" for="ob-days">Works for (days)</label>
                            <input class="form-control" type="number" id="ob-days" name="days" value="<?= Onboarding::DEFAULT_DAYS ?>" min="1" max="<?= Onboarding::MAX_DAYS ?>" style="width: 7rem">
                        </div>
                        <div class="col-auto">
                            <button class="btn btn-primary" type="submit"><i class="bi bi-link-45deg"></i> Create link</button>
                        </div>
                        <div class="col-12 form-text mt-1">The form is in English and Hindi; the questions follow this site’s business type (<?= e(Options::label(Options::BUSINESS_TYPES, $site['business_type'])) ?>). The link shows the site name “<?= e($site['name']) ?>”.</div>
                    </form>
                <?php endif; ?>

                <?php if ($onboardingLinks): ?>
                    <form method="post" action="<?= e(admin_url('onboarding.php', ['site' => $site['id']])) ?>" class="mt-3">
                        <?= csrf_field() ?><input type="hidden" name="action" value="refresh">
                        <button class="btn btn-sm btn-outline-primary" type="submit"><i class="bi bi-arrow-repeat"></i> Check for answers</button>
                        <span class="small text-secondary ms-1">asks the api app which links the client has sent</span>
                    </form>
                    <div class="table-responsive mt-2">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Created</th><th>Status</th><th>Link</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($onboardingLinks as $l): $open = Onboarding::isOpen($l); $expired = $l['status'] === 'sent' && !$open; ?>
                                <tr>
                                    <td class="small text-nowrap"><?= e(format_date($l['created_at'])) ?><div class="text-secondary">until <?= e(format_date($l['expires_at'])) ?></div></td>
                                    <td><span class="badge text-bg-<?= $expired ? 'secondary' : ['sent' => 'info', 'submitted' => 'warning', 'synced' => 'primary', 'applied' => 'success', 'cancelled' => 'secondary'][$l['status']] ?>"><?= e($expired ? 'Expired' : Onboarding::STATUSES[$l['status']]) ?></span>
                                        <div class="small text-secondary"><?= count($l['parts']) ?> of <?= count(Onboarding::PARTS) ?> parts</div></td>
                                    <td style="min-width: 240px">
                                        <?php if ($open && $l['url'] !== ''): ?>
                                            <div class="input-group input-group-sm">
                                                <input class="form-control font-monospace" value="<?= e($l['url']) ?>" readonly aria-label="Onboarding link" data-ob-link>
                                                <button class="btn btn-outline-secondary" type="button" data-ob-copy title="Copy the link"><i class="bi bi-clipboard"></i> Copy</button>
                                            </div>
                                        <?php else: ?>
                                            <span class="small text-secondary">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <?php if (in_array($l['status'], ['sent', 'submitted'], true)): ?>
                                            <form method="post" action="<?= e(admin_url('onboarding.php', ['site' => $site['id'], 'link' => $l['id']])) ?>" class="d-inline">
                                                <?= csrf_field() ?><input type="hidden" name="action" value="sync">
                                                <button class="btn btn-sm btn-<?= $l['status'] === 'submitted' ? 'primary' : 'outline-secondary' ?>" type="submit" title="Copy the answers and files to this computer"><i class="bi bi-cloud-download"></i> Sync</button>
                                            </form>
                                        <?php elseif (in_array($l['status'], ['synced', 'applied'], true)): ?>
                                            <a class="btn btn-sm btn-primary" href="<?= e(admin_url('onboarding.php', ['site' => $site['id'], 'link' => $l['id']])) ?>"><i class="bi bi-card-checklist"></i> <?= $l['status'] === 'applied' ? 'Open' : 'Review and apply' ?></a>
                                        <?php endif; ?>
                                        <?php if (in_array($l['status'], ['sent', 'submitted'], true) && !$expired): ?>
                                            <form method="post" action="<?= e(admin_url('sites.php')) ?>" class="d-inline" data-confirm="Cancel this link? What the client sends through it will not be synced." data-confirm-button="Cancel link">
                                                <?= csrf_field() ?><input type="hidden" name="action" value="onboarding_cancel"><input type="hidden" name="id" value="<?= (int) $site['id'] ?>"><input type="hidden" name="link" value="<?= (int) $l['id'] ?>">
                                                <button class="btn btn-sm btn-outline-danger" type="submit" title="Cancel link"><i class="bi bi-x-lg"></i></button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <script>
                    document.addEventListener('click', function (ev) {
                        var btn = ev.target.closest('[data-ob-copy]');
                        if (!btn) return;
                        var input = btn.parentNode.querySelector('[data-ob-link]');
                        input.select();
                        (navigator.clipboard ? navigator.clipboard.writeText(input.value) : Promise.reject()).catch(function () { document.execCommand('copy'); });
                        btn.innerHTML = '<i class="bi bi-check-lg"></i> Copied';
                    });
                    </script>
                <?php endif; ?>
            </div>
        </div>

        <div class="card shadow-sm mt-4" id="reuse" style="max-width: 900px">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-copy"></i> Reuse this site</div>
            <div class="card-body row g-4">
                <form class="col-md-6" method="post" action="<?= e(admin_url('blueprints.php')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="from_site">
                    <input type="hidden" name="site" value="<?= (int) $site['id'] ?>">
                    <h3 class="h6">Save as blueprint</h3>
                    <p class="small text-secondary">Pages, sections, design and a few sample items become a starter for new sites. The business’s name, contacts, links, logo and own photos are taken out; saving is refused if anything of the client is left.</p>
                    <label class="form-label small fw-semibold" for="bp-name">Blueprint name</label>
                    <div class="input-group">
                        <input class="form-control" id="bp-name" name="name" maxlength="100" required placeholder="<?= e(Options::label(Options::BUSINESS_TYPES, $site['business_type'])) ?>">
                        <button class="btn btn-outline-primary" type="submit"><i class="bi bi-bookmark-plus"></i> Save</button>
                    </div>
                </form>
                <form class="col-md-6" method="post" action="<?= e($self) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="duplicate">
                    <input type="hidden" name="id" value="<?= (int) $site['id'] ?>">
                    <h3 class="h6">Duplicate site</h3>
                    <p class="small text-secondary">A full copy as a new Draft: Business info, pages, items, design and media. Not copied: exports, versions, domain, tracking.</p>
                    <label class="form-label small fw-semibold" for="dup-name">Name of the copy</label>
                    <input class="form-control mb-2" id="dup-name" name="name" maxlength="150" required value="<?= e(mb_substr($site['name'] . ' (copy)', 0, 150)) ?>">
                    <label class="form-label small fw-semibold" for="dup-client">Client</label>
                    <div class="input-group">
                        <select class="form-select" id="dup-client" name="client_id" required>
                            <?= select_options($clientOptions, (string) $site['client_id']) ?>
                        </select>
                        <button class="btn btn-outline-primary" type="submit"><i class="bi bi-copy"></i> Duplicate</button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>

<script>
// New site from a blueprint: its business type, website type and region are filled in and locked.
(function () {
    var select = document.querySelector('[data-blueprint-select]');
    if (!select) return;
    var fields = {business: document.getElementById('business_type'), website: document.getElementById('website_type'), region: document.getElementById('region')};
    var preset = document.getElementById('design_preset');
    var touched = document.querySelector('[data-region-touched]');
    var styleRow = document.querySelector('[data-style-row]'), styleSelect = document.querySelector('[data-style-select]');
    var styleTouched = styleSelect && styleSelect.value !== '';
    if (styleSelect) styleSelect.addEventListener('change', function () { styleTouched = true; });
    fields.region.addEventListener('change', function () { touched.value = '1'; });
    function apply() {
        var opt = select.options[select.selectedIndex];
        var on = !!select.value;
        ['business', 'website'].forEach(function (k) {
            if (on) fields[k].value = opt.dataset[k];
            // not disabled (a disabled field is not sent): only made read-only to the eye
            fields[k].style.pointerEvents = on ? 'none' : '';
            fields[k].classList.toggle('bg-body-secondary', on);
            fields[k].tabIndex = on ? -1 : 0;
        });
        if (on && touched.value !== '1') fields.region.value = opt.dataset.region;
        if (preset) { preset.disabled = on; }
        if (styleRow) {
            styleRow.hidden = !on;
            if (on && !styleTouched) styleSelect.value = opt.dataset.style || '';
        }
    }
    select.addEventListener('change', apply);
    apply();
})();
</script>
<?php require __DIR__ . '/partials/footer.php'; ?>
