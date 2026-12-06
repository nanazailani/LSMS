<?php
// Module 3: Sales and Stock Adjustment. Record daily sales (each with an invoice), damaged / expired write-offs
// and physical stock counts, and view stock on hand.
// Stock is never written here: the triggers on sale_items and stock_adjustments change location_stock
// (see database/iptb_lsms.sql).
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/functions.php';

$me  = require_login('../');       // admin and staff can open Module 3
$pdo = db_or_die();
send_csp();                        // only scripts and styles with this response's nonce may run
$nonce = csp_nonce();

/**
 * A sale of one of the $allowed locations, or null. Every edit, delete and view goes through this check,
 * so a sale ID of another location finds nothing (SQAD SEC-1).
 */
function find_sale(PDO $pdo, int $id, array $allowed): ?array
{
    $st = $pdo->prepare('SELECT * FROM sales WHERE sale_id = ? AND location_id IN (' . marks($allowed) . ')');
    $st->execute(array_merge([$id], $allowed));
    return $st->fetch() ?: null;
}

/** A stock adjustment of one of the $allowed locations, or null. */
function find_adj(PDO $pdo, int $id, array $allowed): ?array
{
    $st = $pdo->prepare(
        'SELECT * FROM stock_adjustments WHERE adjustment_id = ? AND location_id IN (' . marks($allowed) . ')'
    );
    $st->execute(array_merge([$id], $allowed));
    return $st->fetch() ?: null;
}

date_default_timezone_set('Asia/Kuala_Lumpur');
$today = date('Y-m-d');

$locations = $pdo->query(
    'SELECT location_id, location_code, location_name, address FROM locations WHERE is_active = 1 ORDER BY location_id'
)->fetchAll();
$locById   = array_column($locations, null, 'location_id');
$isAdmin   = $me['role'] === 'admin';
// Locations this user may see and change. Checked on every request, not only hidden in the page.
$allowed   = $isAdmin ? array_map('intval', array_column($locations, 'location_id')) : [(int)$me['location_id']];

$filters = pick_filters($_GET);
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$hl = $flash['hl'] ?? [];

