<?php

// Module 3: Sales and Stock Adjustment - constants and functions used by sales-adjustment.php.
// This file only declares symbols (PSR-1). The record look-ups find_sale() and find_adj(), which limit
// every request to the user's locations, are in sales-adjustment.php next to the request handler.

const SHORT_NAMES = ['PHG' => 'Kuantan', 'KTN' => 'Kota Bharu'];
const IMG_BASE    = '../module%201/';    // product images are uploaded by Module 1
const NOIMG       = 'data:image/svg+xml;utf8,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 60 80%22%3E'
    . '%3Crect width=%2260%22 height=%2280%22 fill=%22%23f3f5f6%22/%3E'
    . '%3Cpath d=%22M20 14h20l8 12v46a6 6 0 0 1-6 6H18a6 6 0 0 1-6-6V26z%22 fill=%22%23c9d1d8%22/%3E%3C/svg%3E';

/** Keep only the list filters we know about. */
function pick_filters(array $src): array
{
    $out = [];
    foreach (['loc', 'tab', 'q', 'prod', 'from', 'to', 'q2', 'type'] as $k) {
        if (isset($src[$k]) && is_string($src[$k]) && $src[$k] !== '') {
            $out[$k] = $src[$k];
        }
    }
    return $out;
}

function page_url(array $filters): string
{
    return 'sales-adjustment.php' . ($filters ? '?' . http_build_query($filters) : '');
}

/** The same filters with the tab to show after the redirect. */
function with_tab(array $filters, string $tab): array
{
    unset($filters['tab']);
    if ($tab === 'adj') {
        $filters['tab'] = 'adj';
    }
    return $filters;
}

/** $hl: rows to highlight after the redirect (codes such as SAL-002, and "location:product" stock rows). */
function flash_and_go(string $type, string $msg, array $filters, array $hl = []): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg, 'hl' => $hl];
    header('Location: ' . page_url($filters));
    exit;
}

/** "?,?,?" for an IN (...) list */
function marks(array $a): string
{
    return implode(',', array_fill(0, count($a), '?'));
}

/** product_id => SKU */
function sku_map(PDO $pdo): array
{
    return array_column($pdo->query('SELECT product_id, sku FROM products')->fetchAll(), 'sku', 'product_id');
}

/** +3, -2 */
function signed(int $n): string
{
    return $n > 0 ? '+' . $n : (string)$n;
}

/** "LUB-001 +2, LUB-003 -5" */
function stock_text(array $delta, array $skus): string
{
    $out = [];
    foreach ($delta as $pid => $d) {
        if ($d !== 0) {
            $out[] = ($skus[$pid] ?? '?') . ' ' . signed($d);
        }
    }
    return implode(', ', $out);
}

/** The posted form values that are sent back to the dialog after a validation error. */
function old_input(array $post): array
{
    $out = [];
    $keys = [
        'action', 'sale_id', 'sale_date', 'location_id', 'adj_date',
        'reason', 'product_id', 'qty', 'note', 'count_date',
    ];
    foreach ($keys as $k) {
        if (isset($post[$k]) && is_string($post[$k])) {
            $out[$k] = $post[$k];
        }
    }
    $out['items'] = [];
    foreach ((array)($post['items'] ?? []) as $r) {
        if (is_array($r)) {
            $out['items'][] = ['product_id' => in_str($r['product_id'] ?? ''), 'qty' => in_str($r['qty'] ?? '')];
        }
    }
    foreach (['counts', 'remarks'] as $k) {
        $out[$k] = [];
        foreach ((array)($post[$k] ?? []) as $pid => $val) {
            if (is_string($val) && preg_match('/^\d{1,9}$/', (string)$pid)) {
                $out[$k][(string)$pid] = $val;
            }
        }
        $out[$k] = (object)$out[$k];       // always a JSON object, keyed by product id
    }
    return $out;
}

function loc_short(array $locById, int $id): string
{
    $c = $locById[$id]['location_code'] ?? '';
    return SHORT_NAMES[$c] ?? $c;
}

/** Error from a database trigger (SIGNAL 45000), e.g. "Stock would drop below 0". */
function trigger_msg(PDOException $ex, string $fallback): ?string
{
    return $ex->getCode() === '45000' ? (string)($ex->errorInfo[2] ?? $fallback) : null;
}

/**
 * Message for a sale or adjustment the user cannot reach. If it belongs to another location the attempt
 * is written to the server log. A changed ID in a posted form (edit or delete) is answered
 * "That sale no longer exists." (SQAD SEC-1); a sale ID changed in the page address is answered
 * "Access denied" (SQAP QAS3-01).
 */
