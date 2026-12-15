<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/ImportCore.php';
require_once __DIR__ . '/../src/BatchImporter.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function createApiPdo(): PDO
{
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '5432';
    $db   = getenv('DB_NAME') ?: 'moodle_sync';
    $user = getenv('DB_USER') ?: 'postgres';
    $pass = getenv('DB_PASS') ?: 'postgres';

    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $db);
    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? 'health';

try {
    if ($method === 'GET' && $action === 'health') {
        echo json_encode([
            'status' => 'ok',
            'service' => 'moodle-enrolment-sync-api',
            'php_version' => PHP_VERSION,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($method === 'POST' && ($action === 'preview' || $action === 'import')) {
        $dryRun = ($action === 'preview') || filter_var($_POST['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $uploadedTmp = $_FILES['csv_file']['tmp_name'] ?? null;
        $uploadedName = $_FILES['csv_file']['name'] ?? 'upload.csv';

        if (!is_string($uploadedTmp) || $uploadedTmp === '' || !is_uploaded_file($uploadedTmp)) {
            http_response_code(400);
            echo json_encode([
                'error' => 'Missing or invalid csv_file upload.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $pdo = createApiPdo();
        $importer = new BatchImporter($pdo);
        $result = $importer->processCsv($uploadedTmp, $dryRun, basename((string) $uploadedName));

        if (($_GET['download'] ?? '') === 'rejects') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="rejects.csv"');
            $out = fopen('php://output', 'wb');
            if ($out !== false) {
                fputcsv($out, ['row_number', 'reason', 'raw_data']);
                foreach ($result['rejects'] as $reject) {
                    fputcsv($out, [
                        $reject['row_number'] ?? '',
                        $reject['reason'] ?? '',
                        is_array($reject['raw_data'] ?? null)
                            ? json_encode($reject['raw_data'], JSON_UNESCAPED_SLASHES)
                            : (string) ($reject['raw_data'] ?? ''),
                    ]);
                }
                fclose($out);
            }
            exit;
        }

        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code(404);
    echo json_encode([
        'error' => 'Endpoint not found.',
        'available_actions' => ['health', 'preview', 'import'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => $e->getMessage(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}
