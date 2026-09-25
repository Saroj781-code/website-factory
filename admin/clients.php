<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Actions — GET: list | add | edit | view    POST: save | archive | unarchive | delete

$self = admin_url('clients.php');
$action = query('action', 'list');
$errors = [];
$client = null;

if (is_post()) {
    csrf_verify();
    $id = input_int('id');
    $postAction = input('action');

    if ($postAction === 'save') {
        if ($id && !ClientRepository::find($id)) {
            abort(404, 'Client not found.');
        }
        $data = [];
        foreach (ClientRepository::FIELDS as $field) {
            $data[$field] = input($field);
        }
        $errors = Validator::validate($data, [
            'name'          => 'required|max:150',
            'business_name' => 'max:150',
            'phone'         => 'required|phone',
            'alt_phone'     => 'phone',
            'email'         => 'email|max:190',
            'city'          => 'max:100',
            'address'       => 'max:500',
            'gst_no'        => 'max:20',
            'notes'         => 'max:2000',
        ], ['alt_phone' => 'Alternate phone', 'gst_no' => 'GST number']);

        if (!$errors) {
            if ($id) {
                ClientRepository::update($id, $data);
                flash('success', 'Client updated.');
            } else {
                $id = ClientRepository::create($data);
                flash('success', 'Client added.');
            }
            redirect(admin_url('clients.php', ['action' => 'view', 'id' => $id]));
        }
        // Fall through and re-render the form with errors.
        $action = $id ? 'edit' : 'add';
        $client = $data + ['id' => $id];
    } else {
        $existing = ClientRepository::find($id) ?? abort(404, 'Client not found.');
        $return = safe_return(input('return'), $self);

        switch ($postAction) {
            case 'archive':
                ClientRepository::setArchived($id, true);
                flash('success', "Client \"{$existing['name']}\" archived.");
                break;
            case 'unarchive':
                ClientRepository::setArchived($id, false);
                flash('success', "Client \"{$existing['name']}\" restored.");
                break;
            case 'delete':
                $blockers = ClientRepository::deleteBlockers($id);
                if ($blockers) {
                    flash('danger', "Cannot delete \"{$existing['name']}\": " . implode(', ', $blockers) . '. Archive it instead.');
                    break;
                }
                try {
                    ClientRepository::delete($id);
                    flash('success', "Client \"{$existing['name']}\" deleted.");
                } catch (PDOException $e) {
                    // A foreign key still points here (e.g. a record added in the meantime).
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
        $client ??= array_fill_keys(ClientRepository::FIELDS, '') + ['id' => 0];
        $pageTitle = 'Add client';
        break;

    case 'edit':
        $client ??= ClientRepository::find(query_int('id')) ?? abort(404, 'Client not found.');
        $pageTitle = 'Edit client';
        break;

    case 'view':
        $client = ClientRepository::find(query_int('id')) ?? abort(404, 'Client not found.');
        $clientSites = SiteRepository::forClient((int) $client['id']);
        $clientBlockers = ClientRepository::deleteBlockers((int) $client['id']);
        $pageTitle = $client['name'];
        break;

    default:
        $action = 'list';
        $filters = [
            'q'        => query('q'),
            'city'     => query('city'),
            'archived' => in_array(query('archived'), ['archived', 'all'], true) ? query('archived') : 'active',
        ];
        $pager = paginate(ClientRepository::count($filters), query_int('page', 1));
        $rows = ClientRepository::search($filters, $pager['per_page'], $pager['offset']);
        $cities = ClientRepository::cities();
        $pageTitle = 'Clients';
}

$activeNav = 'clients';
require __DIR__ . '/partials/header.php';
?>

<?php if ($action === 'list'): ?>
    <form class="card shadow-sm mb-3" method="get">
        <div class="card-body row g-2 align-items-end">
            <div class="col-12 col-md-5">
                <label class="form-label small text-secondary mb-1" for="q">Search</label>
                <input class="form-control" type="search" id="q" name="q" value="<?= e($filters['q']) ?>" placeholder="Name, business or phone">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small text-secondary mb-1" for="city">City</label>
                <select class="form-select" id="city" name="city" data-autosubmit>
                    <?= select_options(array_combine($cities, $cities) ?: [], $filters['city'], 'All cities') ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small text-secondary mb-1" for="archived">Show</label>
                <select class="form-select" id="archived" name="archived" data-autosubmit>
                    <?= select_options(['active' => 'Active', 'archived' => 'Archived', 'all' => 'All'], $filters['archived']) ?>
                </select>
            </div>
            <div class="col-12 col-md-2 d-flex gap-2">
                <button class="btn btn-outline-primary flex-grow-1" type="submit"><i class="bi bi-search"></i> Search</button>
                <?php if ($filters['q'] !== '' || $filters['city'] !== '' || $filters['archived'] !== 'active'): ?>
                    <a class="btn btn-outline-secondary" href="<?= e($self) ?>" title="Clear filters"><i class="bi bi-x-lg"></i></a>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <div class="card shadow-sm">
        <div class="card-header bg-body d-flex align-items-center">
            <span class="text-secondary small"><?= $pager['total'] ?> client(s)</span>
            <a class="btn btn-sm btn-primary ms-auto" href="<?= e(admin_url('clients.php', ['action' => 'add'])) ?>"><i class="bi bi-plus-lg"></i> Add client</a>
        </div>
        <?php if (!$rows): ?>
            <div class="card-body text-secondary">No clients found.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Name</th>
                        <th>Phone</th>
                        <th class="d-none d-md-table-cell">City</th>
                        <th class="text-center">Sites</th>
                        <th class="text-end">Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $c): ?>
                        <tr>
                            <td>
                                <a class="fw-semibold" href="<?= e(admin_url('clients.php', ['action' => 'view', 'id' => $c['id']])) ?>"><?= e($c['name']) ?></a>
                                <?php if ($c['archived_at']): ?> <?= archived_badge() ?><?php endif; ?>
                                <?php if ($c['business_name']): ?><div class="small text-secondary"><?= e($c['business_name']) ?></div><?php endif; ?>
                            </td>
                            <td><a class="link-secondary" href="tel:<?= e($c['phone']) ?>"><?= e($c['phone']) ?></a></td>
                            <td class="d-none d-md-table-cell"><?= e($c['city'] ?? '') ?></td>
                            <td class="text-center"><?= (int) $c['site_count'] ?></td>
                            <td>
                                <div class="wf-actions">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= e(admin_url('clients.php', ['action' => 'edit', 'id' => $c['id']])) ?>" title="Edit"><i class="bi bi-pencil"></i> <span class="d-none d-md-inline">Edit</span></a>
                                    <?= record_actions($self, (int) $c['id'], $c['name'], (bool) $c['archived_at'], ClientRepository::blockersFromRow($c)) ?>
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

<?php elseif ($action === 'add' || $action === 'edit'): ?>
    <form class="card shadow-sm" method="post" action="<?= e($self) ?>" novalidate style="max-width: 900px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) $client['id'] ?>">
        <div class="card-body row g-3">
            <div class="col-md-6">
                <label class="form-label" for="name">Client name <span class="text-danger">*</span></label>
                <input class="form-control<?= invalid($errors, 'name') ?>" id="name" name="name" value="<?= e($client['name']) ?>" maxlength="150" required autofocus>
                <?= field_error($errors, 'name') ?>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="business_name">Business name</label>
                <input class="form-control<?= invalid($errors, 'business_name') ?>" id="business_name" name="business_name" value="<?= e($client['business_name']) ?>" maxlength="150">
                <?= field_error($errors, 'business_name') ?>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="phone">Phone <span class="text-danger">*</span></label>
                <input class="form-control<?= invalid($errors, 'phone') ?>" type="tel" id="phone" name="phone" value="<?= e($client['phone']) ?>" maxlength="20" required>
                <?= field_error($errors, 'phone') ?>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="alt_phone">Alternate phone</label>
                <input class="form-control<?= invalid($errors, 'alt_phone') ?>" type="tel" id="alt_phone" name="alt_phone" value="<?= e($client['alt_phone']) ?>" maxlength="20">
                <?= field_error($errors, 'alt_phone') ?>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="email">Email</label>
                <input class="form-control<?= invalid($errors, 'email') ?>" type="email" id="email" name="email" value="<?= e($client['email']) ?>" maxlength="190">
                <?= field_error($errors, 'email') ?>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="city">City</label>
                <input class="form-control<?= invalid($errors, 'city') ?>" id="city" name="city" value="<?= e($client['city']) ?>" maxlength="100" list="city-list">
                <datalist id="city-list">
                    <?php foreach (ClientRepository::cities() as $city): ?><option value="<?= e($city) ?>"><?php endforeach; ?>
                </datalist>
                <?= field_error($errors, 'city') ?>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="gst_no">GST number</label>
                <input class="form-control<?= invalid($errors, 'gst_no') ?>" id="gst_no" name="gst_no" value="<?= e($client['gst_no']) ?>" maxlength="20">
                <?= field_error($errors, 'gst_no') ?>
            </div>
            <div class="col-12">
                <label class="form-label" for="address">Address</label>
                <textarea class="form-control<?= invalid($errors, 'address') ?>" id="address" name="address" rows="2" maxlength="500"><?= e($client['address']) ?></textarea>
                <?= field_error($errors, 'address') ?>
            </div>
            <div class="col-12">
                <label class="form-label" for="notes">Notes</label>
                <textarea class="form-control<?= invalid($errors, 'notes') ?>" id="notes" name="notes" rows="3" maxlength="2000"><?= e($client['notes']) ?></textarea>
                <?= field_error($errors, 'notes') ?>
            </div>
        </div>
        <div class="card-footer bg-body d-flex gap-2">
            <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> <?= $client['id'] ? 'Save changes' : 'Add client' ?></button>
            <a class="btn btn-outline-secondary" href="<?= e($client['id'] ? admin_url('clients.php', ['action' => 'view', 'id' => $client['id']]) : $self) ?>">Cancel</a>
        </div>
    </form>

<?php else: /* view */ ?>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <a class="btn btn-sm btn-outline-secondary" href="<?= e($self) ?>"><i class="bi bi-arrow-left"></i> Clients</a>
        <?php if ($client['archived_at']): ?><?= archived_badge() ?><?php endif; ?>
        <div class="ms-auto d-flex gap-1">
            <a class="btn btn-sm btn-outline-primary" href="<?= e(admin_url('clients.php', ['action' => 'edit', 'id' => $client['id']])) ?>"><i class="bi bi-pencil"></i> Edit</a>
            <?= record_actions($self, (int) $client['id'], $client['name'], (bool) $client['archived_at'], $clientBlockers, null, $self) ?>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-4">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-body fw-semibold">Details</div>
                <div class="card-body">
                    <dl class="mb-0">
                        <dt class="small text-secondary">Business</dt><dd><?= e($client['business_name'] ?: '—') ?></dd>
                        <dt class="small text-secondary">Phone</dt>
                        <dd>
                            <a href="tel:<?= e($client['phone']) ?>"><?= e($client['phone']) ?></a>
                            <?php if ($client['alt_phone']): ?><br><a href="tel:<?= e($client['alt_phone']) ?>"><?= e($client['alt_phone']) ?></a><?php endif; ?>
                        </dd>
                        <dt class="small text-secondary">Email</dt>
                        <dd><?= $client['email'] ? '<a href="mailto:' . e($client['email']) . '">' . e($client['email']) . '</a>' : '—' ?></dd>
                        <dt class="small text-secondary">City</dt><dd><?= e($client['city'] ?: '—') ?></dd>
                        <dt class="small text-secondary">Address</dt><dd style="white-space: pre-line"><?= e($client['address'] ?: '—') ?></dd>
                        <dt class="small text-secondary">GST</dt><dd><?= e($client['gst_no'] ?: '—') ?></dd>
                        <?php if ($client['notes']): ?>
                            <dt class="small text-secondary">Notes</dt><dd style="white-space: pre-line"><?= e($client['notes']) ?></dd>
                        <?php endif; ?>
                        <dt class="small text-secondary">Added</dt><dd class="mb-0"><?= e(format_date($client['created_at'])) ?></dd>
                    </dl>
                </div>
            </div>
        </div>
        <div class="col-lg-8">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-body d-flex align-items-center">
                    <span class="fw-semibold">Sites (<?= count($clientSites) ?>)</span>
                    <?php if (!$client['archived_at']): ?>
                        <a class="btn btn-sm btn-primary ms-auto" href="<?= e(admin_url('sites.php', ['action' => 'add', 'client_id' => $client['id']])) ?>"><i class="bi bi-plus-lg"></i> New site</a>
                    <?php endif; ?>
                </div>
                <?php if (!$clientSites): ?>
                    <div class="card-body text-secondary">No sites for this client yet.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead><tr><th>Site</th><th class="d-none d-md-table-cell">Type</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                            <tbody>
                            <?php foreach ($clientSites as $s): ?>
                                <tr>
                                    <td>
                                        <a href="<?= e(admin_url('sites.php', ['action' => 'edit', 'id' => $s['id']])) ?>"><?= e($s['name']) ?></a>
                                        <div class="small text-secondary"><?= e($s['slug']) ?></div>
                                    </td>
                                    <td class="d-none d-md-table-cell small">
                                        <?= e(Options::label(Options::BUSINESS_TYPES, $s['business_type'])) ?><br>
                                        <span class="text-secondary"><?= e(Options::label(Options::WEBSITE_TYPES, $s['website_type'])) ?> · <?= e(Options::label(Options::PACKAGES, $s['package'])) ?></span>
                                    </td>
                                    <td><?= status_badge($s['status']) ?><?php if ($s['archived_at']): ?> <?= archived_badge() ?><?php endif; ?></td>
                                    <td><?= record_actions(admin_url('sites.php'), (int) $s['id'], $s['name'], (bool) $s['archived_at'], SiteRepository::blockersFromRow($s)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