$reopen = null;     // a dialog to open again with the posted values and the error messages

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        http_response_code(400);
        echo 'Invalid request. Go back, reload the page and try again.';
        exit;
    }
    $action  = (string)($_POST['action'] ?? '');
    $toSales = with_tab($filters, 'sales');
    $toAdj   = with_tab($filters, 'adj');

    // Staff forms never send a location (it is always their own). A location in a staff request was added
    // by hand, so the request is refused and logged instead of being quietly moved to their location.
    $postedLoc = $_POST['location_id'] ?? null;
    $foreignLoc = $postedLoc !== null
        && (!is_string($postedLoc) || ($postedLoc !== '' && $postedLoc !== (string)$me['location_id']));
    if (!$isAdmin && $foreignLoc) {
        log_denied($me, $action . ' at location ' . (is_string($postedLoc) ? substr($postedLoc, 0, 20) : '(not text)'));
        flash_and_go('error', 'Access denied: you can only record sales and adjustments at '
            . loc_short($locById, (int)$me['location_id']) . '.', $action === 'sale_create' ? $toSales : $toAdj);
    }

    // ---------- Sale: add or edit (the triggers on sale_items take the units out of stock) ----------
    if ($action === 'sale_create' || $action === 'sale_update') {
        $editing  = null;
        $fixedLoc = null;
        $old      = [];           // product_id => ['qty', 'price'] already on the sale
        if ($action === 'sale_update') {
            $sale = find_sale($pdo, (int)($_POST['sale_id'] ?? 0), $allowed);
            if ($sale === null) {
                $msg = not_found_msg($pdo, $me, 'sale', (int)($_POST['sale_id'] ?? 0), 'edit');
                flash_and_go('error', $msg, $toSales);
            }
            $editing  = (int)$sale['sale_id'];
            $fixedLoc = (int)$sale['location_id'];       // the location of a sale cannot change
            $st = $pdo->prepare('SELECT product_id, quantity, unit_price FROM sale_items WHERE sale_id = ?');
            $st->execute([$editing]);
            foreach ($st as $r) {
                $old[(int)$r['product_id']] = ['qty' => (int)$r['quantity'], 'price' => (float)$r['unit_price']];
            }
        }
        [$errors, $v] = validate_sale($pdo, $_POST, $allowed, $fixedLoc, array_keys($old), $today);

        if (!$errors) {
            try {
                $pdo->beginTransaction();
                $new    = $v['items'];                     // product_id => qty
                $oldQty = array_map(fn($o) => $o['qty'], $old);
                $skus   = sku_map($pdo);
                $stock  = lock_stock($pdo, $v['location_id'], array_merge(array_keys($new), array_keys($old)));
                $m = check_sale_stock($stock, $new, $oldQty, $skus, loc_short($locById, $v['location_id']));
                if ($m !== null) {
                    $pdo->rollBack();
                    $errors['items'] = $m;
                } else {
                    // price per pack at the time of sale: a line already on the sale keeps its price,
                    // a new line uses today's price
                    $prices = $pdo->query('SELECT product_id, selling_price FROM products')->fetchAll();
                    $price  = array_map('floatval', array_column($prices, 'selling_price', 'product_id'));
                    if ($editing === null) {
                        $pdo->prepare('INSERT INTO sales (location_id, sale_date, recorded_by) VALUES (?,?,?)')
                            ->execute([$v['location_id'], $v['sale_date'], $me['user_id']]);
                        $id = (int)$pdo->lastInsertId();
                    } else {
                        $id = $editing;
                        $pdo->prepare('UPDATE sales SET sale_date = ? WHERE sale_id = ?')
                            ->execute([$v['sale_date'], $id]);
                        // lines removed first, so their units are back on the shelf before the others are taken
                        $delSt = $pdo->prepare('DELETE FROM sale_items WHERE sale_id = ? AND product_id = ?');
                        foreach ($old as $pid => $o) {
                            if (!isset($new[$pid])) {
                                $delSt->execute([$id, $pid]);
                            }
                        }
                    }
                    $ins = $pdo->prepare(
                        'INSERT INTO sale_items (sale_id, product_id, quantity, unit_price) VALUES (?,?,?,?)'
                    );
                    $upd = $pdo->prepare('UPDATE sale_items SET quantity = ? WHERE sale_id = ? AND product_id = ?');
                    // lines that give units back go first, then the lines that take more
                    uksort($new, fn($a, $b) => ($new[$a] - ($oldQty[$a] ?? 0)) <=> ($new[$b] - ($oldQty[$b] ?? 0)));
                    foreach ($new as $pid => $q) {
                        if (isset($old[$pid])) {
                            if ($q !== $old[$pid]['qty']) {
                                $upd->execute([$q, $id, $pid]);
                            }
                        } else {
                            $ins->execute([$id, $pid, $q, $price[$pid] ?? 0]);
                        }
                    }
                    $pdo->commit();

                    // net stock change per product: old quantity goes back, new quantity comes out
                    $delta = [];
                    foreach ($new as $pid => $q) {
                        $delta[$pid] = ($oldQty[$pid] ?? 0) - $q;
                    }
                    foreach ($oldQty as $pid => $q) {
                        if (!isset($new[$pid])) {
                            $delta[$pid] = $q;
                        }
                    }
                    ksort($delta);
                    $code = doc_code('SAL', $id);
                    $hlRows = [$code];
                    foreach ($delta as $pid => $d) {
                        if ($d !== 0) {
                            $hlRows[] = $v['location_id'] . ':' . $pid;
                        }
                    }
                    $txt = stock_text($delta, $skus);
                    flash_and_go(
                        'ok',
                        'Sale ' . $code . ($editing === null ? ' saved' : ' updated')
                            . ' at ' . loc_short($locById, $v['location_id'])
                            . ($txt !== '' ? '. Stock: ' . $txt : '. Stock unchanged'),
                        $toSales,
                        $hlRows
                    );
                }
            } catch (PDOException $ex) {
                rollback_quietly($pdo);
                if (($m = trigger_msg($ex, 'Stock would drop below 0.')) !== null) {
                    $errors['items'] = $m;
                } else {
                    // e.g. the connection was lost: nothing was committed. Show the form again with what was typed.
                    error_log('IPTB-LSMS sale save error: ' . $ex->getMessage());
                    $pdo = reconnect_or_retry('sale', $toSales);
                    $errors['form'] = 'The sale could not be saved. Try again.';
                }
            }
        }
        $reopen = ['dlg' => 'dSale', 'values' => old_input($_POST), 'errors' => $errors];
    }

    // ---------- Sale: delete (its units go back to stock) ----------
    if ($action === 'sale_delete') {
        $sale = find_sale($pdo, (int)($_POST['sale_id'] ?? 0), $allowed);
        if ($sale === null) {
            flash_and_go('error', not_found_msg($pdo, $me, 'sale', (int)($_POST['sale_id'] ?? 0), 'delete'), $toSales);
        }
        $id   = (int)$sale['sale_id'];
        $loc  = (int)$sale['location_id'];
        $code = doc_code('SAL', $id);
        try {
            $pdo->beginTransaction();
            $st = $pdo->prepare('SELECT product_id, quantity FROM sale_items WHERE sale_id = ? ORDER BY product_id');
            $st->execute([$id]);
            $delta = array_map('intval', array_column($st->fetchAll(), 'quantity', 'product_id'));
            // the lines are deleted one by one so trg_si_ad returns each to stock, then the empty sale is removed
            $pdo->prepare('DELETE FROM sale_items WHERE sale_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM sales WHERE sale_id = ?')->execute([$id]);
            $pdo->commit();

            $hlRows = [];
            foreach ($delta as $pid => $d) {
                $hlRows[] = $loc . ':' . $pid;
            }
            $txt = stock_text($delta, sku_map($pdo));
            $msg = 'Sale ' . $code . ' deleted' . ($txt !== '' ? '. Stock: ' . $txt : '');
            flash_and_go('ok', $msg, $toSales, $hlRows);
        } catch (PDOException $ex) {
            rollback_quietly($pdo);
            error_log('IPTB-LSMS sale delete error: ' . $ex->getMessage());
            flash_and_go('error', $code . ' could not be deleted. Try again.', $toSales);
        }
    }

    // ---------- Damaged / expired: record a write-off ----------
    if ($action === 'adj_create') {
        [$errors, $v] = validate_writeoff($pdo, $_POST, $allowed, $today);
        if (!$errors) {
            try {
                $pdo->beginTransaction();
                $have = lock_stock($pdo, $v['location_id'], [$v['product_id']])[$v['product_id']];
                if ($v['qty'] > $have) {
                    $pdo->rollBack();
                    $errors['qty'] = 'Only ' . units_text($have) . ' of ' . $v['sku'] . ' '
                        . ($have === 1 ? 'is' : 'are') . ' in stock at '
                        . loc_short($locById, $v['location_id']) . '. Reduce the quantity.';
                } else {
                    // trg_adj_bi stores the quantity as a negative change and trg_adj_ai takes it out of stock
                    $pdo->prepare(
                        'INSERT INTO stock_adjustments (location_id, product_id, adjustment_date, adjustment_type,
                                                        quantity_change, note, adjusted_by)
                         VALUES (?,?,?,?,?,?,?)'
                    )->execute([
                        $v['location_id'], $v['product_id'], $v['adj_date'], $v['reason'],
                        -$v['qty'], $v['note'], $me['user_id'],
                    ]);
                    $id = (int)$pdo->lastInsertId();
                    $pdo->commit();
                    $code = doc_code('ADJ', $id);
                    $msg = $code . ' saved (' . ADJ_TYPES[$v['reason']] . ', ' . loc_short($locById, $v['location_id'])
                        . '). Stock: ' . $v['sku'] . ' ' . signed(-$v['qty']);
                    flash_and_go('ok', $msg, $toAdj, [$code, $v['location_id'] . ':' . $v['product_id']]);
                }
            } catch (PDOException $ex) {
                rollback_quietly($pdo);
                if (($m = trigger_msg($ex, 'Stock would drop below 0.')) !== null) {
                    $errors['qty'] = $m;
                } else {
                    error_log('IPTB-LSMS adjustment save error: ' . $ex->getMessage());
                    $pdo = reconnect_or_retry('adjustment', $toAdj);
                    $errors['form'] = 'The adjustment could not be saved. Try again.';
                }
            }
        }
        $reopen = ['dlg' => 'dAdj', 'values' => old_input($_POST), 'errors' => $errors];
    }

    // ---------- Damaged / expired: delete (the units go back to stock). Count variances are kept. ----------
    if ($action === 'adj_delete') {
        $adj = find_adj($pdo, (int)($_POST['adjustment_id'] ?? 0), $allowed);
        if ($adj === null) {
            $msg = not_found_msg($pdo, $me, 'adj', (int)($_POST['adjustment_id'] ?? 0), 'delete');
            flash_and_go('error', $msg, $toAdj);
        }
        $code = doc_code('ADJ', (int)$adj['adjustment_id']);
        if ($adj['adjustment_type'] === 'count') {
            $msg = 'Count variances cannot be deleted. Enter a new physical count to correct the balance.';
            flash_and_go('error', $msg, $toAdj);
        }
        try {
            // trg_adj_ad returns the units
            $pdo->prepare('DELETE FROM stock_adjustments WHERE adjustment_id = ?')->execute([$adj['adjustment_id']]);
            $pid = (int)$adj['product_id'];
            $msg = $code . ' deleted. Stock: ' . stock_text([$pid => -(int)$adj['quantity_change']], sku_map($pdo));
            flash_and_go('ok', $msg, $toAdj, [$adj['location_id'] . ':' . $pid]);
        } catch (PDOException $ex) {
            if (($m = trigger_msg($ex, 'Cannot delete the adjustment.')) !== null) {
                flash_and_go('error', $m, $toAdj);
            }
            error_log('IPTB-LSMS adjustment delete error: ' . $ex->getMessage());
            flash_and_go('error', $code . ' could not be deleted. Try again.', $toAdj);
        }
    }

    // ---------- Physical count: record a count variance for every product that differs ----------
    if ($action === 'count_confirm') {
        [$errors, $v] = validate_count($pdo, $_POST, $allowed, $today);
        if (!$errors) {
            try {
                $pdo->beginTransaction();
                $skus  = sku_map($pdo);
                $stock = lock_stock($pdo, $v['location_id'], array_keys($v['lines']));
                [$msgs, $bad] = check_count_lines($v['lines'], $stock, $skus);
                if ($msgs) {
                    $pdo->rollBack();
                    $errors['items'] = $msgs;
                    $errors['bad']   = $bad;
                } else {
                    // trg_adj_bi saves the system balance and the variance; trg_adj_ai sets the stock to the count
                    $ins = $pdo->prepare(
                        "INSERT INTO stock_adjustments (location_id, product_id, adjustment_date, adjustment_type,
                                                        physical_count, note, adjusted_by)
                         VALUES (?,?,?,'count',?,?,?)"
                    );
                    $delta  = [];
                    $hlRows = [];
                    foreach ($v['lines'] as $pid => $l) {
                        $d = $l['count'] - $stock[$pid];
                        if ($d === 0) {
                            continue;                        // matches the system balance: nothing to record
                        }
                        $ins->execute(
                            [$v['location_id'], $pid, $v['count_date'], $l['count'], $l['remark'], $me['user_id']]
                        );
                        $delta[$pid] = $d;
                        $hlRows[] = doc_code('ADJ', (int)$pdo->lastInsertId());
                        $hlRows[] = $v['location_id'] . ':' . $pid;
                    }
                    $pdo->commit();
                    $where = loc_short($locById, $v['location_id']);
                    $n = count($v['lines']);
                    $msg = 'Count at ' . $where . ' confirmed. ';
                    if ($delta) {
                        $msg .= count($delta) . ' product' . (count($delta) === 1 ? '' : 's')
                            . ' adjusted: ' . stock_text($delta, $skus);
                    } else {
                        $msg .= ($n === 1 ? 'The counted product matches' : 'All ' . $n . ' counted products match')
                            . ' the system balance.';
                    }
                    flash_and_go('ok', $msg, $toAdj, $hlRows);
                }
            } catch (PDOException $ex) {
                rollback_quietly($pdo);
                if (($m = trigger_msg($ex, 'The count could not be saved.')) !== null) {
                    $errors['items'] = [$m];
                } else {
                    error_log('IPTB-LSMS count save error: ' . $ex->getMessage());
                    $pdo = reconnect_or_retry('count', $toAdj);
                    $errors['items'] = ['The count could not be saved. Try again.'];
                }
            }
        }
        $reopen = ['dlg' => 'count', 'values' => old_input($_POST), 'errors' => $errors];
    }
}

// ---------- Read: sales, adjustments and stock for the locations in view ----------
$codes = array_column($locations, 'location_code');
// staff always see only their own location; asking for another one in the address is refused and logged
if (!$isAdmin && isset($filters['loc']) && $filters['loc'] !== (string)$me['location_code']) {
    log_denied($me, 'view location ' . substr($filters['loc'], 0, 20) . ' with ?loc=');
    $flash ??= [
        'type' => 'error',
        'msg'  => 'Access denied: you can only see ' . loc_short($locById, (int)$me['location_id']) . '.',
    ];
}

