<?php
// Module 4: Reports & Alerts — Generate report.
// The report itself is built and previewed client-side (assets/app.js); saving it writes the snapshot here.
require __DIR__ . '/_inc.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    m4_csrf_or_fail();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_report') {
        $report = json_decode((string)($_POST['report'] ?? ''), true);
        if (!is_array($report)) {
            m4_json(['ok' => false, 'error' => 'Nothing to save.']);
        }
        [$ok, $idOrError] = m4_save_report($pdo, $report, $me, $isAdmin, $allowed, $locByCode, m4_product_ids($pdo));
        m4_json($ok ? ['ok' => true, 'id' => $idOrError] : ['ok' => false, 'error' => $idOrError]);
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
<title>IPTB-LSMS · Generate report</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/style.css">
<?= session_bridge_script($me) ?>
</head>
<body data-page="generate">
<noscript>Please turn on JavaScript to use this prototype.</noscript>
<script src="../lsms.js"></script>
<script>const SEED = <?= json_encode($seed, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="assets/app.js"></script>
</body>
</html>
