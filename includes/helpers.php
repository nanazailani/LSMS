<?php
// Shared helpers for Module 1 (Lubricant Product Management), the admin page, Module 2 (Stock Receiving)
// and Module 3 (Sales and Stock Adjustment).

const PRODUCT_TYPES   = ['Engine oil', 'Gear oil', 'Motorcycle oil', 'Grease', 'Other'];
const PACK_SIZES      = [0.5, 0.8, 1.0, 4.0, 18.0, 208.0];   // litres per pack
const MAX_IMAGE_BYTES = 2097152;                              // BR-11: 2 MB

/** Escape text for HTML output (prevents XSS). */
function e($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function text_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_ok(): bool
{
    return isset($_POST['csrf'], $_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}

/** Stock status rule (BR-06). */
function stock_status(int $qty, int $min): string
{
    if ($qty <= 0) {
        return 'out';
    }
    return $qty <= $min ? 'low' : 'ok';
}

/**
 * Validate a product. Used by BOTH Create and Update so each rule is written once.
 * BR-01 required fields, BR-02 whole-number minimum stock, BR-03 price >= cost,
 * BR-04 no duplicate brand + name + grade + pack size.
 * The stock quantity is never read here (BR-05).
 *
 * @return array [array $errors (field => message), array $clean values]
 */
function validate_product(PDO $pdo, array $in, ?int $editingId): array
{
    $err = [];
    $v   = [];

    $v['brand']           = trim((string)($in['brand'] ?? ''));
    $v['product_name']    = trim((string)($in['product_name'] ?? ''));
    $v['viscosity_grade'] = trim((string)($in['viscosity_grade'] ?? ''));
    $v['product_type']    = (string)($in['product_type'] ?? '');

    if ($v['brand'] === '') {
        $err['brand'] = 'Enter the brand.';
    } elseif (text_len($v['brand']) > 50) {
        $err['brand'] = 'The brand must be 50 characters or less.';
    }
    if ($v['product_name'] === '') {
        $err['product_name'] = 'Enter the product name.';
    } elseif (text_len($v['product_name']) > 100) {
        $err['product_name'] = 'The product name must be 100 characters or less.';
    }
    if ($v['viscosity_grade'] === '') {
        $err['viscosity_grade'] = 'Enter the viscosity grade or type.';
    } elseif (text_len($v['viscosity_grade']) > 20) {
        $err['viscosity_grade'] = 'The grade must be 20 characters or less.';
    }
    if (!in_array($v['product_type'], PRODUCT_TYPES, true)) {
        $err['product_type'] = 'Choose a product type.';
    }

    $pack = trim((string)($in['pack_size'] ?? ''));
    if ($pack === '' || !is_numeric($pack) || !in_array((float)$pack, PACK_SIZES, true)) {
        $err['pack_size'] = 'Choose a pack size.';
    } else {
        $v['pack_size'] = (float)$pack;
    }

    $min = trim((string)($in['min_stock'] ?? ''));
    if (!preg_match('/^\d{1,9}$/', $min)) {
        $err['min_stock'] = 'Enter a whole number of 0 or more.';
    } else {
        $v['min_stock'] = (int)$min;
    }

    $cost = trim((string)($in['cost_price'] ?? ''));
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $cost)) {
        $err['cost_price'] = 'Enter a cost price of 0 or more (up to 2 decimals).';
    } else {
        $v['cost_price'] = round((float)$cost, 2);
    }

    $price = trim((string)($in['selling_price'] ?? ''));
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $price)) {
        $err['selling_price'] = 'Enter a selling price of 0 or more (up to 2 decimals).';
    } else {
        $v['selling_price'] = round((float)$price, 2);
    }

    // BR-03: selling price must not be lower than cost price (compare in sen to avoid float errors)
    if (
        !isset($err['cost_price']) && !isset($err['selling_price'])
        && (int)round($v['selling_price'] * 100) < (int)round($v['cost_price'] * 100)
    ) {
        $err['selling_price'] = 'Selling price cannot be lower than cost price.';
    }

    // BR-04: the same brand + product name + grade + pack size cannot be added twice
    if (!isset($err['brand']) && !isset($err['product_name']) && !isset($err['viscosity_grade']) && !isset($err['pack_size'])) {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM products
             WHERE brand = ? AND product_name = ? AND viscosity_grade = ? AND pack_size = ? AND product_id <> ?'
        );
        $st->execute([
            $v['brand'],
            $v['product_name'],
            $v['viscosity_grade'],
            number_format($v['pack_size'], 2, '.', ''),
            $editingId ?? 0,
        ]);
        if ((int)$st->fetchColumn() > 0) {
            $err['product_name'] = 'This product with the same grade and pack size already exists.';
        }
    }

    return [$err, $v];
}

