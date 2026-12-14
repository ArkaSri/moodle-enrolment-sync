<?php
declare(strict_types=1);

final class ImportCore
{
    private const ALLOWED_ROLES = ['student', 'teacher', 'assistant'];
    private const ALLOWED_STATUSES = ['active', 'suspended'];
    private const SOURCE_TZ = 'Pacific/Auckland';

    public function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public function normalizeName(string $name): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
        return mb_convert_case($collapsed, MB_CASE_TITLE, 'UTF-8');
    }

    public function isValidEmail(string $email): bool
    {
        if ($email === '' || substr_count($email, '@') !== 1) {
            return false;
        }
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function toUtcDateTime(string $localIsoString): ?DateTimeImmutable
    {
        $trimmed = trim($localIsoString);
        if ($trimmed === '') {
            return null;
        }

        try {
            $tz = new DateTimeZone(self::SOURCE_TZ);
            $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $trimmed, $tz)
                ?: new DateTimeImmutable($trimmed, $tz);
            return $dt->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{action: string, reason: string, normalized?: array<string, mixed>}
     */
    public function evaluateRow(array $row): array
    {
        $rawEmail = (string) ($row['email'] ?? '');
        $email = $this->normalizeEmail($rawEmail);
        $firstName = $this->normalizeName((string) ($row['first_name'] ?? ''));
        $lastName = $this->normalizeName((string) ($row['last_name'] ?? ''));
        $courseCode = strtoupper(trim((string) ($row['course_code'] ?? '')));
        $role = strtolower(trim((string) ($row['role'] ?? '')));
        $status = strtolower(trim((string) ($row['status'] ?? '')));
        $rawStartsAt = (string) ($row['starts_at'] ?? '');
        $rawEndsAt = (string) ($row['ends_at'] ?? '');
        $rawUpdatedAt = (string) ($row['source_updated_at'] ?? '');

        // 1. invalid_email
        if (!$this->isValidEmail($email)) {
            return ['action' => 'skip', 'reason' => 'invalid_email'];
        }

        // 2. missing_field
        if (
            $firstName === '' ||
            $lastName === '' ||
            $courseCode === '' ||
            !in_array($role, self::ALLOWED_ROLES, true) ||
            !in_array($status, self::ALLOWED_STATUSES, true) ||
            trim($rawStartsAt) === '' ||
            trim($rawEndsAt) === '' ||
            trim($rawUpdatedAt) === ''
        ) {
            return ['action' => 'skip', 'reason' => 'missing_field'];
        }

        // 3. bad_date
        $startsUtc = $this->toUtcDateTime($rawStartsAt);
        $endsUtc = $this->toUtcDateTime($rawEndsAt);
        $updatedUtc = $this->toUtcDateTime($rawUpdatedAt);
        if ($startsUtc === null || $endsUtc === null || $updatedUtc === null) {
            return ['action' => 'skip', 'reason' => 'bad_date'];
        }

        // 4. ends_before_start
        if ($endsUtc < $startsUtc) {
            return ['action' => 'skip', 'reason' => 'ends_before_start'];
        }

        return [
            'action' => 'create',
            'reason' => 'ok',
            'normalized' => [
                'email' => $email,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'course_code' => $courseCode,
                'role' => $role,
                'status' => $status,
                'starts_at_utc' => $startsUtc->format(DATE_ATOM),
                'ends_at_utc' => $endsUtc->format(DATE_ATOM),
                'source_updated_at_utc' => $updatedUtc->format(DATE_ATOM),
                'notes' => trim((string) ($row['notes'] ?? '')),
            ],
        ];
    }
}