// ?sale=12 in the address opens that sale's invoice. A sale of another location is refused and logged.
$viewSale = null;
if (isset($_GET['sale'])) {
    $sid = is_string($_GET['sale']) && preg_match('/^\d{1,9}$/', $_GET['sale']) ? (int)$_GET['sale'] : 0;
    if ($sid > 0 && find_sale($pdo, $sid, $allowed) !== null) {
        $viewSale = $sid;
    } else {
        $flash ??= ['type' => 'error', 'msg' => not_found_msg($pdo, $me, 'sale', $sid, 'view', true)];
    }
}
$loc   = $isAdmin && isset($filters['loc']) && in_array($filters['loc'], $codes, true) ? $filters['loc'] : '';
$scope = $loc !== '' ? [(int)array_column($locations, 'location_id', 'location_code')[$loc]] : $allowed;
$many  = count($scope) > 1;          // show the Location column
$in    = marks($scope);

$allProducts = $pdo->query('SELECT * FROM products ORDER BY product_id')->fetchAll();
$prodById    = array_column($allProducts, null, 'product_id');
$products    = array_values(array_filter($allProducts, fn($p) => (int)$p['is_active'] === 1));

$tab = ($filters['tab'] ?? '') === 'adj' ? 'adj' : 'sales';
if ($reopen !== null) {
    $tab = $reopen['dlg'] === 'dSale' ? 'sales' : 'adj';
}

// sales filters
$q     = isset($filters['q']) ? trim($filters['q']) : '';
$fProd = (int)($filters['prod'] ?? 0);
$from  = valid_date($filters['from'] ?? '') ? $filters['from'] : '';
$to    = valid_date($filters['to'] ?? '') ? $filters['to'] : '';
$badRange = $from !== '' && $to !== '' && $from > $to;
// adjustment filters
$q2    = isset($filters['q2']) ? trim($filters['q2']) : '';
$fType = isset(ADJ_TYPES[$filters['type'] ?? '']) ? $filters['type'] : '';

$st = $pdo->prepare(
    "SELECT s.sale_id, s.location_id, s.sale_date, l.location_code
         FROM sales s JOIN locations l ON l.location_id = s.location_id
        WHERE s.location_id IN ($in)
        ORDER BY s.sale_date DESC, s.sale_id DESC"
);
$st->execute($scope);
$sales = $st->fetchAll();
$sLines = [];
$st = $pdo->prepare(
    "SELECT i.sale_id, i.product_id, i.quantity, i.unit_price
       FROM sale_items i JOIN sales s ON s.sale_id = i.sale_id
      WHERE s.location_id IN ($in) ORDER BY i.sale_item_id"
);
$st->execute($scope);
foreach ($st as $r) {
    $sLines[(int)$r['sale_id']][] = [
        'product_id' => (int)$r['product_id'],
        'qty'        => (int)$r['quantity'],
        'price'      => (float)$r['unit_price'],
    ];
}
foreach ($sales as &$s) {
    $s['code']  = doc_code('SAL', (int)$s['sale_id']);
    $s['items'] = $sLines[(int)$s['sale_id']] ?? [];
    $s['units'] = array_sum(array_column($s['items'], 'qty'));
    $s['total'] = array_sum(array_map(fn($i) => $i['qty'] * $i['price'], $s['items']));
}
unset($s);

$st = $pdo->prepare(
    "SELECT a.adjustment_id, a.location_id, a.product_id, a.adjustment_date, a.adjustment_type,
                    a.system_count, a.physical_count, a.quantity_change, a.note, l.location_code
         FROM stock_adjustments a JOIN locations l ON l.location_id = a.location_id
        WHERE a.location_id IN ($in)
        ORDER BY a.adjustment_date DESC, a.adjustment_id DESC"
);
$st->execute($scope);
$adjs = $st->fetchAll();
foreach ($adjs as &$a) {
    $a['code'] = doc_code('ADJ', (int)$a['adjustment_id']);
    $a['p']    = $prodById[(int)$a['product_id']];
}
unset($a);

// summary boxes cover every record in view, not only the filtered rows
$sUnits = array_sum(array_column($sales, 'units'));
$sValue = array_sum(array_column($sales, 'total'));
$aLost  = 0;
$aNet   = 0;
foreach ($adjs as $a) {
    if ($a['adjustment_type'] === 'count') {
        $aNet += (int)$a['quantity_change'];
    } else {
        $aLost -= (int)$a['quantity_change'];
    }
}

$saleList = $badRange ? [] : array_values(array_filter($sales, function ($s) use ($q, $fProd, $from, $to, $prodById) {
    $pids = array_column($s['items'], 'product_id');
    if ($fProd !== 0 && !in_array($fProd, $pids, true)) {
        return false;
    }
    if (($from !== '' && $s['sale_date'] < $from) || ($to !== '' && $s['sale_date'] > $to)) {
        return false;
    }
    if ($q === '') {
        return true;
    }
    $hay = $s['code'];
    foreach ($pids as $pid) {
        $hay .= ' ' . $prodById[$pid]['sku'] . ' ' . pname($prodById[$pid]);
    }
    return stripos($hay, $q) !== false;
}));
$adjList = array_values(array_filter($adjs, function ($a) use ($q2, $fType) {
    if ($fType !== '' && $a['adjustment_type'] !== $fType) {
        return false;
    }
    $text = $a['code'] . ' ' . $a['p']['sku'] . ' ' . pname($a['p']) . ' ' . $a['note'];
    return $q2 === '' || stripos($text, $q2) !== false;
}));

// stock of every product at every location this user may use (the forms show it); the table shows the locations in view
$stockQty = [];
$st = $pdo->prepare(
    'SELECT location_id, product_id, current_stock FROM location_stock WHERE location_id IN (' . marks($allowed) . ')'
);
$st->execute($allowed);
foreach ($st as $r) {
    $stockQty[(int)$r['location_id']][(int)$r['product_id']] = (int)$r['current_stock'];
}
$LABEL = ['ok' => 'In stock', 'low' => 'Low stock', 'out' => 'Out of stock'];
$BADGE = ['ok' => 'in', 'low' => 'lo', 'out' => 'no'];
$TYPE_BADGE = ['damaged' => 'no', 'expired' => 'lo', 'count' => 'cv'];
$stockRows = [];
foreach ($scope as $lid) {
    foreach ($products as $p) {
        $n = $stockQty[$lid][(int)$p['product_id']] ?? 0;
        $stockRows[] = ['loc' => $lid, 'p' => $p, 'qty' => $n, 'status' => stock_status($n, (int)$p['min_stock'])];
    }
}