/**
 * BR-11: the image is optional; only JPG or PNG of 2 MB or less.
 * The type is checked from the file content, not from the file name.
 *
 * @return array [?string $error, ?string $extension]
 */
function validate_image(?array $f): array
{
    if ($f === null || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
        return ['The image must be 2 MB or less.', null];
    }
    if ($f['error'] !== UPLOAD_ERR_OK) {
        return ['The image could not be uploaded. Try again.', null];
    }
    if ($f['size'] > MAX_IMAGE_BYTES) {
        return ['The image must be 2 MB or less.', null];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $map  = ['image/jpeg' => 'jpg', 'image/png' => 'png'];
    if (!isset($map[$mime]) || @getimagesize($f['tmp_name']) === false) {
        return ['Choose a JPG or PNG image.', null];
    }
    return [null, $map[$mime]];
}

/** Save the uploaded image as <SKU>.<ext> in $dir. Returns the path saved in the database, or null. */
function store_image(string $tmpFile, string $dir, string $sku, string $ext): ?string
{
    if (!preg_match('/^[A-Z0-9-]{1,10}$/', $sku)) {
        return null;
    }
    $other = $ext === 'jpg' ? 'png' : 'jpg';
    @unlink($dir . '/' . $sku . '.' . $other);
    if (!move_uploaded_file($tmpFile, $dir . '/' . $sku . '.' . $ext)) {
        return null;
    }
    return 'images/' . $sku . '.' . $ext;
}


// ---------------------------------------------------------------------
// Admin: staff accounts
// ---------------------------------------------------------------------
const PASSWORD_MIN = 6;
const PASSWORD_MAX = 72;      // bcrypt only uses the first 72 bytes

/**
 * Validate a staff account. Used by BOTH Add and Edit so each rule is written once.
 * Name and email are required, the email must be valid and not used by any other account
 * (also removed ones, because users.email is UNIQUE), the password needs 6 to 72 characters
 * (optional on Edit: blank keeps the current one) and the location must be an active location.
 *
 * @return array [array $errors (field => message), array $clean values]
 */
function validate_staff(PDO $pdo, array $in, ?int $editingId): array
{
    $err = [];
    $v   = [];

    $v['full_name'] = trim(preg_replace('/\s+/u', ' ', (string)($in['full_name'] ?? '')));
    $v['email']     = strtolower(trim((string)($in['email'] ?? '')));
    $password       = (string)($in['password'] ?? '');
    $loc            = trim((string)($in['location_id'] ?? ''));

    if ($v['full_name'] === '') {
        $err['full_name'] = 'Enter the full name.';
    } elseif (text_len($v['full_name']) > 100) {
        $err['full_name'] = 'The name must be 100 characters or less.';
    }

    if ($v['email'] === '') {
        $err['email'] = 'Enter the email address.';
    } elseif (strlen($v['email']) > 100 || filter_var($v['email'], FILTER_VALIDATE_EMAIL) === false) {
        $err['email'] = 'Enter a valid email address.';
    } else {
        $st = $pdo->prepare('SELECT is_active FROM users WHERE email = ? AND user_id <> ?');
        $st->execute([$v['email'], $editingId ?? 0]);
        $hit = $st->fetch();
        if ($hit) {
            $err['email'] = (int)$hit['is_active'] === 1
                ? 'This email already has an account.'
                : 'This email belongs to a removed account. Use another email.';
        }
    }

    $v['password'] = null;
    if ($password === '' && $editingId !== null) {
        // Edit: blank keeps the current password
    } elseif (text_len($password) < PASSWORD_MIN) {
        $err['password'] = 'The password must be at least ' . PASSWORD_MIN . ' characters.';
    } elseif (strlen($password) > PASSWORD_MAX) {
        $err['password'] = 'The password must be ' . PASSWORD_MAX . ' characters or less.';
    } else {
        $v['password'] = $password;
    }

    if (!preg_match('/^\d{1,9}$/', $loc)) {
        $err['location_id'] = 'Select the location.';
    } else {
        $st = $pdo->prepare('SELECT COUNT(*) FROM locations WHERE location_id = ? AND is_active = 1');
        $st->execute([(int)$loc]);
        if ((int)$st->fetchColumn() === 0) {
            $err['location_id'] = 'Select the location.';
        } else {
            $v['location_id'] = (int)$loc;
        }
    }

    return [$err, $v];
}


// ---------------------------------------------------------------------
// Module 2: Stock receiving (purchase orders and supplier deliveries)
// ---------------------------------------------------------------------
const INVOICE_MAX  = 30;
const ORDER_STATUS = ['ordered' => 'Ordered', 'received' => 'Received', 'cancelled' => 'Cancelled'];

/** True for a real calendar date written as YYYY-MM-DD. */
function valid_date(string $s): bool
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/** DEL-001, PO-001 */
function doc_code(string $prefix, int $id): string
{
    return $prefix . '-' . str_pad((string)$id, 3, '0', STR_PAD_LEFT);
}

/**
 * Check a date field: required, a real date, not after today and (optional) not before $notBefore.
 * Returns the error message, or null.
 */
function check_date(string $s, string $what, string $today, ?string $notBefore = null, string $notBeforeText = ''): ?string
{
    if ($s === '') {
        return 'Choose the ' . $what . '.';
    }
    if (!valid_date($s)) {
        return 'Enter a valid ' . $what . '.';
    }
    if ($s > $today) {
        return ucfirst($what) . ' cannot be in the future.';
    }
    if ($notBefore !== null && $s < $notBefore) {
        return ucfirst($what) . ' cannot be before ' . $notBeforeText . '.';
    }
    return null;
}

/** Supplier invoice number: required, 30 characters or less and not recorded on another delivery. */
function check_invoice(PDO $pdo, string $inv, ?int $editingId): ?string
{
    if ($inv === '') {
        return 'Enter the supplier invoice number.';
    }
    if (text_len($inv) > INVOICE_MAX) {
        return 'The invoice number must be ' . INVOICE_MAX . ' characters or less.';
    }
    // the column collation ignores case, so INV-1 and inv-1 count as the same invoice
    $st = $pdo->prepare('SELECT delivery_id FROM deliveries WHERE invoice_no = ? AND delivery_id <> ?');
    $st->execute([$inv, $editingId ?? 0]);
    $hit = $st->fetchColumn();
    if ($hit !== false) {
        return 'Invoice ' . $inv . ' is already recorded on ' . doc_code('DEL', (int)$hit) . '. Check for a duplicate delivery.';
    }
    return null;
}

/** An active supplier id, or null. */
function check_supplier(PDO $pdo, $raw): ?int
{
    $raw = trim((string)$raw);
    if (!preg_match('/^\d{1,9}$/', $raw)) {
        return null;
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM suppliers WHERE supplier_id = ? AND is_active = 1');
    $st->execute([(int)$raw]);
    return (int)$st->fetchColumn() > 0 ? (int)$raw : null;
}

/** The location a new order or delivery goes to: staff always get their own; admin must pick one. */
function check_location($raw, array $allowedLocs): ?int
{
    $loc = count($allowedLocs) === 1 ? (string)$allowedLocs[0] : trim((string)$raw);
    if (!preg_match('/^\d{1,9}$/', $loc) || !in_array((int)$loc, $allowedLocs, true)) {
        return null;
    }
    return (int)$loc;
}

/**
 * The product lines of an order or a delivery.
 * At least one line, every line an active product, no product twice,
 * quantity a whole number of at least 1, unit cost 0 or more with up to 2 decimals.
 *
 * @return array [?string $error, array $items (list of product_id, qty, cost)]
 */
function validate_lines(PDO $pdo, $rows): array
{
    if (!is_array($rows)) {
        $rows = [];
    }
    $skus = [];
    foreach ($pdo->query('SELECT product_id, sku FROM products WHERE is_active = 1') as $p) {
        $skus[(int)$p['product_id']] = $p['sku'];
    }

    $items = [];
    $seen  = [];
    foreach ($rows as $r) {
        if (!is_array($r)) {
            continue;
        }
        $pid  = trim((string)($r['product_id'] ?? ''));
        $qty  = trim((string)($r['qty'] ?? ''));
        $cost = trim((string)($r['cost'] ?? ''));
        if ($pid === '' && $qty === '' && $cost === '') {
            continue;                                    // a completely blank line is ignored
        }
        if (!preg_match('/^\d{1,9}$/', $pid) || !isset($skus[(int)$pid])) {
            return ['Select a product on every line, or remove the empty line.', []];
        }
        $pid = (int)$pid;
        $sku = $skus[$pid];
        if (isset($seen[$pid])) {
            return [$sku . ' appears twice. Combine it into one line.', []];
        }
        if (!preg_match('/^\d{1,6}$/', $qty) || (int)$qty < 1) {
            return ['Quantity for ' . $sku . ' must be a whole number of at least 1.', []];
        }
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $cost)) {
            return ['Enter the unit cost for ' . $sku . ' (RM 0 or more, up to 2 decimals).', []];
        }
        $seen[$pid] = true;
        $items[] = ['product_id' => $pid, 'qty' => (int)$qty, 'cost' => round((float)$cost, 2)];
    }
    if (!$items) {
        return ['Add at least one product.', []];
    }
    return [null, $items];
}