function not_found_msg(PDO $pdo, array $me, string $kind, int $id, string $verb, bool $fromUrl = false): string
{
    [$table, $col, $prefix, $word] = $kind === 'sale'
        ? ['sales', 'sale_id', 'SAL', 'sale']
        : ['stock_adjustments', 'adjustment_id', 'ADJ', 'adjustment'];
    $st = $pdo->prepare("SELECT location_id FROM $table WHERE $col = ?");
    $st->execute([$id]);
    $loc = $st->fetchColumn();
    if ($loc === false) {
        return 'That ' . $word . ' no longer exists.';
    }
    log_denied($me, $verb . ' ' . doc_code($prefix, $id) . ' of location ' . (int)$loc);
    return $fromUrl
        ? 'Access denied: ' . doc_code($prefix, $id) . ' belongs to another location.'
        : 'That ' . $word . ' no longer exists.';
}

/**
 * After an unexpected database error during a save, connect again so the form can be shown
 * with the typed values. If MySQL is still not reachable, show retry_page() instead.
 */
function reconnect_or_retry(string $what, array $filters): PDO
{
    try {
        return db(true);
    } catch (PDOException $ex) {
        error_log('IPTB-LSMS database still unavailable: ' . $ex->getMessage());
        retry_page($what, $filters);
    }
}

/**
 * A page that needs no database: it says nothing was saved and keeps everything the user typed
 * in hidden fields, so "Try again" sends the same form once MySQL is running.
 */
function retry_page(string $what, array $filters): never
{
    $n = csp_nonce();
    $fields = flatten_fields($_POST);
    $fields['csrf'] = csrf_token();
    $lines = count(array_filter(
        (array)($_POST['items'] ?? []),
        fn($r) => is_array($r) && in_str($r['product_id'] ?? '') !== ''
    ));
    $counted = count(array_filter(
        (array)($_POST['counts'] ?? []),
        fn($c) => is_string($c) && trim($c) !== ''
    ));
    $kept = $lines ? $lines . ' product line' . ($lines === 1 ? '' : 's')
        : ($counted ? $counted . ' counted product' . ($counted === 1 ? '' : 's') : 'the details you entered');
    http_response_code(503);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>IPTB-LSMS · Not saved</title><style nonce="' . e($n) . '">'
        . 'body{font-family:"Segoe UI",system-ui,Arial,sans-serif;color:#17202a;background:#f6f7f9;'
        . 'margin:0;padding:32px}'
        . '.box{max-width:560px;margin:0 auto;background:#fff;border:1px solid #dfe3e8;'
        . 'border-top:4px solid #d4161c;border-radius:8px;padding:24px}'
        . 'h1{font-size:20px;margin:0 0 10px}p{line-height:1.5}'
        . '.row{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}'
        . 'button,a{font:inherit;font-weight:600;padding:9px 16px;border-radius:6px;'
        . 'text-decoration:none;cursor:pointer}'
        . 'button{background:#d4161c;color:#fff;border:0}a{border:1px solid #d4161c;color:#d4161c}'
        . '</style></head><body><div class="box">'
        . '<h1>The ' . e($what) . ' could not be saved. Try again.</h1>'
        . '<p>The connection to the database was lost, so nothing was saved and the stock did not change.</p>'
        . '<p>Your entries (' . e($kept) . ') are kept on this page. '
        . 'Start MySQL in XAMPP, or wait a moment, then press <b>Try again</b>.</p>'
        . '<form method="post" action="' . e(page_url($filters)) . '">';
    foreach ($fields as $k => $v) {
        echo '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    echo '<div class="row"><button type="submit">Try again</button>'
        . '<a href="' . e(page_url($filters)) . '">Back without saving</a></div>'
        . '</form></div></body></html>';
    exit;
}

function pname(array $p): string
{
    return $p['brand'] . ' ' . $p['product_name'];
}

function pack_label($n): string
{
    return rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.') . ' L';
}

function money($n): string
{
    return number_format((float)$n, 2);
}

function dmy(string $d): string
{
    return date('d/m/Y', strtotime($d));
}

function img_src(array $p): string
{
    if (empty($p['image_path'])) {
        return NOIMG;
    }
    $file = __DIR__ . '/../module 1/' . $p['image_path'];
    return is_file($file) ? IMG_BASE . $p['image_path'] . '?v=' . filemtime($file) : NOIMG;
}

function plabel(array $p): string
{
    return $p['sku'] . ' · ' . pname($p) . ' ' . $p['viscosity_grade'] . ' (' . pack_label($p['pack_size']) . ')';
}

function sign_class(int $n): string
{
    return $n < 0 ? 'neg' : ($n > 0 ? 'pos' : '');
}
