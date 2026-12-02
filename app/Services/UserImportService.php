<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Throwable;

/**
 * Bulk onboarding from the NNMFB Loan Portal user export.
 *
 * Each created account follows UserController::store: a generated temporary
 * password, must_change_password, and UserOnboardingService::sendWelcomeEmail.
 * That mail is sent immediately (not queued). This host has no always-on
 * worker, and the temporary password must not sit in the jobs table.
 *
 * Rows whose status is inactive are skipped. They are not created and no
 * welcome email is sent. Creating an inactive account would store a password
 * nobody was given.
 */
class UserImportService
{
    public const HEADERS = [
        'name',
        'email',
        'phone',
        'role',
        'branch',
        'staff_id',
        'officer_code',
        'status',
    ];

    public const REPORT_COLUMNS = [
        'row_number',
        'name',
        'email',
        'phone',
        'role',
        'mapped_role',
        'branch',
        'resolved_branch',
        'staff_id',
        'officer_code',
        'status',
        'outcome',
        'reason',
        'welcome_email',
    ];

    /** Posted map value: ignore this loan-portal role. */
    public const ROLE_SKIP = '__skip__';

    /**
     * Loan-portal Spatie role => portal role it clearly corresponds to.
     * Null means there is no clear portal role, so the dropdown starts on skip.
     * super_admin is listed so it is recognized, and is never used as a default.
     *
     * @var array<string, ?string>
     */
    public const LOAN_PORTAL_ROLES = [
        'super_admin' => 'super_admin',
        'admin' => 'admin',
        'relationship_manager' => null,
        'supervisor' => 'supervisor',
        'enterprise_risk' => null,
        'audit' => 'auditor',
        'md_ceo' => 'md_ceo',
        'fincon' => null,
        'disbursement_officer' => null,
        'customer_service_officer' => null,
    ];

    public const MAX_ROWS = 1000;

    public function __construct(
        private UserOnboardingService $onboarding,
        private AuditService $audit,
    ) {}

    public function templateCsv(): string
    {
        return $this->toCsv([self::HEADERS]);
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, counts: array<string, int>}  $result
     */
    public function reportCsv(array $result): string
    {
        $lines = [self::REPORT_COLUMNS];
        foreach ($result['rows'] as $row) {
            $public = $this->publicRow($row);
            $lines[] = array_map(
                fn (string $column) => (string) ($public[$column] ?? ''),
                self::REPORT_COLUMNS,
            );
        }

        return $this->toCsv($lines);
    }

    /**
     * @return list<array{row_number: int, name: string, email: string, phone: string, role: string, branch: string, staff_id: string, officer_code: string, status: string}>
     */
    public function parse(string $contents): array
    {
        if (str_starts_with($contents, "PK\x03\x04")) {
            throw new InvalidArgumentException('This file is an Excel workbook. Save it as CSV and upload that. This portal has no spreadsheet package, so .xlsx and .xls are not accepted.');
        }

        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
        if (! mb_check_encoding($contents, 'UTF-8')) {
            throw new InvalidArgumentException('The file must be UTF-8 encoded CSV.');
        }

        $contents = str_replace(["\r\n", "\r"], "\n", $contents);
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new InvalidArgumentException('The file could not be read.');
        }
        fwrite($handle, $contents);
        rewind($handle);

        $header = fgetcsv($handle);
        if ($header === false || $header === [null]) {
            fclose($handle);
            throw new InvalidArgumentException('The file is empty. Expected header: '.implode(',', self::HEADERS));
        }

