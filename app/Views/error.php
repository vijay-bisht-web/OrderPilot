<?php
/** Friendly error page. Needs $status, $title, $message. Standalone: works even when the layout cannot load. */
$status  = (int) ($status ?? 500);
$home    = isset($_SESSION['admin_id']) ? '/' : '/login';
$nonce   = defined('CSP_NONCE') ? CSP_NONCE : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= htmlspecialchars((string) $title) ?> | OrderPilot</title>
    <style>
        :root { --ink:#062C30; --muted:#46686a; --accent:#0B6B6E; }
        * { box-sizing: border-box; }
        body { margin:0; min-height:100vh; min-height:100svh; display:grid; place-items:center; padding:16px;
               font-family: system-ui, "Segoe UI", Roboto, Arial, sans-serif; color:var(--ink);
               background: linear-gradient(135deg,#D9FAF6,#f0fdfb 60%,#e1f9f6); }
        .box { background:rgba(255,255,255,.8); border:1px solid rgba(9, 23, 71,.1); border-radius:20px; padding:40px 32px;
               max-width:420px; text-align:center; box-shadow:0 12px 40px rgba(11, 107, 110,.12); }
        .code { font-size:64px; font-weight:700; line-height:1; color:var(--accent); font-variant-numeric: tabular-nums; }
        h1 { font-size:20px; margin:12px 0 6px; }
        p { color:var(--muted); margin:0 0 24px; line-height:1.5; }
        a { display:inline-block; background:var(--accent); color:#fff; text-decoration:none; padding:11px 22px; border-radius:10px; font-weight:600; }
        a:focus-visible { outline:3px solid #2ED4C7; outline-offset:3px; }
    </style>
</head>
<body>
    <main class="box">
        <div class="code"><?= $status ?></div>
        <h1><?= htmlspecialchars((string) $title) ?></h1>
        <p><?= htmlspecialchars((string) $message) ?></p>
        <a href="<?= $home ?>">Back to home</a>
    </main>
</body>
</html>
