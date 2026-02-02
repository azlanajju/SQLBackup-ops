<?php
/**
 * Database dump endpoint (phpMyAdmin-style: PHP-only, no mysqldump)
 * POST/GET: username, password, db_name [, host]
 * Returns: SQL file download
 */

// Allow POST and GET; support JSON body
$input = array_merge($_GET, $_POST);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
    $json = json_decode(file_get_contents('php://input'), true);
    if (is_array($json)) {
        $input = array_merge($input, $json);
    }
}

$username = $input['username'] ?? null;
$password = $input['password'] ?? null;
$dbName   = $input['db_name'] ?? $input['dbname'] ?? null;
$host     = $input['host'] ?? 'localhost';

// Validate required fields
$missing = [];
if (empty($username)) $missing[] = 'username';
if (empty($dbName))  $missing[] = 'db_name';

if (!empty($missing)) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(400);
    echo json_encode([
        'ok'    => false,
        'error' => 'Missing parameters: ' . implode(', ', $missing),
        'usage' => 'Send username, password, db_name (and optionally host) in request body or query.',
    ]);
    exit;
}

// Connect to database (same way phpMyAdmin does)
$db = @new mysqli($host, $username, $password, $dbName);

if ($db->connect_error) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode([
        'ok'    => false,
        'error' => 'Database connection failed.',
        'detail' => $db->connect_error,
    ]);
    exit;
}

$db->set_charset('utf8mb4');

// Temp file to write SQL (stream to file so we don't blow memory on large DBs)
$tmpFile = tempnam(sys_get_temp_dir(), 'dump_') . '.sql';
$fh = fopen($tmpFile, 'wb');
if (!$fh) {
    $db->close();
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Failed to create temp file.']);
    exit;
}

function writeSql($fh, $sql) {
    fwrite($fh, $sql);
}

// ---- Header (like phpMyAdmin export) ----
writeSql($fh, "-- phpMyAdmin-style SQL Dump\n");
writeSql($fh, "-- Generated: " . date('Y-m-d H:i:s') . "\n");
writeSql($fh, "-- Database: " . $dbName . "\n\n");
writeSql($fh, "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n");
writeSql($fh, "SET time_zone = \"+00:00\";\n\n");
writeSql($fh, "/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n");
writeSql($fh, "/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;\n");
writeSql($fh, "/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;\n");
writeSql($fh, "/*!40101 SET NAMES utf8mb4 */;\n\n");
writeSql($fh, "/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;\n");
writeSql($fh, "/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;\n");
writeSql($fh, "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n\n");

// USE database
writeSql($fh, "USE `" . $db->real_escape_string($dbName) . "`;\n\n");

// ---- Tables (base tables only) ----
$tablesResult = $db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
if (!$tablesResult) {
    fclose($fh);
    @unlink($tmpFile);
    $db->close();
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Failed to list tables.', 'detail' => $db->error]);
    exit;
}

$tableKey = "Tables_in_{$dbName}";
while ($row = $tablesResult->fetch_array()) {
    $table = $row[0];

    // DROP TABLE + CREATE TABLE
    writeSql($fh, "\n-- --------------------------------------------------------\n\n");
    writeSql($fh, "-- Table structure for `{$table}`\n\n");
    writeSql($fh, "DROP TABLE IF EXISTS `" . $db->real_escape_string($table) . "`;\n");

    $createResult = $db->query("SHOW CREATE TABLE `" . $db->real_escape_string($table) . "`");
    if ($createResult && $createRow = $createResult->fetch_assoc()) {
        writeSql($fh, $createRow['Create Table'] . ";\n\n");
    }

    // Data: use unbuffered query and batch INSERTs (like phpMyAdmin) to avoid memory issues
    $result = @$db->query("SELECT * FROM `" . $db->real_escape_string($table) . "`", MYSQLI_USE_RESULT);
    if ($result) {
        if ($result->num_rows > 0) {
            $columns = [];
            $colResult = $db->query("SHOW COLUMNS FROM `" . $db->real_escape_string($table) . "`");
            while ($c = $colResult->fetch_assoc()) {
                $columns[] = $c['Field'];
            }
            $colList = '`' . implode('`, `', array_map([$db, 'real_escape_string'], $columns)) . '`';

            writeSql($fh, "-- Dumping data for table `{$table}`\n\n");
            $batch = [];
            $batchSize = 100;
            while ($row = $result->fetch_assoc()) {
                $values = [];
                foreach ($columns as $col) {
                    $v = $row[$col];
                    if ($v === null) {
                        $values[] = 'NULL';
                    } else {
                        $values[] = "'" . $db->real_escape_string($v) . "'";
                    }
                }
                $batch[] = "(" . implode(", ", $values) . ")";
                if (count($batch) >= $batchSize) {
                    writeSql($fh, "INSERT INTO `" . $db->real_escape_string($table) . "` ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n\n");
                    $batch = [];
                }
            }
            if (!empty($batch)) {
                writeSql($fh, "INSERT INTO `" . $db->real_escape_string($table) . "` ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n\n");
            }
        }
        $result->free();
    }
}

