<?php
/**
 * Download DB dump via GET
 * If query params include db creds (username, db_name) → redirect to dump endpoint to initiate download.
 * Otherwise show the form.
 */
$dumpUrl = 'http://localhost/backup_server/api/dump.php';

// If creds are in query string, redirect to dump endpoint → browser downloads the SQL file
if (!empty($_GET['username']) && !empty($_GET['db_name'])) {
    $url = $dumpUrl . '?' . http_build_query($_GET);
    header('Location: ' . $url);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Download DB Dump</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 420px; margin: 2rem auto; padding: 0 1rem; }
        h1 { font-size: 1.25rem; margin-bottom: 1rem; }
        label { display: block; margin-top: 0.75rem; font-weight: 500; }
        input { width: 100%; padding: 0.5rem; margin-top: 0.25rem; box-sizing: border-box; }
        button { margin-top: 1.25rem; padding: 0.6rem 1.25rem; background: #2563eb; color: #fff; border: none; border-radius: 6px; cursor: pointer; font-size: 1rem; }
        button:hover { background: #1d4ed8; }
        .note { font-size: 0.875rem; color: #666; margin-top: 1rem; }
    </style>
</head>
<body>
    <h1>Download database SQL dump</h1>
    <form action="<?= htmlspecialchars($dumpUrl) ?>" method="GET" target="_blank">
        <label for="username">Username</label>
        <input type="text" id="username" name="username" required placeholder="e.g. root">

        <label for="password">Password</label>
        <input type="password" id="password" name="password" placeholder="MySQL password">

        <label for="db_name">Database name</label>
        <input type="text" id="db_name" name="db_name" required placeholder="e.g. mydb">

        <label for="host">Host (optional)</label>
        <input type="text" id="host" name="host" value="localhost" placeholder="localhost">

        <button type="submit">Download SQL file</button>
    </form>
    <p class="note">Submits via GET to the dump endpoint; the SQL file will open in a new tab or download.</p>
</body>
</html>
