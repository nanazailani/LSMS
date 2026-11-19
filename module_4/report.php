<?php
// Module 4: Reports & Alerts — View one saved report.
require __DIR__ . '/_inc.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    m4_csrf_or_fail();
    if ((string)($_POST['action'] ?? '') === 'report_delete') {
        $err = m4_delete_report($pdo, (string)($_POST['id'] ?? ''), $allowed, $isAdmin);
        m4_json($err === null ? ['ok' => true] : ['ok' => false, 'error' => $err]);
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
<title>IPTB-LSMS · Report</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/style.css">
<?= session_bridge_script($me) ?>
</head>
<body data-page="report">
<noscript>Please turn on JavaScript to use this prototype.</noscript>
<script src="../lsms.js"></script>
<script>const SEED = <?= json_encode($seed, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="assets/app.js"></script>
</body>
</html>