// Data used by the dialogs (invoice, edit, delete, count). Built from the same rows as the tables.
$canPickLoc = count($allowed) > 1;     // admin chooses the location of a new record
$js = [
    'today'    => $today,
    'noteMax'  => NOTE_MAX,
    'myLoc'    => $canPickLoc ? 0 : $allowed[0],
    'defLoc'   => $canPickLoc && count($scope) === 1 ? $scope[0] : 0,   // admin filtered to one location
    'locs'     => [],
    'products' => [],
    'order'    => array_map(fn($p) => (int)$p['product_id'], $products),   // active products, for the count sheet
    'sales'    => [],
    'adjs'     => [],
    'stock'    => [],
    'reopen'   => $reopen,
    'view'     => $viewSale,      // ?sale=ID: open this invoice
];
foreach ($locations as $l) {
    $js['locs'][(int)$l['location_id']] = [
        'code' => $l['location_code'], 'name' => $l['location_name'], 'addr' => (string)$l['address'],
        'short' => SHORT_NAMES[$l['location_code']] ?? $l['location_code'],
    ];
}
foreach ($allProducts as $p) {
    $js['products'][(int)$p['product_id']] = [
        'sku'   => $p['sku'],
        'name'  => pname($p),
        'grade' => $p['viscosity_grade'],
        'pack'  => pack_label($p['pack_size']),
        'price' => (float)$p['selling_price'],
    ];
}
foreach ($sales as $s) {
    $js['sales'][(int)$s['sale_id']] = [
        'code' => $s['code'], 'date' => $s['sale_date'], 'loc' => (int)$s['location_id'], 'items' => $s['items'],
    ];
}
foreach ($adjs as $a) {
    $js['adjs'][(int)$a['adjustment_id']] = [
        'code' => $a['code'], 'date' => $a['adjustment_date'], 'loc' => (int)$a['location_id'],
        'type' => $a['adjustment_type'],
        'product_id' => (int)$a['product_id'], 'qty' => (int)$a['quantity_change'],
    ];
}
foreach ($allowed as $lid) {
    $js['stock'][$lid] = (object)($stockQty[$lid] ?? []);
}
$js['locs']     = (object)$js['locs'];
$js['products'] = (object)$js['products'];
$js['sales']    = (object)$js['sales'];
$js['adjs']     = (object)$js['adjs'];
$js['stock']    = (object)$js['stock'];
$formQuery = page_url($filters);
$clearSales = page_url(array_diff_key($filters, array_flip(['q', 'prod', 'from', 'to'])));
$clearAdj   = page_url(array_diff_key($filters, array_flip(['q2', 'type'])));
$cols = $many ? 7 : 6;
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>IPTB-LSMS · Sales and Stock Adjustment</title>
  <?= session_bridge_script($me, $nonce) ?>
  <script src="../lsms.js" nonce="<?= e($nonce) ?>"></script>
  <style nonce="<?= e($nonce) ?>">
    :root{--red:#d4161c;--red-d:#a80f14;--yel:#f5c400;--ink:#17202a;--mut:#5c6670;--line:#dfe3e8;--bg:#f6f7f9;--ok:#1d7a3e;--okb:#e1f4e7;--lo:#8a5a00;--lob:#fdf0cc;--no:#b3261e;--nob:#fde4e2;--cv:#1a4fa0;--cvb:#e3ecfb}
    *{box-sizing:border-box}
    body{margin:0;font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;color:var(--ink);background:#fff;line-height:1.45}
    header{padding:10px 0;border-bottom:5px solid var(--red);box-shadow:0 5px 0 var(--yel);margin-bottom:5px}
    .hin{padding:0 28px;display:flex;gap:14px;align-items:center}
    [hidden]{display:none!important}
    .logo-img{height:56px;width:auto;display:block}
    header h2{margin:0;font-size:17px;line-height:1.3}header p{margin:2px 0 0;color:var(--mut);font-size:13.5px}
    main{max-width:1360px;margin:0 auto;padding:30px clamp(16px,5vw,64px) 60px}
    h1{margin:0 0 6px;font-size:30px}h3{margin:44px 0 6px;font-size:21px}
    .lead{max-width:640px;color:var(--mut);margin:0 0 20px}
    .tabs{display:flex;gap:6px;border-bottom:1px solid var(--line);margin:0 0 22px;overflow-x:auto}
    .tab{background:none;border:0;border-bottom:3px solid transparent;margin-bottom:-1px;padding:10px 14px;font-weight:600;color:var(--mut);white-space:nowrap}
    .tab:hover{color:var(--ink)}
    .tab[aria-selected="true"]{color:var(--ink);border-bottom-color:var(--red)}
    .stats{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:22px}
    .stat{border:1px solid var(--line);border-left:4px solid var(--yel);border-radius:4px;padding:10px 20px 10px 14px;min-width:138px}
    .stat b{display:block;font-size:26px}.stat span{color:var(--mut);font-size:14px}
    .bar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;align-items:center}
    .bar label{display:flex;align-items:center;gap:6px;font-size:14px;color:var(--mut)}
    input,select{font:inherit;padding:9px 11px;border:1px solid #c7cdd4;border-radius:4px;background:#fff;color:var(--ink)}
    input[readonly]{background:var(--bg)}
    #q,#q2{flex:1 1 260px}
    button{font:inherit;cursor:pointer}
    .btn{background:var(--red);color:#fff;border:0;border-radius:4px;padding:9px 18px;font-weight:600}
    .btn:hover{background:var(--red-d)}
    .btn.sec{background:#fff;color:var(--ink);border:1px solid #c7cdd4}.btn.sec:hover{background:var(--bg)}
    .btn:disabled{opacity:.45;cursor:not-allowed}
    .ib{width:38px;height:38px;border-radius:50%;border:1px solid var(--line);background:#fff;font-size:16px;margin-right:8px;padding:0;line-height:1}
    .ib:hover{background:var(--bg)}.ib.d{background:var(--nob);border-color:#f0b4b0}.ib.d:hover{background:#fbd3cf}
    .ib:disabled{opacity:.35;cursor:not-allowed}
    .pimg img{max-width:100%;max-height:100%;object-fit:contain}
    .cnt-opts{display:flex;gap:12px;flex-wrap:wrap}
    .w860{min-width:860px}.w900{min-width:900px}.w1180{min-width:1180px}
    .mt0{margin-top:0}.mt28{margin-top:28px}
    .pimg{width:50px;height:50px;border:1px solid var(--line);border-radius:6px;display:flex;align-items:center;justify-content:center;background:#fff}
    :focus-visible{outline:3px solid #1a5fd0;outline-offset:2px}
    .wrap{overflow-x:auto;border:1px solid var(--line);border-radius:6px}
    table{width:100%;border-collapse:collapse;min-width:760px}
    th{background:var(--bg);text-align:left;font-size:14px;padding:12px 14px;border-bottom:1px solid var(--line);white-space:nowrap}
    td{padding:13px 14px;border-bottom:1px solid var(--line);font-size:15px;vertical-align:middle}
    tr:last-child td{border-bottom:0}
    .n{text-align:right}th.n{text-align:right}
    .sub{display:block;color:var(--mut);font-size:13px}
    .nw{white-space:nowrap}
    .badge{display:inline-flex;align-items:center;font-size:12px;font-weight:600;padding:3px 10px;border-radius:12px;white-space:nowrap}
    .dot{width:8px;height:8px;border-radius:50%;margin-right:6px;background:currentColor}
    .in .dot{background:#22a553}.lo .dot{background:#f5b700}.no .dot{background:#d92d20}
    .in{background:var(--okb);color:var(--ok)}.lo{background:var(--lob);color:var(--lo)}.no{background:var(--nob);color:var(--no)}.cv{background:var(--cvb);color:var(--cv)}
    .chip{display:inline-block;background:var(--bg);border:1px solid var(--line);border-radius:4px;padding:1px 7px;font-size:13px;margin:2px 4px 2px 0;white-space:nowrap}
    .neg{color:var(--no);font-weight:700}.pos{color:var(--ok);font-weight:700}
    .cnt{color:var(--mut);font-size:13px;margin:8px 2px 0}
    .empty{padding:34px;text-align:center;color:var(--mut)}
    @keyframes fl{from{background:#fff3b0}to{background:transparent}}
    .flash td{animation:fl 1.6s ease-out}
    dialog{border:0;border-radius:8px;padding:0;width:min(720px,94vw);box-shadow:0 12px 50px rgba(0,0,0,.3)}
    dialog.wide{width:min(860px,96vw)}
    dialog::backdrop{background:rgba(23,32,42,.5)}
    .dh{padding:16px 22px;border-bottom:1px solid var(--line);font-weight:700;font-size:18px}
    .db{padding:18px 22px;max-height:68vh;overflow:auto}
    .df{padding:14px 22px;border-top:1px solid var(--line);display:flex;justify-content:flex-end;gap:10px;background:var(--bg)}
    .g{display:grid;grid-template-columns:1fr 1fr;gap:12px 14px}
    .g label{display:flex;flex-direction:column;gap:4px;font-size:14px;font-weight:600}
    .g .full{grid-column:1/-1}
    .g .ro{font-weight:400;padding:9px 0}
    .ln{display:grid;grid-template-columns:minmax(0,1fr) 70px 96px 84px 30px;gap:8px;align-items:center;margin-bottom:8px}
    .ln select{width:100%;min-width:0}
    .ln span.t{text-align:right;font-size:14px}
    .ln .x{border:0;background:none;color:var(--red);font-size:20px}
    .lhd{font-size:12px;color:var(--mut);margin-bottom:4px}
    .lh{font-size:13px;color:var(--mut);margin:14px 0 6px;display:flex;justify-content:space-between;align-items:center}
    .err{color:var(--no);font-size:14px;margin-top:10px;min-height:20px;font-weight:600}
    .err ul{margin:0;padding-left:20px}
    .ferr{color:var(--no);font-size:13px;font-weight:400;min-height:1.1em}
    .bad{border-color:var(--no)!important;background:#fff6f5!important}
    .note{font-size:13px;color:var(--mut);margin-top:10px}
    .tot{text-align:right;font-weight:700;margin-top:6px}
    .panel{border:1px solid var(--line);border-top:4px solid var(--red);border-radius:6px;padding:18px 20px;margin-bottom:10px}
    .ph{display:flex;justify-content:space-between;gap:14px;flex-wrap:wrap;align-items:flex-end}
    .ph h3{margin:0 0 4px}.ph .lead{margin:0}
    .ph label{display:flex;flex-direction:column;gap:4px;font-size:14px;font-weight:600}
    .formula{background:var(--bg);border-radius:4px;padding:8px 12px;font-size:13px;color:var(--mut);margin:14px 0}
    .ci{width:96px;text-align:right}
    .ri{width:100%;min-width:230px}
    tr.var td{background:#fff8d6}
    .pf{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-top:14px;font-size:14px}
    .pf div{display:flex;gap:10px}
    .top{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap}
    .locsel{display:flex;flex-direction:column;gap:4px;font-size:14px;font-weight:600;min-width:260px}
    .locpill{display:inline-block;background:var(--bg);border:1px solid var(--line);border-left:4px solid var(--red);border-radius:4px;padding:8px 14px;font-size:14px}
    .locpill small{display:block;color:var(--mut);font-size:12px}
    a.clear{color:var(--red);align-self:center;font-size:14px}
    #toast{position:fixed;bottom:22px;left:50%;transform:translateX(-50%);background:var(--ink);color:#fff;padding:11px 20px;border-radius:6px;font-size:14px;opacity:0;pointer-events:none;transition:opacity .2s;max-width:92vw;text-align:center}
    #toast.on{opacity:1}
    #toast.error{background:var(--no)}
    @media(max-width:860px){.hin{padding:0 16px;gap:12px}.logo-img{height:42px}}
    @media(max-width:620px){main{padding:22px 14px}.g{grid-template-columns:1fr}.ln{grid-template-columns:minmax(0,1fr) 60px 80px}.ln span.t,.ln .x{grid-row:2}.lhd{display:none}.locsel{min-width:0;width:100%}}
    @media (prefers-reduced-motion:reduce){#toast{transition:none}.flash td{animation:none}}
  </style>
</head>

<body>
  <header>
    <div class="hin">
      <img class="logo-img" src="../images/buraqoil-logo.png" alt="Buraqoil - Stesen Komuniti Anda">
      <div>
        <h2>Lubricant Stock Management System</h2>
        <p>IPTB Sdn Bhd, Module 3: Sales and Stock Adjustment</p>
      </div>
    </div>
  </header>

  <!-- one GET form for every list filter; the controls below join it with form="ff" -->
  <form id="ff" method="get" action="sales-adjustment.php" role="search">
    <input type="hidden" name="tab" id="tabIn" value="<?= $tab === 'adj' ? 'adj' : '' ?>">
  </form>

  <main>
    <div class="top">
      <div>
        <h1>Sales and stock adjustment</h1>
        <p class="lead">Record daily lubricant sales, damaged or expired items and physical counts. Every change updates the stock balance automatically.</p>
      </div>
      <div>
        <?php if ($isAdmin): ?>
          <label class="locsel">Location
            <select name="loc" form="ff" data-autosubmit>
              <option value="">All locations</option>
              <?php foreach ($locations as $l): ?>
                <option value="<?= e($l['location_code']) ?>" <?= $loc === $l['location_code'] ? ' selected' : '' ?>><?= e($l['location_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
        <?php else: ?>
          <div class="locpill"><small>Your location</small><b><?= e($me['location_name']) ?></b></div>
        <?php endif; ?>
      </div>
    </div>

    <div class="tabs" role="tablist">
      <button class="tab" type="button" id="tS" role="tab" aria-selected="<?= $tab === 'sales' ? 'true' : 'false' ?>" aria-controls="pS">Sales records</button>
      <button class="tab" type="button" id="tA" role="tab" aria-selected="<?= $tab === 'adj' ? 'true' : 'false' ?>" aria-controls="pA">Stock adjustment and variance</button>
    </div>

    <!-- ---------- Sales records ---------- -->
    <section id="pS" role="tabpanel" aria-labelledby="tS" <?= $tab === 'sales' ? '' : 'hidden' ?>>
      <div class="stats" aria-label="Sales summary">
        <div class="stat"><b><?= count($sales) ?></b><span>Sales</span></div>
        <div class="stat"><b><?= $sUnits ?></b><span>Units sold</span></div>
        <div class="stat"><b>RM <?= money($sValue) ?></b><span>Sales value</span></div>
      </div>
      <div class="bar">
        <input id="q" name="q" form="ff" type="search" value="<?= e($q) ?>" maxlength="100" placeholder="Search sale ID, SKU or product" aria-label="Search sales">
        <select name="prod" form="ff" aria-label="Filter by product" data-autosubmit>
          <option value="">All products</option>
          <?php foreach ($allProducts as $p): ?>
            <option value="<?= (int)$p['product_id'] ?>" <?= $fProd === (int)$p['product_id'] ? ' selected' : '' ?>><?= e(plabel($p)) ?></option>
          <?php endforeach; ?>
        </select>
        <label>From <input name="from" form="ff" type="date" value="<?= e($from) ?>" max="<?= e($today) ?>" aria-label="From date" data-autosubmit></label>
        <label>to <input name="to" form="ff" type="date" value="<?= e($to) ?>" max="<?= e($today) ?>" aria-label="To date" data-autosubmit></label>
        <button class="btn sec" type="submit" form="ff">Search</button>
        <button class="btn" type="button" id="addSale">Add sale</button>
        <?php if ($q !== '' || $fProd || $from !== '' || $to !== ''): ?><a class="clear" href="<?= e($clearSales) ?>">Clear filters</a><?php endif; ?>
      </div>
      <div class="wrap">
        <table>
          <thead>
            <tr>
              <th>Sale</th>
              <th>Date</th>
              <?php if ($many): ?><th>Location</th><?php endif; ?>
              <th>Products sold</th>
              <th class="n">Units</th>
              <th class="n">Total (RM)</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody id="tb">
            <?php foreach ($saleList as $s): ?>
              <tr class="<?= in_array($s['code'], $hl, true) ? 'flash' : '' ?>">
                <td><b><?= e($s['code']) ?></b></td>
                <td><?= e(dmy($s['sale_date'])) ?></td>
                <?php if ($many): ?><td><?= e(SHORT_NAMES[$s['location_code']] ?? $s['location_code']) ?></td><?php endif; ?>
                <td><?php foreach ($s['items'] as $i): ?><span class="chip"><?= e($prodById[$i['product_id']]['sku']) ?> &times;<?= $i['qty'] ?></span><?php endforeach; ?></td>
                <td class="n"><?= $s['units'] ?></td>
                <td class="n"><?= money($s['total']) ?></td>
                <td class="nw">
                  <button type="button" class="ib" data-a="v" data-id="<?= (int)$s['sale_id'] ?>" title="View invoice" aria-label="View invoice <?= e($s['code']) ?>">🧾</button>
                  <button type="button" class="ib" data-a="e" data-id="<?= (int)$s['sale_id'] ?>" title="Edit" aria-label="Edit <?= e($s['code']) ?>">✏️</button>
                  <button type="button" class="ib d" data-a="d" data-id="<?= (int)$s['sale_id'] ?>" title="Delete" aria-label="Delete <?= e($s['code']) ?>">🗑️</button>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$saleList): ?>
              <tr><td colspan="<?= $cols ?>" class="empty"><?= $badRange ? 'The From date cannot be after the To date.' : ($sales ? 'No sales match your search. Clear the filters or add a new sale.' : 'No sales yet. Select "Add sale" to record one.') ?></td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
      <p class="cnt">Showing <?= count($saleList) ?> of <?= count($sales) ?> sale<?= count($sales) === 1 ? '' : 's' ?></p>
    </section>

    <!-- ---------- Stock adjustment and variance ---------- -->
    <section id="pA" role="tabpanel" aria-labelledby="tA" <?= $tab === 'adj' ? '' : 'hidden' ?>>
      <div class="stats" aria-label="Adjustment summary">
        <div class="stat"><b><?= count($adjs) ?></b><span>Adjustments</span></div>
        <div class="stat"><b><?= $aLost ?></b><span>Units damaged / expired</span></div>
        <div class="stat"><b class="<?= sign_class($aNet) ?>"><?= e(signed($aNet)) ?></b><span>Net count variance (units)</span></div>
      </div>
      <div class="bar">
        <input id="q2" name="q2" form="ff" type="search" value="<?= e($q2) ?>" maxlength="100" placeholder="Search reference, SKU, product or remark" aria-label="Search adjustments">
        <select name="type" form="ff" aria-label="Filter by type" data-autosubmit>
          <option value="">All types</option>
          <?php foreach (ADJ_TYPES as $k => $lab): ?>
            <option value="<?= $k ?>" <?= $fType === $k ? ' selected' : '' ?>><?= e($lab) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn sec" type="submit" form="ff">Search</button>
        <button class="btn sec" type="button" id="addAdj">Record damaged / expired</button>
        <button class="btn" type="button" id="cntBtn">Enter physical count</button>
        <?php if ($q2 !== '' || $fType !== ''): ?><a class="clear" href="<?= e($clearAdj) ?>">Clear filters</a><?php endif; ?>
      </div>

      <form class="panel" id="pc" method="post" action="<?= e($formQuery) ?>" novalidate hidden>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="count_confirm">
        <div class="ph">
          <div>
            <h3>Physical stock count</h3>
            <p class="lead">Enter the quantity counted on the shelf. Leave a product blank if it was not counted.</p>
          </div>
          <div class="cnt-opts">
            <?php if ($canPickLoc): ?>
              <label>Location<select name="location_id" id="cLoc">
                  <option value="">Select location</option>
                  <?php foreach ($locations as $l): ?><option value="<?= (int)$l['location_id'] ?>"><?= e($l['location_name']) ?></option><?php endforeach; ?>
                </select><span class="ferr" data-for="location_id"></span></label>
            <?php endif; ?>
            <label>Count date<input name="count_date" type="date" max="<?= e($today) ?>"><span class="ferr" data-for="count_date"></span></label>
          </div>
        </div>
        <div class="formula">System balance = opening stock + received &minus; sold &minus; damaged/expired &nbsp;·&nbsp; Variance = physical count &minus; system balance</div>
        <div class="wrap">
          <table class="w860">
            <thead>
              <tr>
                <th>SKU</th>
                <th>Product</th>
                <th class="n">System balance</th>
                <th class="n">Physical count</th>
                <th class="n">Variance</th>
                <th>Remark</th>
              </tr>
            </thead>
            <tbody id="cb"></tbody>
          </table>
        </div>
        <div class="err" data-for="items" role="alert"></div>
        <div class="pf"><span id="cSum"></span>
          <div><button class="btn sec" id="cCancel" type="button">Cancel</button><button class="btn" type="submit">Confirm count</button></div>
        </div>
      </form>

      <h3 class="mt28">Adjustment history</h3>
      <p class="lead">Every write-off and count variance, kept so discrepancies can be traced later.</p>
      <div class="wrap">
        <table class="w900">
          <thead>
            <tr>
              <th>Ref</th>
              <th>Date</th>
              <?php if ($many): ?><th>Location</th><?php endif; ?>
              <th>Type</th>
              <th>Product</th>
              <th class="n">Qty change</th>
              <th>Reason / remark</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody id="ab">
            <?php foreach ($adjList as $a): $p = $a['p']; $qc = (int)$a['quantity_change']; $isCount = $a['adjustment_type'] === 'count'; ?>
              <tr class="<?= in_array($a['code'], $hl, true) ? 'flash' : '' ?>">
                <td><b><?= e($a['code']) ?></b></td>
                <td><?= e(dmy($a['adjustment_date'])) ?></td>
                <?php if ($many): ?><td><?= e(SHORT_NAMES[$a['location_code']] ?? $a['location_code']) ?></td><?php endif; ?>
                <td><span class="badge <?= $TYPE_BADGE[$a['adjustment_type']] ?>"><?= e(ADJ_TYPES[$a['adjustment_type']]) ?></span></td>
                <td><b><?= e($p['sku'] . ' · ' . pname($p) . ' ' . $p['viscosity_grade']) ?></b><span class="sub"><?= e(pack_label($p['pack_size'])) ?><?= $isCount ? ' · system ' . (int)$a['system_count'] . ', counted ' . (int)$a['physical_count'] : '' ?></span></td>
                <td class="n <?= sign_class($qc) ?>"><?= e(signed($qc)) ?></td>
                <td><?= e($a['note']) ?></td>
                <td>
                  <?php if ($isCount): ?>
                    <button type="button" class="ib d" disabled title="Count variances cannot be deleted. Enter a new physical count to correct the balance." aria-label="<?= e($a['code']) ?> cannot be deleted">🗑️</button>
                  <?php else: ?>
                    <button type="button" class="ib d" data-id="<?= (int)$a['adjustment_id'] ?>" title="Delete" aria-label="Delete <?= e($a['code']) ?>">🗑️</button>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$adjList): ?>
              <tr><td colspan="<?= $many ? 8 : 7 ?>" class="empty"><?= $adjs ? 'No adjustments match your search. Clear the filters or record a new adjustment.' : 'No adjustments yet.' ?></td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
      <p class="cnt">Showing <?= count($adjList) ?> of <?= count($adjs) ?> adjustment<?= count($adjs) === 1 ? '' : 's' ?></p>
    </section>

    <!-- ---------- Stock on hand ---------- -->
    <h3>Stock on hand</h3>
    <p class="lead">Updated automatically whenever a sale or stock adjustment is saved, edited or removed.</p>
    <div class="wrap">
      <table class="w1180">
        <thead>
          <tr>
            <th>Image</th>
            <th>SKU</th>
            <th>Product</th>
            <?php if ($many): ?><th>Location</th><?php endif; ?>
            <th>Type</th>
            <th class="n">Pack</th>
            <th class="n">Cost (RM)</th>
            <th class="n">Price (RM)</th>
            <th class="n">Min stock</th>
            <th class="n">Current stock</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($stockRows as $r): $p = $r['p']; ?>
            <tr class="<?= in_array($r['loc'] . ':' . $p['product_id'], $hl, true) ? 'flash' : '' ?>">
              <td><span class="pimg"><img src="<?= e(img_src($p)) ?>" alt="<?= e(pname($p)) ?>" loading="lazy" class="pimg-i"></span></td>
              <td class="nw"><?= e($p['sku']) ?></td>
              <td><b><?= e(pname($p)) ?></b><span class="sub"><?= e($p['viscosity_grade']) ?></span></td>
              <?php if ($many): ?><td><?= e(loc_short($locById, $r['loc'])) ?></td><?php endif; ?>
              <td><?= e($p['product_type']) ?></td>
              <td class="n nw"><?= e(pack_label($p['pack_size'])) ?></td>
              <td class="n"><?= money($p['cost_price']) ?></td>
              <td class="n"><?= money($p['selling_price']) ?></td>
              <td class="n"><?= (int)$p['min_stock'] ?></td>
              <td class="n"><?= $r['qty'] ?></td>
              <td><span class="badge <?= $BADGE[$r['status']] ?>"><span class="dot"></span><?= e($LABEL[$r['status']]) ?></span></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$stockRows): ?>
            <tr><td colspan="11" class="empty">No products yet. Add products in Module 1 first.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </main>

  <!-- one product line of a sale; copied by the script. The price is shown only: the server sets it. -->
  <template id="lnTpl">
    <div class="ln">
      <select class="ls" data-f="product_id" aria-label="Product">
        <option value="">Select product</option>
        <?php foreach ($products as $p): ?>
          <option value="<?= (int)$p['product_id'] ?>" data-l="<?= e(plabel($p)) ?>"><?= e(plabel($p)) ?></option>
        <?php endforeach; ?>
      </select>
      <input class="lq" data-f="qty" type="number" min="1" step="1" inputmode="numeric" placeholder="Qty" aria-label="Quantity">
      <input class="lp" type="text" placeholder="Price" aria-label="Selling price in RM" readonly tabindex="-1">
      <span class="t">0.00</span><button class="x" type="button" aria-label="Remove product">&times;</button>
    </div>
  </template>

  <dialog id="dSale">
    <form method="post" action="<?= e($formQuery) ?>" novalidate>
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="sale_create">
      <input type="hidden" name="sale_id" value="0">
      <div class="dh" id="fTitle">Add sale</div>
      <div class="db">
        <div class="g">
          <label>Sale date<input name="sale_date" type="date" max="<?= e($today) ?>"><span class="ferr" data-for="sale_date"></span></label>
          <?php if ($canPickLoc): ?>
            <label id="sLocL">Location<select name="location_id">
                <option value="">Select location</option>
                <?php foreach ($locations as $l): ?><option value="<?= (int)$l['location_id'] ?>"><?= e($l['location_name']) ?></option><?php endforeach; ?>
              </select><span class="ferr" data-for="location_id"></span></label>
          <?php endif; ?>
          <label id="sLocRo" hidden>Location<span class="ro"></span></label>
        </div>
        <div class="lh"><b>Products sold</b><button class="btn sec" type="button" data-addln>Add product</button></div>
        <div class="ln lhd"><span>Product</span><span>Qty</span><span>Price (RM)</span><span class="t">Line total</span><span></span></div>
        <div class="lines"></div>
        <div class="tot" id="fTot"></div>
        <p class="note" id="fNote" hidden>Changing a quantity adjusts stock by the difference between the old and new quantities. Products already on this sale keep the price they were sold at.</p>
        <div class="err" data-for="items" role="alert"></div>
        <div class="err" data-for="form" role="alert"></div>
      </div>
      <div class="df"><button class="btn sec" type="button" data-close>Cancel</button><button class="btn" type="submit">Save sale</button></div>
    </form>
  </dialog>

  <dialog id="dAdj">
    <form method="post" action="<?= e($formQuery) ?>" novalidate>
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="adj_create">
      <div class="dh">Record damaged or expired items</div>
      <div class="db">
        <div class="g">
          <?php if ($canPickLoc): ?>
            <label class="full">Location<select name="location_id">
                <option value="">Select location</option>
                <?php foreach ($locations as $l): ?><option value="<?= (int)$l['location_id'] ?>"><?= e($l['location_name']) ?></option><?php endforeach; ?>
              </select><span class="ferr" data-for="location_id"></span></label>
          <?php endif; ?>
          <label>Date<input name="adj_date" type="date" max="<?= e($today) ?>"><span class="ferr" data-for="adj_date"></span></label>
          <label>Reason<select name="reason">
              <option value="damaged">Damaged</option>
              <option value="expired">Expired</option>
            </select><span class="ferr" data-for="reason"></span></label>
          <label class="full">Product<select name="product_id">
              <option value="">Select product</option>
              <?php foreach ($products as $p): ?>
                <option value="<?= (int)$p['product_id'] ?>" data-l="<?= e(plabel($p)) ?>"><?= e(plabel($p)) ?></option>
              <?php endforeach; ?>
            </select><span class="ferr" data-for="product_id"></span></label>
          <label class="full">Quantity (units)<input name="qty" type="number" min="1" step="1" inputmode="numeric"><span class="ferr" data-for="qty"></span></label>
          <label class="full">Note<input name="note" maxlength="<?= NOTE_MAX ?>" placeholder="e.g. Tin dented during delivery, leaking at the seam"><span class="ferr" data-for="note"></span></label>
        </div>
        <div class="err" data-for="form" role="alert"></div>
      </div>
      <div class="df"><button class="btn sec" type="button" data-close>Cancel</button><button class="btn" type="submit">Save adjustment</button></div>
    </form>
  </dialog>

  <dialog id="dView" class="wide">
    <div class="dh" id="vTitle"></div>
    <div class="db">
      <div class="doc" id="vBody"></div>
    </div>
    <div class="df"><button class="btn sec" type="button" data-close>Close</button><button class="btn" id="vPrint" type="button">🖨️ Print invoice</button></div>
  </dialog>

  <dialog id="dConf">
    <form method="post" action="<?= e($formQuery) ?>">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" id="kAction" value="">
      <input type="hidden" id="kId" value="0">
      <div class="dh" id="kTitle"></div>
      <div class="db" id="kBody"></div>
      <div class="df"><button class="btn sec" type="button" id="kNo" data-close></button><button class="btn" type="submit" id="kYes"></button></div>
    </form>
  </dialog>

  <div id="toast" role="status" class="<?= $flash ? 'on ' . e($flash['type']) : '' ?>"><?= $flash ? e($flash['msg']) : '' ?></div>

  <script nonce="<?= e($nonce) ?>">
    var NOIMG = <?= json_encode(NOIMG) ?>;
    const DATA = <?= json_encode($js, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

    // ---------- Helpers ----------
    const $ = id => document.getElementById(id);
    const P = id => DATA.products[id] || {sku: '?', name: 'Product removed', grade: '', pack: '', price: 0};
    const money = n => Number(n).toLocaleString('en-MY', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const dmy = d => d ? d.split('-').reverse().join('/') : '';
    const esc = s => String(s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const sign = n => (n > 0 ? '+' : n < 0 ? '-' : '') + Math.abs(n);
    const signCls = n => n < 0 ? 'neg' : n > 0 ? 'pos' : '';
    const plural = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');
    const label = id => {const p = P(id); return `${p.sku} · ${p.name} ${p.grade} (${p.pack})`};
    const loc = id => DATA.locs[id] || {code: '', name: '', addr: '', short: ''};
    const stockAt = (l, pid) => (DATA.stock[l] && DATA.stock[l][pid]) || 0;
    const units = s => s.items.reduce((a, i) => a + i.qty, 0);
    const total = s => s.items.reduce((a, i) => a + i.qty * i.price, 0);
    let lineNo = 0, editSale = null, viewId = null;

    // ---------- Form fields and error messages ----------
    function fill(form, values, errors){
      errors = errors || {};
      form.querySelectorAll('.bad').forEach(x => x.classList.remove('bad'));
      form.querySelectorAll('[data-for]').forEach(x => {
        const m = errors[x.dataset.for];
        x.innerHTML = Array.isArray(m) ? '<ul>' + m.map(t => `<li>${esc(t)}</li>`).join('') + '</ul>' : esc(m || '');
        const el = form.elements[x.dataset.for];
        if(m && el && el.classList) el.classList.add('bad');
      });
      for(const k in values){
        const el = form.elements[k];
        if(el && el.type !== 'hidden' && typeof values[k] === 'string') el.value = values[k];
      }
    }
    document.querySelectorAll('[data-close]').forEach(b => b.onclick = () => b.closest('dialog').close());
    function confirmBox(o){
      $('kTitle').textContent = o.title; $('kBody').innerHTML = o.body;
      $('kNo').textContent = o.no; $('kYes').textContent = o.yes;
      $('kAction').value = o.action; $('kId').name = o.idName; $('kId').value = o.id;
      $('dConf').showModal();
    }

    // ---------- Tabs (the choice is kept in the filter form and the address) ----------
    function showTab(t){
      [['tS', 'pS', 'sales'], ['tA', 'pA', 'adj']].forEach(([b, p, k]) => {const on = k === t; $(b).setAttribute('aria-selected', on); $(p).hidden = !on});
      $('tabIn').value = t === 'adj' ? 'adj' : '';
      setParam('tab', t === 'adj' ? 'adj' : null);
    }
    // change one value in the address without reloading the page
    function setParam(k, v){
      try {
        const u = new URL(location.href);
        if(v) u.searchParams.set(k, v); else u.searchParams.delete(k);
        history.replaceState(null, '', u);
      } catch(e) {}
    }

    // ---------- Add / edit sale ----------
    const sf = $('dSale').querySelector('form');
    // the sale's location: fixed when editing, otherwise the staff member's station or the admin's choice
    const saleLoc = () => editSale ? editSale.loc : (sf.elements.location_id ? +sf.elements.location_id.value || 0 : DATA.myLoc);
    const onSale = pid => editSale ? editSale.items.find(i => String(i.product_id) === String(pid)) : null;
    // units that can be sold on a line: current stock plus what this sale already took when editing
    const avail = pid => stockAt(saleLoc(), pid) + ((onSale(pid) || {qty: 0}).qty);
    // a product already on the sale keeps its price; a new line uses today's selling price
    const priceFor = pid => {const i = onSale(pid); return i ? i.price : P(pid).price};
    function refreshOptions(){
      const l = saleLoc();
      sf.querySelectorAll('.ls option[data-l]').forEach(o => o.textContent = o.dataset.l + (l ? ` — ${avail(o.value)} ${editSale ? 'available' : 'in stock'}` : ''));
    }
    function addLine(it = {}){
      const row = $('lnTpl').content.firstElementChild.cloneNode(true), n = lineNo++, sel = row.querySelector('.ls');
      // a product that is no longer sold can still be kept on an old sale
      if(it.product_id && !sel.querySelector(`option[value="${+it.product_id}"]`)){
        const o = new Option(label(it.product_id) + ' (no longer sold)', it.product_id); o.dataset.l = o.text; sel.add(o);
      }
      row.querySelectorAll('[data-f]').forEach(el => {el.name = `items[${n}][${el.dataset.f}]`; el.value = it[el.dataset.f] ?? ''});
      sf.querySelector('.lines').appendChild(row);
    }
    function setLines(items){
      sf.querySelector('.lines').innerHTML = '';
      (items && items.length ? items : [{}]).forEach(addLine);
      refreshOptions(); sumLines();
    }
    function sumLines(){
      let t = 0;
      sf.querySelectorAll('.ln:not(.lhd)').forEach(r => {
        const pid = r.querySelector('.ls').value, pr = pid ? priceFor(pid) : 0, v = (+r.querySelector('.lq').value || 0) * pr;
        r.querySelector('.lp').value = pid ? money(pr) : '';
        r.querySelector('.t').textContent = money(v); t += v;
      });
      $('fTot').textContent = 'Sale total: RM ' + money(t);
    }
    function openSale(id, values, errors){
      editSale = id ? DATA.sales[id] || null : null;
      sf.reset();
      sf.elements.action.value = editSale ? 'sale_update' : 'sale_create';
      sf.elements.sale_id.value = editSale ? id : 0;
      $('fTitle').textContent = editSale ? 'Edit sale ' + editSale.code : 'Add sale';
      // a sale's location cannot change: show it as text when editing (and always for staff)
      if($('sLocL')) $('sLocL').hidden = !!editSale;
      $('sLocRo').hidden = !editSale && !DATA.myLoc;
      $('sLocRo').querySelector('.ro').textContent = loc(editSale ? editSale.loc : DATA.myLoc).name;
      $('fNote').hidden = !editSale;
      const base = editSale ? {sale_date: editSale.date} : {sale_date: DATA.today, location_id: DATA.defLoc ? String(DATA.defLoc) : ''};
      fill(sf, Object.assign(base, values || {}), errors);
      setLines(values ? values.items : editSale && editSale.items);
      $('dSale').showModal();
    }
    sf.querySelector('[data-addln]').onclick = () => {addLine(); refreshOptions(); sumLines()};
    sf.addEventListener('click', e => {if(e.target.classList.contains('x')){e.target.closest('.ln').remove(); sumLines()}});
    sf.addEventListener('input', sumLines);
    if(sf.elements.location_id) sf.elements.location_id.addEventListener('change', refreshOptions);

    function delSale(id){
      const s = DATA.sales[id];
      confirmBox({title: 'Delete this sale?', no: 'Keep sale', yes: 'Delete sale', action: 'sale_delete', idName: 'sale_id', id,
        body: `<p class="mt0">Sale <b>${esc(s.code)}</b> (${dmy(s.date)}, ${esc(loc(s.loc).short)}) will be removed and its units returned to stock:</p><ul>` +
          s.items.map(i => `<li>${esc(P(i.product_id).sku)}: <span class="pos">+${plural(i.qty, 'unit')}</span></li>`).join('') + '</ul>'});
    }

    // ---------- Invoice (shown when viewing a sale) ----------
    function invoiceHtml(s){
      const l = loc(s.loc);
      return LSMS.docHead(l.code, 'Invoice', [['Invoice no.', s.code], ['Date', dmy(s.date)]]) +
        `<div class="doc-to"><small>Bill to</small><b>Cash sale (walk-in customer)</b></div>
        <table class="doc-lines"><thead><tr><th>#</th><th>Product</th><th class="n">Qty</th><th class="n">Unit price (RM)</th><th class="n">Amount (RM)</th></tr></thead><tbody>` +
        s.items.map((i, k) => {const p = P(i.product_id); return `<tr><td>${k + 1}</td><td>${esc(p.name)} ${esc(p.grade)}<span class="sub">${esc(p.sku)} · ${esc(p.pack)}</span></td><td class="n">${i.qty}</td><td class="n">${money(i.price)}</td><td class="n">${money(i.qty * i.price)}</td></tr>`}).join('') +
        `</tbody><tfoot><tr><td colspan="2">Total</td><td class="n">${units(s)}</td><td></td><td class="n">RM ${money(total(s))}</td></tr></tfoot></table>
        <p class="doc-note">Thank you for your purchase. Generated by IPTB-LSMS on ${dmy(DATA.today)}.</p>`;
    }
    function openView(id){
      viewId = id;
      $('vTitle').textContent = 'Invoice · ' + DATA.sales[id].code;
      $('vBody').innerHTML = invoiceHtml(DATA.sales[id]);
      $('dView').showModal();
      setParam('sale', id);        // the address names the open sale (?sale=12)
    }
    // when the invoice closes (Close button, Esc or otherwise) the address no longer names the sale
    const unviewSale = () => setParam('sale', null);
    $('dView').querySelector('[data-close]').addEventListener('click', unviewSale);
    $('dView').addEventListener('cancel', unviewSale);
    $('dView').addEventListener('close', unviewSale);

    // ---------- Damaged / expired ----------
    const af = $('dAdj').querySelector('form');
    const adjLoc = () => af.elements.location_id ? +af.elements.location_id.value || 0 : DATA.myLoc;
    function refreshAdjOptions(){
      const l = adjLoc();
      af.querySelectorAll('select[name=product_id] option[data-l]').forEach(o => o.textContent = o.dataset.l + (l ? ` — ${stockAt(l, o.value)} in stock` : ''));
    }
    function openAdj(values, errors){
      af.reset();
      fill(af, Object.assign({adj_date: DATA.today, reason: 'damaged', location_id: DATA.defLoc ? String(DATA.defLoc) : ''}, values || {}), errors);
      refreshAdjOptions();
      $('dAdj').showModal();
    }
    if(af.elements.location_id) af.elements.location_id.addEventListener('change', refreshAdjOptions);
    function delAdj(id){
      const a = DATA.adjs[id];
      if(!a || a.type === 'count') return;
      confirmBox({title: 'Delete this adjustment?', no: 'Keep adjustment', yes: 'Delete adjustment', action: 'adj_delete', idName: 'adjustment_id', id,
        body: `<p class="mt0">Adjustment <b>${esc(a.code)}</b> (${a.type === 'damaged' ? 'Damaged' : 'Expired'}, ${dmy(a.date)}, ${esc(loc(a.loc).short)}) will be removed and its units returned to stock:</p>` +
          `<ul><li>${esc(P(a.product_id).sku)}: <span class="pos">+${plural(-a.qty, 'unit')}</span></li></ul>`});
    }

    // ---------- Physical count (one location at a time) ----------
    const cf = $('pc');
    const countLoc = () => cf.elements.location_id ? +cf.elements.location_id.value || 0 : DATA.myLoc;
    function buildCount(values, bad){
      const l = countLoc(), counts = (values && values.counts) || {}, remarks = (values && values.remarks) || {};
      $('cb').innerHTML = l ? DATA.order.map(pid => {
        const p = P(pid), sys = stockAt(l, pid);
        return `<tr data-sys="${sys}"><td class="nw">${esc(p.sku)}</td><td><b>${esc(p.name)}</b><span class="sub">${esc(p.grade)} · ${esc(p.pack)}</span></td>
          <td class="n">${sys}<input type="hidden" name="sys[${pid}]" value="${sys}"></td>
          <td class="n"><input class="ci" name="counts[${pid}]" type="number" min="0" step="1" inputmode="numeric" value="${esc(counts[pid] ?? '')}" aria-label="Physical count for ${esc(p.sku)}"></td>
          <td class="n vc">—</td>
          <td><input class="ri" name="remarks[${pid}]" maxlength="${DATA.noteMax}" value="${esc(remarks[pid] ?? '')}" aria-label="Remark for ${esc(p.sku)}"></td></tr>`;
      }).join('') : `<tr><td colspan="6" class="empty">Select the location you are counting.</td></tr>`;
      for(const pid in (bad || {})){
        const el = cf.elements[(bad[pid] === 'remark' ? 'remarks' : 'counts') + `[${pid}]`];
        if(el) el.classList.add('bad');
      }
      updCount();
    }
    function updCount(){
      let n = 0, nv = 0, net = 0;
      $('cb').querySelectorAll('tr[data-sys]').forEach(r => {
        const v = r.querySelector('.ci').value.trim(), ri = r.querySelector('.ri'), vc = r.querySelector('.vc');
        r.classList.remove('var');
        if(!/^\d+$/.test(v)){vc.textContent = v === '' ? '—' : '?'; ri.placeholder = 'Only needed if there is a variance'; return}
        const d = +v - +r.dataset.sys; n++;
        if(d){nv++; net += d; r.classList.add('var')}
        vc.innerHTML = d ? `<span class="${signCls(d)}">${sign(d)}</span>` : '<span class="badge in">Match</span>';
        ri.placeholder = d ? 'Required: explain the difference' : 'Optional';
      });
      $('cSum').innerHTML = `Counted <b>${n}</b> of ${DATA.order.length} products · <b>${nv}</b> with variance · Net <b class="${signCls(net)}">${sign(net)} units</b>`;
    }
    function openCount(values, errors){
      cf.reset();
      fill(cf, Object.assign({count_date: DATA.today, location_id: DATA.defLoc ? String(DATA.defLoc) : ''}, values || {}), errors);
      buildCount(values, errors && errors.bad);
      showTab('adj');
      cf.hidden = false; $('cntBtn').disabled = true;
      const first = cf.querySelector('.bad') || $('cb').querySelector('.ci') || cf.elements.location_id || cf.elements.count_date;
      first.focus();
    }
    function closeCount(){cf.hidden = true; $('cntBtn').disabled = false}
    if($('cLoc')) $('cLoc').addEventListener('change', () => buildCount());
    $('cb').addEventListener('input', updCount);
    $('cCancel').onclick = closeCount;

    // ---------- Events ----------
    // filters apply as soon as they change (listeners, because the Content-Security-Policy blocks inline onchange="")
    document.querySelectorAll('[data-autosubmit]').forEach(el => el.addEventListener('change', () => el.form.submit()));
    // a product photo that fails to load is replaced by the placeholder (also for images that failed before this ran)
    document.querySelectorAll('img.pimg-i').forEach(im => {
      const fallback = () => { if(im.src !== NOIMG) im.src = NOIMG; };
      im.addEventListener('error', fallback, {once: true});
      if(im.complete && im.naturalWidth === 0 && im.getAttribute('src')) fallback();
    });
    $('tS').onclick = () => showTab('sales');
    $('tA').onclick = () => showTab('adj');
    $('addSale').onclick = () => openSale();
    $('tb').onclick = e => {const b = e.target.closest('button[data-a]'); if(b) ({v: openView, e: openSale, d: delSale})[b.dataset.a](b.dataset.id)};
    $('vPrint').onclick = () => LSMS.print('Invoice ' + DATA.sales[viewId].code, invoiceHtml(DATA.sales[viewId]));
    $('addAdj').onclick = () => openAdj();
    $('ab').onclick = e => {const b = e.target.closest('button[data-id]'); if(b && !b.disabled) delAdj(b.dataset.id)};
    $('cntBtn').onclick = () => openCount();

    // after a validation error the server sends the form back: open it again with the typed values
    if(DATA.view && DATA.sales[DATA.view]) openView(String(DATA.view));
    else setParam('sale', null);   // a refused ?sale= is not kept in the address
    const R = DATA.reopen;
    if(R){
      if(R.dlg === 'dSale') openSale(R.values.action === 'sale_update' ? R.values.sale_id : null, R.values, R.errors);
      if(R.dlg === 'dAdj') openAdj(R.values, R.errors);
      if(R.dlg === 'count') openCount(R.values, R.errors);
    }
    const t = $('toast');
    if(t.classList.contains('on')) setTimeout(() => t.classList.remove('on'), 5000);
  </script>
  <script src="../sidebar.js" nonce="<?= e($nonce) ?>"></script>
</body>

</html>