/**
 * Validate a new purchase order.
 * $allowedLocs are the location ids this user may use (staff: only their own location).
 *
 * @return array [array $errors (field => message), array $clean values]
 */
function validate_order(PDO $pdo, array $in, array $allowedLocs, string $today): array
{
    $err = [];
    $v   = [];

    $v['supplier_id'] = check_supplier($pdo, $in['supplier_id'] ?? '');
    if ($v['supplier_id'] === null) {
        $err['supplier_id'] = 'Choose the supplier.';
    }

    $v['order_date'] = trim((string)($in['order_date'] ?? ''));
    if (($m = check_date($v['order_date'], 'order date', $today)) !== null) {
        $err['order_date'] = $m;
    }

    $v['location_id'] = check_location($in['location_id'] ?? '', $allowedLocs);
    if ($v['location_id'] === null) {
        $err['location_id'] = 'Select the location the stock will be delivered to.';
    }

    [$lineErr, $v['items']] = validate_lines($pdo, $in['items'] ?? []);
    if ($lineErr !== null) {
        $err['items'] = $lineErr;
    }

    return [$err, $v];
}

/**
 * Validate a delivery. Used by BOTH Add and Edit so each rule is written once.
 * On Edit the location is fixed (pass it as $fixedLoc): a delivery cannot move to another location.
 *
 * @return array [array $errors (field => message), array $clean values]
 */
