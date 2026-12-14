<?php
// Module 4: Reports & Alerts. Shared bootstrap, auth and data assembly for every page in this module.
// The client-side renderer (assets/app.js) consumes a SEED object built fresh from the database on
// every request; this file is required by every page before it decides GET (render) vs POST (JSON action).
require __DIR__ . '/../includes/auth.php';

$me      = require_login('../');
$pdo     = db_or_die();
$isAdmin = $me['role'] === 'admin';

$locations = $pdo->query('SELECT location_id, location_code, location_name FROM locations WHERE is_active = 1 ORDER BY location_id')->fetchAll();
$locById   = array_column($locations, null, 'location_id');
$locByCode = array_column($locations, null, 'location_code');
// Locations this user may see and change, same rule as Module 2: staff only their own, admin every location.
$allowed   = $isAdmin ? array_map('intval', array_column($locations, 'location_id')) : [(int)$me['location_id']];

/** "?,?,?" for an IN (...) list. */
function m4_marks(array $a): string
{
    return implode(',', array_fill(0, count($a), '?'));
}

/** "RPT-0001" */
function m4_rpt_code(int $id): string
{
    return 'RPT-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

/** "RPT-0001" -> 1, or null when it is not a report code. */
function m4_rpt_id(string $code): ?int
{
    return preg_match('/^RPT-0*(\d+)$/', trim($code), $m) === 1 && $m[1] !== '' ? (int)$m[1] : null;
}

/** Reply to an AJAX action from assets/app.js with a JSON body and stop. */
function m4_json(array $body): void
{
    header('Content-Type: application/json');
    echo json_encode($body);
    exit;
}

/** Require a valid CSRF token on an AJAX POST, replying with a JSON error (not a redirect) when it is missing. */
function m4_csrf_or_fail(): void
{
    if (!csrf_ok()) {
        http_response_code(400);
        m4_json(['ok' => false, 'error' => 'Invalid request. Reload the page and try again.']);
    }
}

/**
 * Build the SEED object assets/app.js expects: every product, every stock movement (deliveries received,
 * sales, damaged/expired write-offs), opening stock per location, the alert rule, each product's alert
 * level and the saved reports visible to this user.
 */
function m4_build_seed(PDO $pdo, array $allowed, array $locations, array $locById, bool $isAdmin): array
{
    $products = $pdo->query(
        'SELECT product_id, sku, brand, product_name, viscosity_grade, product_type, pack_size, cost_price, selling_price, min_stock
           FROM products WHERE is_active = 1 ORDER BY product_id'
    )->fetchAll();

    $in = m4_marks($allowed);

    // Opening stock per location, and the earliest opening date in scope (the report engine's "no data before" floor).
    $st = $pdo->prepare("SELECT location_id, product_id, opening_stock, opening_date FROM location_stock WHERE location_id IN ($in)");
    $st->execute($allowed);
    $openingByLoc = [];
    $openingDate  = null;
    foreach ($st as $r) {
        $code = $locById[(int)$r['location_id']]['location_code'];
        $openingByLoc[$code][(int)$r['product_id']] = (int)$r['opening_stock'];
        if ($openingDate === null || $r['opening_date'] < $openingDate) {
            $openingDate = $r['opening_date'];
        }
    }
    foreach ($locations as $l) {
        if (in_array((int)$l['location_id'], $allowed, true) && !isset($openingByLoc[$l['location_code']])) {
            $openingByLoc[$l['location_code']] = [];
        }
    }
    $openingDate = $openingDate ?? date('Y-m-d');

    // Deliveries received, one entry per delivery with its product lines.
    $st = $pdo->prepare(
        "SELECT d.delivery_id, d.location_id, d.invoice_no, d.delivery_date, s.supplier_name, di.product_id, di.quantity
           FROM deliveries d
           JOIN delivery_items di ON di.delivery_id = d.delivery_id
           JOIN suppliers s ON s.supplier_id = d.supplier_id
          WHERE d.location_id IN ($in)
          ORDER BY d.delivery_id, di.delivery_item_id"
    );
    $st->execute($allowed);
    $byDelivery = [];
    foreach ($st as $r) {
        $id = (int)$r['delivery_id'];
        if (!isset($byDelivery[$id])) {
            $byDelivery[$id] = [
                'id' => $id, 'loc' => $locById[(int)$r['location_id']]['location_code'],
                'invoice' => $r['invoice_no'], 'supplier' => $r['supplier_name'], 'date' => $r['delivery_date'], 'items' => [],
            ];
        }
        $byDelivery[$id]['items'][] = ['productId' => (int)$r['product_id'], 'qty' => (int)$r['quantity']];
    }
    $deliveries = array_values($byDelivery);

    // Sales, one entry per sale line (Module 3).
    $st = $pdo->prepare(
        "SELECT si.sale_item_id, sa.location_id, sa.sale_date, si.product_id, si.quantity
           FROM sale_items si JOIN sales sa ON sa.sale_id = si.sale_id
          WHERE sa.location_id IN ($in)
          ORDER BY sa.sale_date, si.sale_item_id"
    );
    $st->execute($allowed);
    $sales = [];
    foreach ($st as $r) {
        $sales[] = [
            'id' => (int)$r['sale_item_id'], 'loc' => $locById[(int)$r['location_id']]['location_code'],
            'date' => $r['sale_date'], 'productId' => (int)$r['product_id'], 'qty' => (int)$r['quantity'],
        ];
    }

    // Damaged / expired write-offs (Module 3). Stock-count variances are not a re-order movement, so they are left out.
    $st = $pdo->prepare(
        "SELECT adjustment_id, location_id, adjustment_date, product_id, adjustment_type, quantity_change, note
           FROM stock_adjustments
          WHERE location_id IN ($in) AND adjustment_type IN ('damaged','expired')
          ORDER BY adjustment_date, adjustment_id"
    );
    $st->execute($allowed);
    $adjustments = [];
    foreach ($st as $r) {
        $adjustments[] = [
            'id' => (int)$r['adjustment_id'], 'loc' => $locById[(int)$r['location_id']]['location_code'],
            'date' => $r['adjustment_date'], 'productId' => (int)$r['product_id'], 'type' => $r['adjustment_type'],
            'qty' => abs((int)$r['quantity_change']), 'note' => (string)$r['note'],
        ];
    }

    // The alert rule (one row for the whole system) and each product's custom alert level.
    $ruleRow = $pdo->query('SELECT mode, buffer_pct, window_days, reorder_multiplier FROM alert_rules WHERE rule_id = 1')->fetch();
    $rule = $ruleRow
        ? ['mode' => $ruleRow['mode'], 'buffer' => (int)$ruleRow['buffer_pct'], 'window' => (int)$ruleRow['window_days'], 'mult' => (float)$ruleRow['reorder_multiplier']]
        : ['mode' => 'min', 'buffer' => 20, 'window' => 30, 'mult' => 2.0];

    $prodRule = [];
    foreach ($products as $p) {
        $prodRule[(int)$p['product_id']] = ['level' => null, 'enabled' => true];
    }
    foreach ($pdo->query('SELECT product_id, custom_level, is_enabled FROM product_alert_settings') as $r) {
        $prodRule[(int)$r['product_id']] = [
            'level'   => $r['custom_level'] !== null ? (int)$r['custom_level'] : null,
            'enabled' => (bool)$r['is_enabled'],
        ];
    }

    // Saved reports visible to this user: staff see only reports for their own location; admin sees every one.
    $sql = 'SELECT report_id, location_id, result_snapshot, generated_at FROM reports';
    if (!$isAdmin) {
        $sql .= ' WHERE location_id IN (' . m4_marks($allowed) . ')';
    }
    $sql .= ' ORDER BY generated_at DESC, report_id DESC';
    $st = $pdo->prepare($sql);
    $st->execute($isAdmin ? [] : $allowed);
    $saved = [];
    foreach ($st as $r) {
        $snap = json_decode((string)$r['result_snapshot'], true);
        if (!is_array($snap)) {
            continue;
        }
        $snap['id']          = m4_rpt_code((int)$r['report_id']);
        $snap['generatedAt'] = date('Y-m-d H:i', strtotime($r['generated_at']));
        $saved[] = $snap;
    }

    return [
        'openingDate'  => $openingDate,
        'today'        => date('Y-m-d'),
        'products'     => array_map(static function ($p) use ($openingByLoc) {
            return [
                'id' => (int)$p['product_id'], 'sku' => $p['sku'], 'brand' => $p['brand'], 'name' => $p['product_name'],
                'grade' => $p['viscosity_grade'], 'type' => $p['product_type'], 'packL' => (float)$p['pack_size'],
                'cost' => (float)$p['cost_price'], 'price' => (float)$p['selling_price'], 'minStock' => (int)$p['min_stock'],
                'openingStock' => $openingByLoc['PHG'][(int)$p['product_id']] ?? 0,
            ];
        }, $products),
        'deliveries'   => $deliveries,
        'sales'        => $sales,
        'adjustments'  => $adjustments,
        'openingByLoc' => $openingByLoc,
        'rule'         => $rule,
        'prodRule'     => $prodRule,
        'saved'        => $saved,
        'csrf'         => csrf_token(),
        'isAdmin'      => $isAdmin,
    ];
}

/** The active product ids, for validating a report's product filter before it is saved. */
function m4_product_ids(PDO $pdo): array
{
    return array_map('intval', array_column($pdo->query('SELECT product_id FROM products WHERE is_active = 1')->fetchAll(), 'product_id'));
}

/**
 * Save a report built client-side (assets/app.js's buildReport()) as a snapshot, the same way Module 2
 * saves a snapshot of what was ordered or delivered. Nothing here is recalculated: the report is a
 * point-in-time snapshot, so the figures shown when it was generated are what gets stored.
 *
 * @return array [bool $ok, string $idOrError] — on success $idOrError is "RPT-0001"; on failure it is the message.
 */
function m4_save_report(PDO $pdo, array $r, array $me, bool $isAdmin, array $allowed, array $locByCode, array $validProductIds): array
{
    $types = ['daily', 'monthly', 'range', 'product'];
    if (!in_array($r['type'] ?? null, $types, true)) {
        return [false, 'Choose a report type.'];
    }
    $title = trim((string)($r['title'] ?? ''));
    if ($title === '' || text_len($title) > 100) {
        return [false, 'The report title must be 1 to 100 characters.'];
    }
    $from = (string)($r['from'] ?? '');
    $to   = (string)($r['to'] ?? '');
    if (!valid_date($from) || !valid_date($to) || $from > $to) {
        return [false, 'The report period is invalid.'];
    }

    $loc        = (string)($r['loc'] ?? '');
    $locationId = null;
    if ($loc !== '') {
        if (!isset($locByCode[$loc])) {
            return [false, 'Unknown location.'];
        }
        $locationId = (int)$locByCode[$loc]['location_id'];
        if (!in_array($locationId, $allowed, true)) {
            return [false, 'You cannot save a report for that location.'];
        }
    } elseif (!$isAdmin) {
        return [false, 'Choose your location.'];
    }

    $params    = is_array($r['params'] ?? null) ? $r['params'] : [];
    $productId = isset($params['productId']) && $params['productId'] !== null ? (int)$params['productId'] : null;
    if ($productId !== null && !in_array($productId, $validProductIds, true)) {
        return [false, 'Unknown product.'];
    }
    $brand  = trim((string)($params['brand'] ?? ''));
    $ptype  = trim((string)($params['ptype'] ?? ''));
    $status = trim((string)($params['status'] ?? ''));
    if (!in_array($status, ['', 'flagged', 'low', 'out', 'ok'], true)) {
        return [false, 'Unknown stock status filter.'];
    }
    if (!is_array($r['rows'] ?? null) || !is_array($r['sum'] ?? null)) {
        return [false, 'The report has no data to save.'];
    }

    $ruleSnapshot = json_encode($r['rule'] ?? new stdClass(), JSON_UNESCAPED_SLASHES);
    $result       = json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($result === false) {
        return [false, 'The report could not be saved.'];
    }

    $st = $pdo->prepare(
        'INSERT INTO reports (report_type, title, location_id, date_from, date_to, product_id, brand_filter, type_filter, status_filter, rule_snapshot, result_snapshot, generated_by)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $st->execute([
        $r['type'], substr($title, 0, 100), $locationId, $from, $to, $productId,
        $brand !== '' ? substr($brand, 0, 50) : null,
        $ptype !== '' ? substr($ptype, 0, 30) : null,
        $status !== '' ? $status : null,
        $ruleSnapshot, $result, $me['user_id'],
    ]);
    return [true, m4_rpt_code((int)$pdo->lastInsertId())];
}

/** Delete one saved report, scoped to what this user may remove. Returns an error message, or null on success. */
function m4_delete_report(PDO $pdo, string $code, array $allowed, bool $isAdmin): ?string
{
    $id = m4_rpt_id($code);
    if ($id === null) {
        return 'That report does not exist.';
    }
    if ($isAdmin) {
        $st = $pdo->prepare('DELETE FROM reports WHERE report_id = ?');
        $st->execute([$id]);
    } else {
        $st = $pdo->prepare('DELETE FROM reports WHERE report_id = ? AND location_id IN (' . m4_marks($allowed) . ')');
        $st->execute(array_merge([$id], $allowed));
    }
    return $st->rowCount() > 0 ? null : 'That report no longer exists.';
}
