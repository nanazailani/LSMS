<?php
// Module 4: Reports & Alerts — Alert settings (admin only to change; staff may still view them elsewhere).
require __DIR__ . '/_inc.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    m4_csrf_or_fail();
    if (!$isAdmin) {
        http_response_code(403);
        m4_json(['ok' => false, 'error' => 'Only the admin can change alert settings.']);
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'rule_save') {
        $mode   = (string)($_POST['mode'] ?? '');
        $buffer = (string)($_POST['buffer'] ?? '');
        $window = (string)($_POST['window'] ?? '');
        $mult   = (string)($_POST['mult'] ?? '');
        if (!in_array($mode, ['min', 'buffer'], true)) {
            m4_json(['ok' => false, 'error' => 'Choose a valid alert mode.']);
        }
        if (!preg_match('/^\d{1,3}$/', $buffer) || (int)$buffer > 100) {
            m4_json(['ok' => false, 'error' => 'Buffer must be a whole number from 0 to 100.']);
        }
        if (!in_array($window, ['7', '14', '30'], true)) {
            m4_json(['ok' => false, 'error' => 'Choose a valid averaging period.']);
        }
        if ($mult === '' || !is_numeric($mult) || (float)$mult < 1 || (float)$mult > 5) {
            m4_json(['ok' => false, 'error' => 'Re-order multiplier must be between 1 and 5.']);
        }
        $pdo->prepare('UPDATE alert_rules SET mode = ?, buffer_pct = ?, window_days = ?, reorder_multiplier = ?, updated_by = ? WHERE rule_id = 1')
            ->execute([$mode, (int)$buffer, (int)$window, round((float)$mult, 1), $me['user_id']]);
        m4_json(['ok' => true]);
    }

    if ($action === 'prod_save') {
        $items = is_array($_POST['items'] ?? null) ? $_POST['items'] : [];
        $ids   = m4_product_ids($pdo);
        $upd   = $pdo->prepare('UPDATE product_alert_settings SET custom_level = ?, is_enabled = ? WHERE product_id = ?');
        foreach ($ids as $pid) {
            $row = is_array($items[$pid] ?? null) ? $items[$pid] : [];
            $raw = trim((string)($row['level'] ?? ''));
            if ($raw !== '' && (!preg_match('/^\d{1,4}$/', $raw) || (int)$raw > 9999)) {
                m4_json(['ok' => false, 'error' => "Product $pid: alert level must be a whole number from 0 to 9999."]);
            }
            $upd->execute([$raw === '' ? null : (int)$raw, empty($row['enabled']) ? 0 : 1, $pid]);
        }
        m4_json(['ok' => true]);
    }

    if ($action === 'reset_settings') {
        $pdo->prepare('UPDATE alert_rules SET mode = ?, buffer_pct = ?, window_days = ?, reorder_multiplier = ?, updated_by = ? WHERE rule_id = 1')
            ->execute(['min', 20, 30, 2.0, $me['user_id']]);
        $pdo->exec('UPDATE product_alert_settings SET custom_level = NULL, is_enabled = 1');
        m4_json(['ok' => true]);
    }

    m4_json(['ok' => false, 'error' => 'Unknown action.']);
}

$seed = m4_build_seed($pdo, $allowed, $locations, $locById, $isAdmin);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>IPTB-LSMS · Alert settings</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/style.css">
<?= session_bridge_script($me) ?>
</head>
<body data-page="settings">
<noscript>Please turn on JavaScript to use this prototype.</noscript>
<script src="../lsms.js"></script>
<script>const SEED = <?= json_encode($seed, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="assets/app.js"></script>
</body>
</html>