function validate_delivery(PDO $pdo, array $in, ?int $editingId, array $allowedLocs, ?int $fixedLoc, string $today): array
{
    $err = [];
    $v   = [];

    $v['supplier_id'] = check_supplier($pdo, $in['supplier_id'] ?? '');
    if ($v['supplier_id'] === null) {
        $err['supplier_id'] = 'Choose the supplier.';
    }

    $v['invoice_no'] = trim((string)($in['invoice_no'] ?? ''));
    if (($m = check_invoice($pdo, $v['invoice_no'], $editingId)) !== null) {
        $err['invoice_no'] = $m;
    }

    $v['delivery_date'] = trim((string)($in['delivery_date'] ?? ''));
    if (($m = check_date($v['delivery_date'], 'delivery date', $today)) !== null) {
        $err['delivery_date'] = $m;
    }

    $v['location_id'] = $fixedLoc ?? check_location($in['location_id'] ?? '', $allowedLocs);
    if ($v['location_id'] === null) {
        $err['location_id'] = 'Select the location that received the stock.';
    }

    [$lineErr, $v['items']] = validate_lines($pdo, $in['items'] ?? []);
    if ($lineErr !== null) {
        $err['items'] = $lineErr;
    }

    return [$err, $v];
}

/**
 * Stock check before a delivery is edited or cancelled: the units taken out must still be on the shelf.
 * $delta is product_id => change in packs (negative = taken out). Locks the stock rows until commit.
 * The database trigger blocks it too; this gives a message that names the product.
 * Returns the error message, or null.
 */
