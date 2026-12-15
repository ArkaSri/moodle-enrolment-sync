<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/ImportCore.php';

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

$core = new ImportCore();

// 1. Uji normalisasi email & nama
assertSameValue('sri@example.com', $core->normalizeEmail('  SRI@Example.COM  '), 'normalizeEmail should trim and lowercase');
assertSameValue('Sri Wahyuningsih', $core->normalizeName('  sri   wahyuningsih  '), 'normalizeName should collapse spaces and title-case');

// 2. Uji validasi email
assertSameValue(true, $core->isValidEmail('student@moodle.org'), 'valid email should pass');
assertSameValue(false, $core->isValidEmail('bukan-email'), 'invalid email should fail');

// 3. Uji konversi waktu Pacific/Auckland ke UTC
$utc = $core->toUtcDateTime('2026-12-16T10:00:00');
assertSameValue(true, $utc !== null, 'valid Pacific/Auckland datetime should parse');
assertSameValue('UTC', $utc?->getTimezone()->getName(), 'converted datetime timezone should be UTC');

// 4. Uji evaluateRow untuk baris valid
$validResult = $core->evaluateRow([
    'email' => '  USER@EXAMPLE.COM ',
    'first_name' => '  budi ',
    'last_name' => ' santoso ',
    'course_code' => ' cs101 ',
    'role' => 'student',
    'status' => 'active',
    'starts_at' => '2026-12-16T08:00:00',
    'ends_at' => '2026-12-16T10:00:00',
    'source_updated_at' => '2026-12-15T12:00:00',
    'notes' => '  ok  ',
]);
assertSameValue('create', $validResult['action'], 'valid row should return create');
assertSameValue('ok', $validResult['reason'], 'valid row should return ok');
assertSameValue('CS101', $validResult['normalized']['course_code'] ?? null, 'course_code should be uppercased');

// 5. Uji evaluateRow untuk ends_before_start
$invalidRange = $core->evaluateRow([
    'email' => 'user@example.com',
    'first_name' => 'Budi',
    'last_name' => 'Santoso',
    'course_code' => 'CS101',
    'role' => 'student',
    'status' => 'active',
    'starts_at' => '2026-12-16T12:00:00',
    'ends_at' => '2026-12-16T10:00:00',
    'source_updated_at' => '2026-12-15T12:00:00',
]);
assertSameValue('skip', $invalidRange['action'], 'ends before start should be skipped');
assertSameValue('ends_before_start', $invalidRange['reason'], 'reason should be ends_before_start');

echo "All ImportCoreTest assertions passed.\n";