// ---- Views (after tables) ----
$viewsResult = $db->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'");
if ($viewsResult) {
    while ($row = $viewsResult->fetch_array()) {
        $view = $row[0];
        writeSql($fh, "\n-- --------------------------------------------------------\n\n");
        writeSql($fh, "-- View structure for `{$view}`\n\n");
        writeSql($fh, "DROP TABLE IF EXISTS `" . $db->real_escape_string($view) . "`;\n");
        writeSql($fh, "DROP VIEW IF EXISTS `" . $db->real_escape_string($view) . "`;\n");

        $createResult = $db->query("SHOW CREATE VIEW `" . $db->real_escape_string($view) . "`");
        if ($createResult && $createRow = $createResult->fetch_assoc()) {
            writeSql($fh, $createRow['Create View'] . ";\n\n");
        }
    }
}

// ---- Triggers ----
$triggersResult = $db->query("SHOW TRIGGERS FROM `" . $db->real_escape_string($dbName) . "`");
if ($triggersResult) {
    while ($tr = $triggersResult->fetch_assoc()) {
        $triggerName = $tr['Trigger'];
        $createResult = @$db->query("SHOW CREATE TRIGGER `" . $db->real_escape_string($triggerName) . "`");
        if ($createResult && $cr = $createResult->fetch_array()) {
            writeSql($fh, "\n-- Trigger: {$triggerName}\n");
            writeSql($fh, "DROP TRIGGER IF EXISTS `" . $db->real_escape_string($triggerName) . "`;\n");
            writeSql($fh, "DELIMITER ;;\n");
            writeSql($fh, $cr[2] . ";;\n"); // CREATE TRIGGER statement
            writeSql($fh, "DELIMITER ;\n\n");
        }
    }
}

// ---- Stored procedures and functions (routines) ----
$routinesResult = $db->query("
    SELECT ROUTINE_NAME, ROUTINE_TYPE, DTD_IDENTIFIER
    FROM INFORMATION_SCHEMA.ROUTINES
    WHERE ROUTINE_SCHEMA = '" . $db->real_escape_string($dbName) . "'
");
if ($routinesResult) {
    while ($r = $routinesResult->fetch_assoc()) {
        $name = $r['ROUTINE_NAME'];
        $type = strtoupper($r['ROUTINE_TYPE']);
        $createResult = $db->query("SHOW CREATE {$type} `" . $db->real_escape_string($name) . "`");
        if ($createResult && $cr = $createResult->fetch_array()) {
            writeSql($fh, "\n-- {$type}: {$name}\n");
            writeSql($fh, "DROP {$type} IF EXISTS `" . $db->real_escape_string($name) . "`;\n");
            writeSql($fh, "DELIMITER ;;\n");
            writeSql($fh, $cr[2] . ";;\n");
            writeSql($fh, "DELIMITER ;\n\n");
        }
    }
}

// ---- Events ----
$eventsResult = $db->query("
    SELECT EVENT_NAME FROM INFORMATION_SCHEMA.EVENTS
    WHERE EVENT_SCHEMA = '" . $db->real_escape_string($dbName) . "'
");
if ($eventsResult) {
    while ($e = $eventsResult->fetch_assoc()) {
        $name = $e['EVENT_NAME'];
        $createResult = $db->query("SHOW CREATE EVENT `" . $db->real_escape_string($name) . "`");
        if ($createResult && $ce = $createResult->fetch_array()) {
            writeSql($fh, "\n-- Event: {$name}\n");
            writeSql($fh, "DROP EVENT IF EXISTS `" . $db->real_escape_string($name) . "`;\n");
            writeSql($fh, "DELIMITER ;;\n");
            writeSql($fh, $ce[3] . ";;\n");
            writeSql($fh, "DELIMITER ;\n\n");
        }
    }
}

// ---- Footer ----
writeSql($fh, "/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n");
writeSql($fh, "/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;\n");
writeSql($fh, "/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;\n");
writeSql($fh, "/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n");
writeSql($fh, "/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;\n");
writeSql($fh, "/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;\n");

fclose($fh);
$db->close();

$fileSize = filesize($tmpFile);
if ($fileSize === 0) {
    @unlink($tmpFile);
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Export produced empty file.']);
    exit;
}

$filename = preg_replace('/[^a-zA-Z0-9_-]/', '_', $dbName) . '_' . date('Y-m-d_His') . '.sql';

// Save to /backups folder only (no browser download)
$backupsDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'backups';
if (!is_dir($backupsDir)) {
    if (!@mkdir($backupsDir, 0755, true)) {
        @unlink($tmpFile);
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Could not create backups folder.']);
        exit;
    }
}
$backupPath = $backupsDir . DIRECTORY_SEPARATOR . $filename;
if (!@copy($tmpFile, $backupPath)) {
    @unlink($tmpFile);
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not write to backups folder.']);
    exit;
}
@unlink($tmpFile);

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok'       => true,
    'message'  => 'Backup saved to backups folder.',
    'file'     => $filename,
    'path'     => 'backups/' . $filename,
]);
exit;