function check_stock_drop(PDO $pdo, int $locationId, array $delta, string $verb): ?string
{
    $st = $pdo->prepare(
        'SELECT p.sku, COALESCE(ls.current_stock, 0) AS current_stock
           FROM products p
           LEFT JOIN location_stock ls ON ls.product_id = p.product_id AND ls.location_id = ?
          WHERE p.product_id = ? FOR UPDATE'
    );
    foreach ($delta as $pid => $d) {
        if ($d >= 0) {
            continue;
        }
        $st->execute([$locationId, $pid]);
        $row = $st->fetch();
        if ($row && (int)$row['current_stock'] + $d < 0) {
            return 'Cannot ' . $verb . ': ' . $row['sku'] . ' has only ' . (int)$row['current_stock']
                . ' in stock, so ' . -$d . ' cannot be taken out (some units were already sold).';
        }
    }
    return null;
}


// ---------------------------------------------------------------------
// Module 3: Sales and stock adjustment
// ---------------------------------------------------------------------
const ADJ_TYPES = ['damaged' => 'Damaged', 'expired' => 'Expired', 'count' => 'Count variance'];
const NOTE_MAX  = 120;

/** A posted text value, or '' when the field is missing or not text (e.g. sent as an array). */
function in_str($v): string
{
    return is_string($v) ? trim($v) : '';
}

/** product_id => SKU of the products that can still be sold, in product order. */
function active_skus(PDO $pdo): array
{
    $rows = $pdo->query('SELECT product_id, sku FROM products WHERE is_active = 1 ORDER BY product_id')->fetchAll();
    return array_column($rows, 'sku', 'product_id');
}

/** "1 unit", "3 units" */
function units_text(int $n): string
{
    return $n . ' unit' . ($n === 1 ? '' : 's');
}

/**
 * Check a posted quantity (SQAP TC3-01): a whole number from 1 to 999999.
 * $for names the line, e.g. ' for LUB-005'. Returns the error message, or null.
 */
function qty_error(string $qty, string $for = ''): ?string
{
    if ($qty === '' || (preg_match('/^[+-]?\d+$/', $qty) && (int)$qty < 1)) {
        return 'Quantity must be at least 1' . $for . '.';
    }
    if (!preg_match('/^\d+$/', $qty)) {
        return 'Quantity must be a whole number' . $for . '.';
    }
    if (strlen(ltrim($qty, '0')) > 6) {
        return 'Quantity must be 999999 or less' . $for . '.';
    }
    return null;
}

/**
 * The product lines of a sale.
 * At least one line, every line an active product (or one already on this sale), no product twice,
 * quantity a whole number of at least 1. The selling price is never read from the form:
 * the page uses the product's price, or the price already saved on the sale.
 *
 * @return array [?string $error, array $items (product_id => qty)]
 */
