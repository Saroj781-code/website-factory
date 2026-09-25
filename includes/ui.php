<?php
declare(strict_types=1);

// Small HTML helpers for admin views. All dynamic text goes through e().

function invalid(array $errors, string $field): string
{
    return isset($errors[$field]) ? ' is-invalid' : '';
}

function field_error(array $errors, string $field): string
{
    return isset($errors[$field]) ? '<div class="invalid-feedback">' . e($errors[$field]) . '</div>' : '';
}

/** <option> list from a key => label array. */
function select_options(array $options, ?string $selected, string $placeholder = ''): string
{
    $html = $placeholder !== '' ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($options as $value => $label) {
        $value = (string) $value;
        $html .= '<option value="' . e($value) . '"' . ($value === (string) $selected ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    return $html;
}

function status_badge(string $status): string
{
    $color = Options::STATUS_COLORS[$status] ?? 'secondary';
    return '<span class="badge text-bg-' . $color . '">' . e(Options::label(Options::SITE_STATUSES, $status)) . '</span>';
}

function archived_badge(): string
{
    return '<span class="badge text-bg-warning"><i class="bi bi-archive"></i> Archived</span>';
}

function pagination(array $pager): string
{
    if ($pager['pages'] <= 1) {
        return '';
    }
    $page = $pager['page'];
    $pages = $pager['pages'];
    $item = function (string $label, int $target, bool $disabled = false, bool $active = false): string {
        $cls = 'page-item' . ($disabled ? ' disabled' : '') . ($active ? ' active' : '');
        $href = '?' . e(query_with(['page' => $target > 1 ? $target : null]));
        return '<li class="' . $cls . '"><a class="page-link" href="' . $href . '">' . $label . '</a></li>';
    };

    $html = '<nav aria-label="Pagination"><ul class="pagination pagination-sm mb-0 flex-wrap">';
    $html .= $item('&laquo;', $page - 1, $page <= 1);
    for ($p = max(1, $page - 2); $p <= min($pages, $page + 2); $p++) {
        $html .= $item((string) $p, $p, false, $p === $page);
    }
    $html .= $item('&raquo;', $page + 1, $page >= $pages);
    return $html . '</ul></nav>';
}

/**
 * A one-button POST form (CSRF protected). $iconHtml is trusted markup;
 * $confirm (optional) opens the shared confirm modal first.
 */
function post_button(
    string $endpoint,
    string $action,
    int $id,
    string $iconHtml,
    string $label,
    string $btnClass,
    string $return,
    ?string $confirm = null,
    string $confirmClass = 'btn-danger',
    string $title = ''
): string {
    $attrs = $confirm !== null
        ? ' data-confirm="' . e($confirm) . '" data-confirm-class="' . e($confirmClass) . '" data-confirm-button="' . e($label) . '"'
        : '';
    return '<form method="post" action="' . e($endpoint) . '" class="d-inline"' . $attrs . '>'
        . csrf_field()
        . '<input type="hidden" name="action" value="' . e($action) . '">'
        . '<input type="hidden" name="id" value="' . $id . '">'
        . '<input type="hidden" name="return" value="' . e($return) . '">'
        . '<button type="submit" class="btn btn-sm ' . e($btnClass) . '"' . ($title !== '' ? ' title="' . e($title) . '"' : '') . '>'
        . $iconHtml . ' <span class="d-none d-md-inline">' . e($label) . '</span></button>'
        . '</form>';
}

/**
 * Archive / Unarchive / Delete buttons for one record.
 * Delete only appears when $blockers is empty; otherwise Archive takes its place
 * and the blockers are shown as the button tooltip.
 */
function record_actions(
    string $endpoint,
    int $id,
    string $name,
    bool $archived,
    array $blockers,
    ?string $return = null,
    ?string $deleteReturn = null
): string {
    $return ??= (string) ($_SERVER['REQUEST_URI'] ?? '');
    $deleteReturn ??= $return;
    $html = '';

    if ($archived) {
        $html .= post_button($endpoint, 'unarchive', $id, '<i class="bi bi-box-arrow-up"></i>', 'Unarchive', 'btn-outline-success', $return);
    } else {
        $title = $blockers ? "Can't delete: " . implode(', ', $blockers) : '';
        $html .= post_button(
            $endpoint, 'archive', $id, '<i class="bi bi-archive"></i>', 'Archive', 'btn-outline-warning', $return,
            "Archive \"{$name}\"? It will be hidden from lists until you unarchive it.", 'btn-warning', $title
        );
    }

    if (!$blockers) {
        $html .= post_button(
            $endpoint, 'delete', $id, '<i class="bi bi-trash"></i>', 'Delete', 'btn-outline-danger', $deleteReturn,
            "Permanently delete \"{$name}\"? This cannot be undone."
        );
    }

    return '<div class="wf-actions">' . $html . '</div>';
}
