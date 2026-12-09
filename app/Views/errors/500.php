<?php $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Error · AI District</title><link rel="stylesheet" href="/assets/app.css?v=1"></head>
<body class="guest"><div class="empty"><h2>Something went wrong</h2><p class="muted"><?= $e($message) ?></p><?php if ($ref): ?><p class="muted">Reference: <code><?= $e($ref) ?></code></p><?php endif; ?><a class="btn" href="/">Back to AI District</a></div></body></html>