function validate_sale_lines(PDO $pdo, $rows, array $alsoAllowed = []): array
{
    if (!is_array($rows)) {
        $rows = [];
    }
    $prods = $pdo->query('SELECT product_id, sku, is_active FROM products')->fetchAll();
    $prods = array_column($prods, null, 'product_id');

    $items = [];
    foreach ($rows as $r) {
        if (!is_array($r)) {
            continue;
        }
        $pid = in_str($r['product_id'] ?? '');
        $qty = in_str($r['qty'] ?? '');
        if ($pid === '' && $qty === '') {
            continue;                                    // a completely blank line is ignored
        }
        if (
            !preg_match('/^\d{1,9}$/', $pid) || !isset($prods[(int)$pid])
            || ((int)$prods[(int)$pid]['is_active'] !== 1 && !in_array((int)$pid, $alsoAllowed, true))
        ) {
            return ['Select a product on every line, or remove the empty line.', []];
        }
        $pid = (int)$pid;
        $sku = $prods[$pid]['sku'];
        if (isset($items[$pid])) {
            return [$sku . ' appears twice. Combine it into one line.', []];
        }
        if (($m = qty_error($qty, ' for ' . $sku)) !== null) {
            return [$m, []];
        }
        $items[$pid] = (int)$qty;
    }
    if (!$items) {
        return ['Add at least one product to the sale.', []];
    }
    return [null, $items];
}

/**
 * Validate a sale. Used by BOTH Add and Edit so each rule is written once.
 * On Edit the location is fixed (pass it as $fixedLoc): a sale cannot move to another location,
 * and $keepProducts are the products already on the sale (allowed even if no longer active).
 *
 * @return array [array $errors (field => message), array $clean values]
 */
function validate_sale(
    PDO $pdo,
    array $in,
    array $allowedLocs,
    ?int $fixedLoc,
    array $keepProducts,
    string $today
): array {
    $err = [];
    $v   = [];

    $v['sale_date'] = in_str($in['sale_date'] ?? '');
    if (($m = check_date($v['sale_date'], 'sale date', $today)) !== null) {
        $err['sale_date'] = $m;
    }

    $v['location_id'] = $fixedLoc ?? check_location($in['location_id'] ?? '', $allowedLocs);
    if ($v['location_id'] === null) {
        $err['location_id'] = 'Select the location where the sale was made.';
    }

    [$lineErr, $v['items']] = validate_sale_lines($pdo, $in['items'] ?? [], $keepProducts);
    if ($lineErr !== null) {
        $err['items'] = $lineErr;
    }

    return [$err, $v];
}

/**
 * Validate a damaged / expired write-off.
 * Location, date (not in the future), reason, an active product, a whole-number quantity of at least 1
 * and a note are required. Whether the units are in stock is checked later, with the stock row locked.
 *
 * @return array [array $errors (field => message), array $clean values]
 */
function validate_writeoff(PDO $pdo, array $in, array $allowedLocs, string $today): array
{
    $err = [];
    $v   = [];

    $v['location_id'] = check_location($in['location_id'] ?? '', $allowedLocs);
    if ($v['location_id'] === null) {
        $err['location_id'] = 'Select the location.';
    }

    $v['adj_date'] = in_str($in['adj_date'] ?? '');
    if (($m = check_date($v['adj_date'], 'date', $today)) !== null) {
        $err['adj_date'] = $m;
    }

    $v['reason'] = in_str($in['reason'] ?? '');
    if ($v['reason'] !== 'damaged' && $v['reason'] !== 'expired') {
        $err['reason'] = 'Choose damaged or expired.';
    }

    $skus = active_skus($pdo);
    $pid  = in_str($in['product_id'] ?? '');
    if (!preg_match('/^\d{1,9}$/', $pid) || !isset($skus[(int)$pid])) {
        $err['product_id'] = 'Select the product.';
    } else {
        $v['product_id'] = (int)$pid;
        $v['sku']        = $skus[(int)$pid];
    }

    $qty = in_str($in['qty'] ?? '');
    if (($m = qty_error($qty)) !== null) {
        $err['qty'] = $m;
    } else {
        $v['qty'] = (int)$qty;
    }

    $v['note'] = in_str($in['note'] ?? '');
    if ($v['note'] === '') {
        $err['note'] = 'Enter a note explaining the damage or expiry.';
    } elseif (text_len($v['note']) > NOTE_MAX) {
        $err['note'] = 'The note must be ' . NOTE_MAX . ' characters or less.';
    }

    return [$err, $v];
}