        $header = array_map(function ($cell) {
            $cell = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cell) ?? (string) $cell;

            return strtolower(trim($cell));
        }, $header);
        if ($header !== self::HEADERS) {
            fclose($handle);
            throw new InvalidArgumentException('The header row must be exactly: '.implode(',', self::HEADERS));
        }

        $rows = [];
        $line = 1;
        while (($data = fgetcsv($handle)) !== false) {
            $line++;
            if ($data === [null] || (count($data) === 1 && trim((string) ($data[0] ?? '')) === '')) {
                continue;
            }

            if (count($data) < count(self::HEADERS)) {
                fclose($handle);
                throw new InvalidArgumentException('Row '.$line.' does not have enough columns. Expected '.implode(',', self::HEADERS).'.');
            }

            $record = $this->fieldsFromCsvRecord($data);
            $record['row_number'] = $line;
            $blank = true;
            foreach (self::HEADERS as $column) {
                if ($record[$column] !== '') {
                    $blank = false;
                    break;
                }
            }
            if ($blank) {
                continue;
            }

            $rows[] = $record;
            if (count($rows) > self::MAX_ROWS) {
                fclose($handle);
                throw new InvalidArgumentException('The file has more than '.self::MAX_ROWS.' data rows. Split it and import in batches.');
            }
        }
        fclose($handle);

        if ($rows === []) {
            throw new InvalidArgumentException('The file has a header but no data rows.');
        }

        return $rows;
    }

    /**
     * The role column may contain commas. Extra CSV fields are the unquoted
     * pieces of that column; branch, staff_id, officer_code, and status stay at the end.
     *
     * @param  list<string|null>  $data
     * @return array{name: string, email: string, phone: string, role: string, branch: string, staff_id: string, officer_code: string, status: string}
     */
    private function fieldsFromCsvRecord(array $data): array
    {
        $data = array_map(fn ($cell) => trim((string) $cell), $data);
        $roleParts = array_slice($data, 3, count($data) - 7);

        return [
            'name' => $data[0],
            'email' => $data[1],
            'phone' => $data[2],
            'role' => implode(',', $roleParts),
            'branch' => $data[count($data) - 4],
            'staff_id' => $data[count($data) - 3],
            'officer_code' => $data[count($data) - 2],
            'status' => $data[count($data) - 1],
        ];
    }

    /**
     * @return array<string, ?string>
     */
    private function loanPortalMap(): array
    {
        $map = [];
        foreach (self::LOAN_PORTAL_ROLES as $name => $target) {
            $map[$this->normalizeRole($name)] = $target;
        }

        return $map;
    }

    public function normalizeRole(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace('_', ' ', $value);
        $value = preg_replace('/[^a-z0-9 ]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    public function roleInputKey(string $normalizedRole): string
    {
        return rtrim(strtr(base64_encode($normalizedRole), '+/', '-_'), '=');
    }

    public function decodeRoleInputKey(string $key): ?string
    {
        if ($key === '' || ! preg_match('/^[A-Za-z0-9\-_]+$/', $key)) {
            return null;
        }

        $encoded = strtr($key, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $decoded = base64_decode($encoded, true);
        if (! is_string($decoded) || $decoded === '' || ! mb_check_encoding($decoded, 'UTF-8')) {
            return null;
        }

        return $decoded;
    }

    /**
     * Portal role to pre-select for one loan-portal Spatie role name.
     * Unknown names, names with no clear portal role, and super_admin all start on skip.
     * This never returns super_admin.
     *
     * @param  list<string>  $assignable
     */
    public function defaultRoleChoice(string $incomingRaw, array $assignable): string
    {
        $key = $this->normalizeRole($incomingRaw);
        $known = $this->loanPortalMap();
        if (! array_key_exists($key, $known)) {
            return self::ROLE_SKIP;
        }

        $target = $known[$key];
        if ($target === null || $target === User::ROLE_SUPER_ADMIN) {
            return self::ROLE_SKIP;
        }
        if (! in_array($target, $assignable, true)) {
            return self::ROLE_SKIP;
        }

        return $target;
    }

    /**
     * Split a role cell into unique Spatie role names. Commas separate multiple roles.
     *
     * @return list<array{raw: string, key: string}>
     */
    public function roleTokens(string $role): array
    {
        $tokens = [];
        foreach (preg_split('/\s*,\s*/', $role) ?: [] as $part) {
            $part = trim($part);
            $key = $this->normalizeRole($part);
            if ($key === '' || isset($tokens[$key])) {
                continue;
            }
            $tokens[$key] = ['raw' => $part, 'key' => $key];
        }

        return array_values($tokens);
    }

    /**
     * @param  list<string>  $assignable
     */
    public function roleHint(string $incomingRaw, array $assignable): string
    {
        $key = $this->normalizeRole($incomingRaw);
        $known = $this->loanPortalMap();
        if (! array_key_exists($key, $known) || $known[$key] === null) {
            return 'No clear portal role. Left on skip until you choose one.';
        }

        $target = $known[$key];
        if ($target === User::ROLE_SUPER_ADMIN) {
            return 'Left on skip. Super Admin is never selected automatically.';
        }

        $label = User::roleOptions()[$target] ?? $target;
        if (! in_array($target, $assignable, true)) {
            return 'Corresponds to '.$label.', which you cannot assign. Left on skip.';
        }

        return 'Pre-filled as '.$label.'.';
    }

    /**
     * Default a loan-portal role label onto a portal role when the names match.
     * Returns null when nothing matches, or when more than one role matches.
     * Not used to pre-fill the import: loan-portal names use defaultRoleChoice().
     *
     * @param  list<string>  $allowedRoles
     */
    public function suggestedRole(string $incomingRaw, array $allowedRoles): ?string
    {
        $incoming = $this->normalizeRole($incomingRaw);
        if ($incoming === '') {
            return null;
        }

        $allowed = array_fill_keys($allowedRoles, true);
        $tiers = ['key' => [], 'label' => [], 'segment' => []];

        foreach (User::roleOptions() as $key => $label) {
            if (! isset($allowed[$key])) {
                continue;
            }

            $plain = trim((string) preg_replace('/\s*\([^)]*\)/', '', $label));
            if ($incoming === $this->normalizeRole($key)) {
                $tiers['key'][$key] = $key;
            }
            if ($incoming === $this->normalizeRole($label) || $incoming === $this->normalizeRole($plain)) {
                $tiers['label'][$key] = $key;
            }

            foreach (preg_split('/\s*\/\s*/', $plain) ?: [] as $part) {
                $partNorm = $this->normalizeRole($part);
                if ($partNorm !== '' && mb_strlen($partNorm) >= 3 && $incoming === $partNorm) {
                    $tiers['segment'][$key] = $key;
                }
            }
        }

        foreach (['key', 'label', 'segment'] as $tier) {
            if (count($tiers[$tier]) === 1) {
                return array_key_first($tiers[$tier]);
            }
            if (count($tiers[$tier]) > 1) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string>  $roleMap  normalized incoming role => portal role, ROLE_SKIP, or ''
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     summary: array{new: int, skipped: int, error: int},
     *     roles: list<array<string, mixed>>,
     *     unknown_branches: list<string>,
     *     branch_fallback: ?int
     * }
     */
    public function classify(array $rows, array $roleMap, ?int $branchFallbackId, User $actor): array
    {
        $assignable = $actor->assignableRoles();
        $branches = Branch::query()->orderBy('id')->get();
        $fallback = $branchFallbackId
            ? $branches->firstWhere('id', $branchFallbackId)
            : null;

        $existingEmails = [];
        foreach (User::query()->pluck('email') as $email) {
            $existingEmails[mb_strtolower((string) $email)] = true;
        }
        $existingStaff = [];
        foreach (User::query()->whereNotNull('staff_id')->where('staff_id', '!=', '')->pluck('staff_id') as $staffId) {
            $existingStaff[mb_strtolower((string) $staffId)] = true;
        }

        $distinct = [];
        foreach ($rows as $row) {
            foreach ($this->roleTokens((string) ($row['role'] ?? '')) as $token) {
                if (! isset($distinct[$token['key']])) {
                    $distinct[$token['key']] = ['label' => $token['raw'], 'count' => 0];
                }
                $distinct[$token['key']]['count']++;
            }
        }

        $resolvedMap = [];
        $roleChoices = [];
        foreach ($distinct as $norm => $meta) {
            if (array_key_exists($norm, $roleMap)) {
                $choice = (string) $roleMap[$norm];
            } else {
                $choice = $this->defaultRoleChoice($meta['label'], $assignable);
            }
            if ($choice === User::ROLE_SUPER_ADMIN && ! array_key_exists($norm, $roleMap)) {
                $choice = self::ROLE_SKIP;
            }
            if ($choice !== self::ROLE_SKIP && $choice !== '' && ! in_array($choice, $assignable, true)) {
                $choice = '';
            }
            $resolvedMap[$norm] = $choice;
            $roleChoices[] = [
                'key' => $norm,
                'label' => $meta['label'],
                'input' => $this->roleInputKey($norm),
                'count' => $meta['count'],
                'selected' => $choice,
                'hint' => $this->roleHint($meta['label'], $assignable),
            ];
        }

        $seenEmails = [];
        $claimedStaff = [];
        $unknownBranches = [];
        $classified = [];
        $summary = ['new' => 0, 'skipped' => 0, 'error' => 0];

        foreach ($rows as $source) {
            $row = $this->blankRow($source);

            $decision = $this->decideRow(
                $row,
                $resolvedMap,
                $branches,
                $fallback,
                $existingEmails,
                $existingStaff,
                $seenEmails,
                $claimedStaff,
                $unknownBranches,
            );

            $summary[$decision['outcome']]++;
            $classified[] = $decision;
        }

        return [
            'rows' => $classified,
            'summary' => $summary,
            'roles' => $roleChoices,
            'unknown_branches' => array_values($unknownBranches),
            'branch_fallback' => $fallback?->id,
        ];
    }

    /**
     * Create every row classified as new. Each user is its own transaction.
     * Welcome mail is sent after that transaction commits. One mail failure
     * does not roll back the account or stop the rest of the batch.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string>  $roleMap
     * @return array{
     *     filename: ?string,
     *     counts: array{created: int, skipped: int, failed: int, welcome_failed: int},
     *     welcome_failed_emails: list<string>,
     *     rows: list<array<string, mixed>>
     * }
     */
    public function commit(array $rows, array $roleMap, ?int $branchFallbackId, User $actor, ?string $filename = null): array
    {
        $classified = $this->classify($rows, $roleMap, $branchFallbackId, $actor);
        $results = [];
        $pendingMail = [];
        $counts = ['created' => 0, 'skipped' => 0, 'failed' => 0, 'welcome_failed' => 0];

        foreach ($classified['rows'] as $row) {
            if ($row['outcome'] === 'skipped') {
                $counts['skipped']++;
                $row['welcome_email'] = 'not_sent';
                $results[] = $this->publicRow($row);

                continue;
            }
            if ($row['outcome'] === 'error') {
                $counts['failed']++;
                $row['outcome'] = 'failed';
                $row['welcome_email'] = 'not_sent';
                $results[] = $this->publicRow($row);

                continue;
            }

            try {
                $created = DB::transaction(function () use ($row, $actor) {
                    return $this->createImportedUser($row, $actor);
                });
            } catch (Throwable $e) {
                $counts['failed']++;
                $row['outcome'] = 'failed';
                $row['reason'] = $this->failureReason($e);
                $row['welcome_email'] = 'not_sent';
                $this->logRowFailure($row, $e);
                $results[] = $this->publicRow($row);

                continue;
            }

            if ($created['status'] === 'skipped') {
                $counts['skipped']++;
                $row['outcome'] = 'skipped';
                $row['reason'] = $created['reason'];
                $row['welcome_email'] = 'not_sent';
                $results[] = $this->publicRow($row);

                continue;
            }

            if ($created['status'] !== 'created' || ! $created['user'] instanceof User) {
                $counts['failed']++;
                $row['outcome'] = 'failed';
                $row['reason'] = $created['reason'] !== '' ? $created['reason'] : 'Could not create this user.';
                $row['welcome_email'] = 'not_sent';
                $results[] = $this->publicRow($row);

                continue;
            }

            $counts['created']++;
            $row['outcome'] = 'created';
            $row['user_id'] = $created['user']->id;
            $row['welcome_email'] = 'not_sent';
            $results[] = $this->publicRow($row);
            $pendingMail[] = [
                'index' => count($results) - 1,
                'user' => $created['user'],
                'plain' => $created['plain'],
            ];
        }

        $welcomeFailedEmails = [];
        foreach ($pendingMail as $item) {
            $ok = $this->onboarding->sendWelcomeEmail($item['user'], $item['plain'], $actor);
            $index = $item['index'];
            if ($ok) {
                $results[$index]['welcome_email'] = 'sent';
            } else {
                $counts['welcome_failed']++;
                $welcomeFailedEmails[] = (string) $results[$index]['email'];
                $results[$index]['welcome_email'] = 'failed';
                $results[$index]['reason'] = trim($results[$index]['reason'].' Welcome email could not be sent.');
            }
            unset($item['plain']);
        }
        unset($pendingMail);

        $report = [
            'filename' => $filename,
            'counts' => $counts,
            'welcome_failed_emails' => $welcomeFailedEmails,
            'rows' => array_map(fn (array $row) => $this->publicRow($row), $results),
        ];

        try {
            $this->audit->log('users_imported', $actor, null, null, null, [
                'filename' => $filename,
                'created' => $counts['created'],
                'skipped' => $counts['skipped'],
                'failed' => $counts['failed'],
                'welcome_email_failed' => $counts['welcome_failed'],
            ]);
        } catch (Throwable $e) {
            Log::error('[import] Failed to write users_imported audit', [
                'exception' => $e::class,
            ]);
        }

        return $report;
    }

    /**
     * Same fields as the single-user create screen when the password is left blank.
     *
     * @param  array<string, mixed>  $row
     * @return array{status: string, reason: string, user: ?User, plain: ?string}
     */
    private function createImportedUser(array $row, User $actor): array
    {
        $email = (string) $row['email'];
        $staffId = (string) ($row['staff_id'] ?? '');
        $role = (string) ($row['mapped_role'] ?? '');

        if (! in_array($role, $actor->assignableRoles(), true)) {
            return [
                'status' => 'failed',
                'reason' => 'You cannot assign that role.',
                'user' => null,
                'plain' => null,
            ];
        }

        if ($this->emailTaken($email)) {
            return [
                'status' => 'skipped',
                'reason' => 'Email already exists.',
                'user' => null,
                'plain' => null,
            ];
        }

        if ($staffId !== '' && $this->staffIdTaken($staffId)) {
            return [
                'status' => 'failed',
                'reason' => 'Staff ID already exists.',
                'user' => null,
                'plain' => null,
            ];
        }

        $plain = $this->onboarding->generateTemporaryPassword();

        $user = User::query()->create([
            'name' => $row['name'],
            'email' => $email,
            'staff_id' => $staffId !== '' ? $staffId : null,
            'branch_id' => $row['branch_id'] ?: null,
            'phone' => ($row['phone'] ?? '') !== '' ? $row['phone'] : null,
            'password' => Hash::make($plain),
            'is_active' => true,
            'is_demo' => false,
            'must_change_password' => true,
            'password_changed_at' => null,
        ]);

        $user->assignRole($role);

        $this->audit->log('user_created', $actor, $user, null, null, [
            'email' => $user->email,
            'role' => $role,
            'must_change_password' => true,
            'is_active' => true,
            'import' => true,
        ]);

        return [
            'status' => 'created',
            'reason' => (string) ($row['reason'] ?? ''),
            'user' => $user,
            'plain' => $plain,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $resolvedMap
     * @param  array<string, bool>  $existingEmails
     * @param  array<string, bool>  $existingStaff
     * @param  array<string, int>  $seenEmails
     * @param  array<string, int>  $claimedStaff
     * @param  array<string, string>  $unknownBranches
     * @return array<string, mixed>
     */
    private function decideRow(
        array $row,
        array $resolvedMap,
        $branches,
        ?Branch $fallback,
        array $existingEmails,
        array $existingStaff,
        array &$seenEmails,
        array &$claimedStaff,
        array &$unknownBranches,
    ): array {
        $name = $row['name'];
        $email = $row['email'];
        $emailKey = mb_strtolower($email);

        if ($email !== '' && $this->emailProblem($email) === null) {
            if (isset($seenEmails[$emailKey])) {
                return $this->finish($row, 'error', 'Duplicate email in this file (first seen on row '.$seenEmails[$emailKey].').');
            }
            $seenEmails[$emailKey] = $row['row_number'];
        }

        if ($name === '') {
            return $this->finish($row, 'error', 'Name is missing.');
        }
        if (mb_strlen($name) > 255) {
            return $this->finish($row, 'error', 'Name is too long.');
        }

        $emailProblem = $this->emailProblem($email);
        if ($emailProblem !== null) {
            return $this->finish($row, 'error', $emailProblem);
        }

        if (isset($existingEmails[$emailKey])) {
            return $this->finish($row, 'skipped', 'Email already exists.');
        }

        $status = $this->statusKind($row['status']);
        if ($status === 'missing') {
            return $this->finish($row, 'error', 'Status is missing. Use active or inactive.');
        }
        if ($status === 'unknown') {
            return $this->finish($row, 'error', 'Unrecognized status "'.$row['status'].'". Use active or inactive.');
        }
        if ($status === 'inactive') {
            return $this->finish($row, 'skipped', 'Status is inactive, so this row was not created and no welcome email was sent.');
        }

        if (mb_strlen($row['phone']) > 32) {
            return $this->finish($row, 'error', 'Phone is longer than 32 characters.');
        }
        if (mb_strlen($row['officer_code']) > 128) {
            return $this->finish($row, 'error', 'Officer code is too long.');
        }

        $roleDecision = $this->resolveRowRole($row['role'], $resolvedMap);
        if ($roleDecision['outcome'] !== 'ok') {
            return $this->finish($row, $roleDecision['outcome'], $roleDecision['reason']);
        }

        $row['mapped_role'] = $roleDecision['mapped_role'];
        if ($roleDecision['reason'] !== '') {
            $row['reason'] = trim($row['reason'].' '.$roleDecision['reason']);
        }

        $branchRaw = $row['branch'];
        if ($branchRaw !== '') {
            $match = $this->matchBranch($branchRaw, $branches);
            if ($match) {
                $row['branch_id'] = $match->id;
                $row['resolved_branch'] = $match->name;
            } else {
                $unknownBranches[$this->normalizeLabel($branchRaw)] = $branchRaw;
                if ($fallback) {
                    $row['branch_id'] = $fallback->id;
                    $row['resolved_branch'] = $fallback->name;
                    $row['reason'] = trim($row['reason'].' Branch "'.$branchRaw.'" was not found; using '.$fallback->name.'.');
                } else {
                    return $this->finish($row, 'error', 'Unknown branch "'.$branchRaw.'". Choose a fallback branch or fix the file.');
                }
            }
        }

        $staffId = $row['staff_id'];
        if ($staffId !== '') {
            if (mb_strlen($staffId) > 64) {
                return $this->finish($row, 'error', 'Staff ID is longer than 64 characters.');
            }
            $staffKey = mb_strtolower($staffId);
            if (isset($claimedStaff[$staffKey])) {
                return $this->finish($row, 'error', 'Duplicate staff ID in this file (first seen on row '.$claimedStaff[$staffKey].').');
            }
            if (isset($existingStaff[$staffKey])) {
                return $this->finish($row, 'error', 'Staff ID already exists.');
            }
            $claimedStaff[$staffKey] = $row['row_number'];
        }

        return $this->finish($row, 'new', (string) $row['reason']);
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private function blankRow(array $source): array
    {
        return [
            'row_number' => (int) ($source['row_number'] ?? 0),
            'name' => trim((string) ($source['name'] ?? '')),
            'email' => trim((string) ($source['email'] ?? '')),
            'phone' => trim((string) ($source['phone'] ?? '')),
            'role' => trim((string) ($source['role'] ?? '')),
            'branch' => trim((string) ($source['branch'] ?? '')),
            'staff_id' => trim((string) ($source['staff_id'] ?? '')),
            'officer_code' => trim((string) ($source['officer_code'] ?? '')),
            'status' => trim((string) ($source['status'] ?? '')),
            'mapped_role' => '',
            'resolved_branch' => '',
            'branch_id' => null,
            'outcome' => 'error',
            'reason' => '',
            'welcome_email' => 'not_sent',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function finish(array $row, string $outcome, string $reason): array
    {
        $row['outcome'] = $outcome;
        $row['reason'] = $reason;

        return $row;
    }

    /**
     * This portal stores one role per person. Skipped loan-portal roles are ignored.
     * A row with no remaining role is skipped. Two different portal roles is an error.
     *
     * @param  array<string, string>  $resolvedMap
     * @return array{outcome: string, reason: string, mapped_role: string}
     */
    private function resolveRowRole(string $role, array $resolvedMap): array
    {
        $tokens = $this->roleTokens($role);
        if ($tokens === []) {
            return ['outcome' => 'error', 'reason' => 'Role is missing.', 'mapped_role' => ''];
        }

        $portalRoles = [];
        $skipped = [];
        $unmapped = [];
        foreach ($tokens as $token) {
            $choice = $resolvedMap[$token['key']] ?? self::ROLE_SKIP;
            if ($choice === '') {
                $unmapped[] = $token['raw'];

                continue;
            }
            if ($choice === self::ROLE_SKIP) {
                $skipped[] = $token['raw'];

                continue;
            }
            $portalRoles[$choice][] = $token['raw'];
        }

        if ($unmapped !== []) {
            return [
                'outcome' => 'error',
                'reason' => 'Role "'.implode(', ', $unmapped).'" is not mapped. Choose a portal role or skip it.',
                'mapped_role' => '',
            ];
        }

        if ($portalRoles === []) {
            return [
                'outcome' => 'skipped',
                'reason' => 'Role "'.implode(', ', $skipped).'" was skipped.',
                'mapped_role' => '',
            ];
        }

        if (count($portalRoles) > 1) {
            $parts = [];
            foreach ($portalRoles as $portalRole => $incoming) {
                $parts[] = implode(', ', $incoming).' → '.(User::roleOptions()[$portalRole] ?? $portalRole);
            }

            return [
                'outcome' => 'error',
                'reason' => 'This row maps to more than one portal role ('.implode('; ', $parts).'). Skip the extra loan-portal roles or map them to the same role. This portal keeps one role per person.',
                'mapped_role' => '',
            ];
        }

        $mapped = (string) array_key_first($portalRoles);
        $reason = $skipped === []
            ? ''
            : 'Ignored loan-portal role '.implode(', ', $skipped).' (left on skip).';

        return ['outcome' => 'ok', 'reason' => $reason, 'mapped_role' => $mapped];
    }

    private function emailProblem(string $email): ?string
    {
        if ($email === '') {
            return 'Email is missing.';
        }

        $validator = Validator::make(
            ['email' => $email],
            ['email' => ['email', 'max:255']],
        );

        return $validator->fails() ? 'Email is not valid.' : null;
    }

    private function statusKind(string $status): string
    {
        $value = mb_strtolower(trim($status));
        if ($value === '') {
            return 'missing';
        }
        if ($value === 'active') {
            return 'active';
        }
        if ($value === 'inactive') {
            return 'inactive';
        }

        return 'unknown';
    }

    private function matchBranch(string $raw, $branches): ?Branch
    {
        $want = $this->normalizeLabel($raw);
        $matches = $branches->filter(fn (Branch $branch) => $this->normalizeLabel($branch->name) === $want)->values();
        if ($matches->isEmpty()) {
            return null;
        }

        $exact = $matches->first(fn (Branch $branch) => trim($branch->name) === trim($raw));

        return $exact ?: $matches->sortBy('id')->first();
    }

    private function normalizeLabel(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    private function emailTaken(string $email): bool
    {
        return User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->exists();
    }

    private function staffIdTaken(string $staffId): bool
    {
        return User::query()
            ->whereRaw('LOWER(staff_id) = ?', [mb_strtolower($staffId)])
            ->exists();
    }

    private function failureReason(Throwable $e): string
    {
        if ($e instanceof RoleDoesNotExist) {
            return 'The selected role is not available.';
        }
        if ($e instanceof QueryException) {
            $state = (string) ($e->errorInfo[0] ?? '');
            if (in_array($state, ['23000', '23505'], true)) {
                return 'Could not create this user because the email or staff ID is already in use.';
            }

            return 'Could not create this user because of a database error.';
        }

        return 'Could not create this user.';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function logRowFailure(array $row, Throwable $e): void
    {
        Log::error('[import] User row failed', [
            'row_number' => $row['row_number'] ?? null,
            'email_hash' => hash('sha256', mb_strtolower((string) ($row['email'] ?? ''))),
            'exception' => $e::class,
            'sqlstate' => $e instanceof QueryException ? ($e->errorInfo[0] ?? null) : null,
        ]);
    }

    /**
     * Drop anything that is not a report field. Passwords are never part of this list.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        $keep = [
            'row_number', 'name', 'email', 'phone', 'role', 'mapped_role', 'branch',
            'resolved_branch', 'branch_id', 'staff_id', 'officer_code', 'status',
            'outcome', 'reason', 'welcome_email', 'user_id',
        ];
        $public = [];
        foreach ($keep as $key) {
            if (array_key_exists($key, $row)) {
                $public[$key] = $row[$key];
            }
        }

        return $public;
    }

    /**
     * @param  list<list<string|int>>  $lines
     */
    private function toCsv(array $lines): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($lines as $line) {
            fputcsv($handle, $line);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv === false ? '' : $csv;
    }
}
