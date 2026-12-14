<?php
declare(strict_types=1);

require_once __DIR__ . '/ImportCore.php';

final class BatchImporter
{
    private const CHUNK_SIZE = 500;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ImportCore $core = new ImportCore()
    ) {}

    /**
     * @return array{
     *   summary: array<string, int|bool>,
     *   preview_rows: array<int, array<string, mixed>>,
     *   rejects: array<int, array<string, mixed>>
     * }
     */
    public function processCsv(string $csvPath, bool $dryRun = true, string $filename = 'upload.csv'): array
    {
        if (!is_readable($csvPath)) {
            throw new RuntimeException("CSV file is not readable: {$csvPath}");
        }

        $handle = fopen($csvPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Failed to open CSV file: {$csvPath}");
        }

        $headerRow = fgetcsv($handle);
        if (!is_array($headerRow) || $headerRow === []) {
            fclose($handle);
            throw new RuntimeException("CSV file is missing a valid header row.");
        }

        $headers = array_map(static fn($h): string => strtolower(trim((string) $h)), $headerRow);

        $seenKeys = [];
        $seenRoleByPair = [];
        $latestUpdatedByKey = [];
        $previewRows = [];
        $rejects = [];

        $summary = [
            'dry_run' => $dryRun,
            'total_rows' => 0,
            'create' => 0,
            'update' => 0,
            'unchanged' => 0,
            'skip' => 0,
            'conflict' => 0,
        ];

        $batchId = null;
        if (!$dryRun) {
            $stmtBatch = $this->pdo->prepare(
                "INSERT INTO import_batches (filename, status) VALUES (:filename, 'running') RETURNING id"
            );
            $stmtBatch->execute([':filename' => $filename]);
            $batchId = (int) $stmtBatch->fetchColumn();
            $this->pdo->beginTransaction();
        }

        try {
            $chunk = [];
            while (($rawRow = fgetcsv($handle)) !== false) {
                if ($rawRow === [null] || $rawRow === []) {
                    continue;
                }

                $summary['total_rows']++;
                $assoc = [];
                foreach ($headers as $idx => $colName) {
                    if ($colName !== '') {
                        $assoc[$colName] = $rawRow[$idx] ?? '';
                    }
                }

                $eval = $this->core->evaluateRow($assoc);
                if ($eval['action'] !== 'create' || !isset($eval['normalized'])) {
                    $summary['skip']++;
                    $rejects[] = [
                        'row_number' => $summary['total_rows'],
                        'reason' => $eval['reason'],
                        'raw' => $assoc,
                    ];
                    continue;
                }

                $norm = $eval['normalized'];
                $pairKey = $norm['email'] . '|' . $norm['course_code'];
                $fullKey = $pairKey . '|' . $norm['role'];

                // Role conflict within file for same (email, course_code)
                if (isset($seenRoleByPair[$pairKey]) && $seenRoleByPair[$pairKey] !== $norm['role']) {
                    $summary['conflict']++;
                    $rejects[] = [
                        'row_number' => $summary['total_rows'],
                        'reason' => 'role_conflict_in_file',
                        'raw' => $assoc,
                    ];
                    continue;
                }
                $seenRoleByPair[$pairKey] = $norm['role'];

                // Duplicate within file for same (email, course_code, role)
                if (isset($seenKeys[$fullKey])) {
                    $summary['skip']++;
                    $rejects[] = [
                        'row_number' => $summary['total_rows'],
                        'reason' => 'duplicate_in_file',
                        'raw' => $assoc,
                    ];
                    continue;
                }
                $seenKeys[$fullKey] = true;

                // Stale source within file
                $incomingTs = strtotime((string) $norm['source_updated_at_utc']) ?: 0;
                if (isset($latestUpdatedByKey[$fullKey]) && $incomingTs < $latestUpdatedByKey[$fullKey]) {
                    $summary['skip']++;
                    $rejects[] = [
                        'row_number' => $summary['total_rows'],
                        'reason' => 'stale_source',
                        'raw' => $assoc,
                    ];
                    continue;
                }
                $latestUpdatedByKey[$fullKey] = $incomingTs;

                $chunk[] = [
                    'row_number' => $summary['total_rows'],
                    'data' => $norm,
                ];

                if (count($chunk) >= self::CHUNK_SIZE) {
                    $this->flushChunk($chunk, $dryRun, $summary, $previewRows);
                    $chunk = [];
                }
            }

            if ($chunk !== []) {
                $this->flushChunk($chunk, $dryRun, $summary, $previewRows);
            }

            if (!$dryRun && $batchId !== null) {
                $this->pdo->commit();
                $stmtDone = $this->pdo->prepare(
                    "UPDATE import_batches
                     SET status = 'completed',
                         total_rows = :total_rows,
                         created_count = :created_count,
                         updated_count = :updated_count,
                         unchanged_count = :unchanged_count,
                         skipped_count = :skipped_count,
                         conflict_count = :conflict_count,
                         finished_at = NOW()
                     WHERE id = :id"
                );
                $stmtDone->execute([
                    ':id' => $batchId,
                    ':total_rows' => $summary['total_rows'],
                    ':created_count' => $summary['create'],
                    ':updated_count' => $summary['update'],
                    ':unchanged_count' => $summary['unchanged'],
                    ':skipped_count' => $summary['skip'],
                    ':conflict_count' => $summary['conflict'],
                ]);
            }
        } catch (Throwable $e) {
            if (!$dryRun && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (!$dryRun && $batchId !== null) {
                $stmtFail = $this->pdo->prepare("UPDATE import_batches SET status = 'failed', finished_at = NOW() WHERE id = :id");
                $stmtFail->execute([':id' => $batchId]);
            }
            throw $e;
        } finally {
            fclose($handle);
        }

        return [
            'summary' => $summary,
            'preview_rows' => $previewRows,
            'rejects' => $rejects,
        ];
    }

    /**
     * @param array<int, array{row_number: int, data: array<string, mixed>}> $chunk
     * @param array<string, int|bool> $summary
     * @param array<int, array<string, mixed>> $previewRows
     */
    private function flushChunk(array $chunk, bool $dryRun, array &$summary, array &$previewRows): void
    {
        $stmtSelect = $this->pdo->prepare(
            "SELECT first_name, last_name, role, status, starts_at, ends_at, source_updated_at, notes
             FROM enrolments
             WHERE email = :email AND course_code = :course_code
             LIMIT 1"
        );

        foreach ($chunk as $item) {
            $d = $item['data'];
            $stmtSelect->execute([
                ':email' => $d['email'],
                ':course_code' => $d['course_code'],
            ]);
            $existing = $stmtSelect->fetch(PDO::FETCH_ASSOC);

            if ($existing === false) {
                $summary['create']++;
                $previewRows[] = [
                    'row_number' => $item['row_number'],
                    'action' => 'create',
                    'email' => $d['email'],
                    'course_code' => $d['course_code'],
                    'role' => $d['role'],
                ];

                if (!$dryRun) {
                    $stmtIns = $this->pdo->prepare(
                        "INSERT INTO enrolments
                         (email, first_name, last_name, course_code, role, status, starts_at, ends_at, source_updated_at, notes)
                         VALUES
                         (:email, :first_name, :last_name, :course_code, :role, :status, :starts_at, :ends_at, :source_updated_at, :notes)"
                    );
                    $stmtIns->execute([
                        ':email' => $d['email'],
                        ':first_name' => $d['first_name'],
                        ':last_name' => $d['last_name'],
                        ':course_code' => $d['course_code'],
                        ':role' => $d['role'],
                        ':status' => $d['status'],
                        ':starts_at' => $d['starts_at_utc'],
                        ':ends_at' => $d['ends_at_utc'],
                        ':source_updated_at' => $d['source_updated_at_utc'],
                        ':notes' => $d['notes'] !== '' ? $d['notes'] : null,
                    ]);
                }
                continue;
            }

            $existingTs = strtotime((string) $existing['source_updated_at']) ?: 0;
            $incomingTs = strtotime((string) $d['source_updated_at_utc']) ?: 0;

            if ($incomingTs < $existingTs) {
                $summary['skip']++;
                $previewRows[] = [
                    'row_number' => $item['row_number'],
                    'action' => 'skip',
                    'reason' => 'stale_source',
                    'email' => $d['email'],
                    'course_code' => $d['course_code'],
                ];
                continue;
            }

            $isChanged =
                (string) $existing['first_name'] !== (string) $d['first_name'] ||
                (string) $existing['last_name'] !== (string) $d['last_name'] ||
                (string) $existing['role'] !== (string) $d['role'] ||
                (string) $existing['status'] !== (string) $d['status'] ||
                (string) ($existing['notes'] ?? '') !== (string) $d['notes'];

            if (!$isChanged && $incomingTs === $existingTs) {
                $summary['unchanged']++;
                $previewRows[] = [
                    'row_number' => $item['row_number'],
                    'action' => 'unchanged',
                    'email' => $d['email'],
                    'course_code' => $d['course_code'],
                ];
                continue;
            }

            $summary['update']++;
            $previewRows[] = [
                'row_number' => $item['row_number'],
                'action' => 'update',
                'email' => $d['email'],
                'course_code' => $d['course_code'],
                'role' => $d['role'],
            ];

            if (!$dryRun) {
                $stmtUpd = $this->pdo->prepare(
                    "UPDATE enrolments
                     SET first_name = :first_name,
                         last_name = :last_name,
                         role = :role,
                         status = :status,
                         starts_at = :starts_at,
                         ends_at = :ends_at,
                         source_updated_at = :source_updated_at,
                         notes = :notes,
                         updated_at = NOW()
                     WHERE email = :email AND course_code = :course_code"
                );
                $stmtUpd->execute([
                    ':email' => $d['email'],
                    ':course_code' => $d['course_code'],
                    ':first_name' => $d['first_name'],
                    ':last_name' => $d['last_name'],
                    ':role' => $d['role'],
                    ':status' => $d['status'],
                    ':starts_at' => $d['starts_at_utc'],
                    ':ends_at' => $d['ends_at_utc'],
                    ':source_updated_at' => $d['source_updated_at_utc'],
                    ':notes' => $d['notes'] !== '' ? $d['notes'] : null,
                ]);
            }
        }
    }
}