/**
 * Validate a physical stock count (one location at a time).
 * Location and date are required. A product left blank was not counted; a count is a whole number of 0 or more;
 * at least one product must be counted. The variance and its remark are checked with check_count_lines()
 * once the stock rows are locked, because the variance depends on the stock at that moment.
 *
 * @return array [array $errors, array $clean values]
 *   $errors['items'] is a list of messages and $errors['bad'] is product_id => 'count' | 'remark'.
 *   $clean['lines'] is product_id => [count, sys (system balance the counter saw), remark].
 */
function validate_count(PDO $pdo, array $in, array $allowedLocs, string $today): array
{
    $err  = [];
    $v    = ['lines' => []];
    $msgs = [];
    $bad  = [];

    $v['location_id'] = check_location($in['location_id'] ?? '', $allowedLocs);
    if ($v['location_id'] === null) {
        $err['location_id'] = 'Select the location you are counting.';
    }

    $v['count_date'] = in_str($in['count_date'] ?? '');
    if (($m = check_date($v['count_date'], 'count date', $today)) !== null) {
        $err['count_date'] = $m;
    }

    $counts  = is_array($in['counts'] ?? null) ? $in['counts'] : [];
    $remarks = is_array($in['remarks'] ?? null) ? $in['remarks'] : [];
    $sys     = is_array($in['sys'] ?? null) ? $in['sys'] : [];
    foreach (active_skus($pdo) as $pid => $sku) {
        $c = in_str($counts[$pid] ?? '');
        if ($c === '') {
            continue;                                    // not counted
        }
        if (!preg_match('/^\d{1,6}$/', $c)) {
            $msgs[] = 'Physical count for ' . $sku . ' must be a whole number of 0 or more.';
            $bad[$pid] = 'count';
            continue;
        }
        $r = in_str($remarks[$pid] ?? '');
        if (text_len($r) > NOTE_MAX) {
            $msgs[] = 'The remark for ' . $sku . ' must be ' . NOTE_MAX . ' characters or less.';
            $bad[$pid] = 'remark';
            continue;
        }
        $s = in_str($sys[$pid] ?? '');
        $v['lines'][$pid] = [
            'count'  => (int)$c,
            'sys'    => preg_match('/^\d{1,9}$/', $s) ? (int)$s : null,
            'remark' => $r,
        ];
    }
    if (!$msgs && !$v['lines'] && $v['location_id'] !== null) {
        $msgs[] = 'Enter the physical count for at least one product.';
    }
    if ($msgs) {
        $err['items'] = $msgs;
        $err['bad']   = $bad;
    }
    return [$err, $v];
}

/**
 * Current stock of these products at a location, locked until commit (product_id => packs).
 * A product without a stock row has 0.
 */
function lock_stock(PDO $pdo, int $locationId, array $productIds): array
{
    $productIds = array_values(array_unique(array_map('intval', $productIds)));
    $out = array_fill_keys($productIds, 0);
    if (!$productIds) {
        return $out;
    }
    $st = $pdo->prepare(
        'SELECT product_id, current_stock FROM location_stock
          WHERE location_id = ? AND product_id IN (' . implode(',', array_fill(0, count($productIds), '?')) . ')
            FOR UPDATE'
    );
    $st->execute(array_merge([$locationId], $productIds));
    foreach ($st as $r) {
        $out[(int)$r['product_id']] = (int)$r['current_stock'];
    }
    return $out;
}

/**
 * A sale cannot take more units than the location has. When a sale is edited,
 * the units it already took count as available again.
 * $new and $old are product_id => qty. Returns the error message, or null.
 */
function check_sale_stock(array $stock, array $new, array $old, array $skus, string $where): ?string
{
    foreach ($new as $pid => $q) {
        $avail = ($stock[$pid] ?? 0) + ($old[$pid] ?? 0);
        if ($q > $avail) {
            return 'Only ' . units_text($avail) . ' of ' . ($skus[$pid] ?? '?') . ' '
                . ($avail === 1 ? 'is' : 'are') . ' '
                . (isset($old[$pid]) ? 'available' : 'in stock') . ' at ' . $where . '. Reduce the quantity.';
        }
    }
    return null;
}

/**
 * After the stock rows are locked: every counted product must still have the system balance
 * the counter saw, and a count that differs from it needs a remark.
 *
 * @return array [array $messages, array $bad (product_id => 'count' | 'remark')]
 */
function check_count_lines(array $lines, array $stock, array $skus): array
{
    $msgs = [];
    $bad  = [];
    foreach ($lines as $pid => $l) {
        $now = $stock[$pid] ?? 0;
        if ($l['sys'] !== $now) {
            $msgs[] = 'The system balance of ' . $skus[$pid] . ' changed to ' . $now
                . ' while you were counting. Check the count and confirm again.';
            $bad[$pid] = 'count';
            continue;
        }
        $d = $l['count'] - $now;
        if ($d !== 0 && $l['remark'] === '') {
            $msgs[] = 'Explain the variance of ' . sprintf('%+d', $d) . ' for ' . $skus[$pid] . ' in the remark.';
            $bad[$pid] = 'remark';
        }
    }
    return [$msgs, $bad];
}

/**
 * A random value for this response. Only <script> and <style> tags that carry it may run,
 * so text injected into the page cannot run as script even if it is not escaped.
 */
function csp_nonce(): string
{
    static $nonce = null;
    return $nonce ??= base64_encode(random_bytes(16));
}

/** Strict Content-Security-Policy: scripts and styles only from this site or with the nonce. */
function send_csp(): void
{
    $n = csp_nonce();
    header(
        "Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-$n'; style-src 'self' 'nonce-$n'; "
        . "img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; "
        . "form-action 'self'; frame-ancestors 'none'"
    );
}

/**
 * Undo an open transaction without throwing. If the database connection was lost,
 * rollBack() itself fails; MySQL has already discarded the unfinished transaction,
 * so that second error is ignored instead of ending the page with a fatal error.
 */
function rollback_quietly(PDO $pdo): void
{
    try {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    } catch (PDOException $ex) {
        // connection gone: nothing was committed
    }
}

/**
 * Write a refused access attempt to the server log (Apache error.log in XAMPP),
 * with the user, the client address and what was asked for. Returns the line written.
 */
function log_denied(array $user, string $what): string
{
    $line = sprintf(
        'IPTB-LSMS access denied: user %d (%s, %s, location %s) from %s tried to %s',
        (int)($user['user_id'] ?? 0),
        (string)($user['email'] ?? '?'),
        (string)($user['role'] ?? '?'),
        (string)($user['location_code'] ?? 'all'),
        (string)($_SERVER['REMOTE_ADDR'] ?? 'cli'),
        preg_replace('/[\x00-\x1F\x7F]/', '?', $what)   // no line breaks: one attempt is one log line
    );
    error_log($line);
    return $line;
}

/**
 * The posted fields as flat name => value pairs (items[0][qty] => '3'), so a form can be
 * sent again from hidden inputs. Only text values are kept.
 */
function flatten_fields(array $in, string $prefix = ''): array
{
    $out = [];
    foreach ($in as $k => $v) {
        $name = $prefix === '' ? (string)$k : $prefix . '[' . $k . ']';
        if (is_array($v)) {
            $out += flatten_fields($v, $name);
        } elseif (is_string($v)) {
            $out[$name] = $v;
        }
    }
    return $out;
}
