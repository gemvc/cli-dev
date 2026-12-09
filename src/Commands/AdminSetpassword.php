<?php

declare(strict_types=1);

namespace Gemvc\CLI\Commands;

use Gemvc\CLI\Command;
use Gemvc\Helper\ProjectHelper;

/**
 * Sets ADMIN_PASSWORD in the project .env for local system-page access.
 *
 * Encoding strategy (Symfony Dotenv compatible, verified):
 * - No apostrophe → single-quoted value (literal `\`, `$`, `"`, spaces, `#`, Unicode).
 * - Apostrophe present → concatenated segments: single-quoted runs plus `"'"` for each `'`.
 * - Reject empty passwords and passwords containing NUL / CR / LF.
 *
 * Passwords are not trimmed; only the input line terminator is removed.
 * Windows: password input may be echoed (no hidden stdin); documented limitation.
 *
 * Write policy (POSIX): exclusive temp file, chmod 0600 before any secret bytes,
 * replace via rename; destination ends at mode 0600 from the temp inode.
 * Atomic rename replaces the destination inode, so ownership follows the temp file
 * (typically the current euid/egid), not the previous destination owner.
 * Refuses replacement when the existing destination is not owner-writable or is
 * owned by a different uid (where detectable). Does not broaden permissions.
 * Final 0600 means a PHP runtime under a different system user cannot read .env
 * unless that user is the same as the CLI operator — operators must align users
 * deliberately; this command will not grant broader filesystem access.
 * Does not claim protection against arbitrary concurrent malicious FS changes.
 * Windows: rename best-effort; POSIX mode/ownership bits are not claimed.
 */
class AdminSetpassword extends Command
{
    private const MODE_SENSITIVE = 0600;

    private const TEMP_PREFIX = '.gemvc.tmp.';

    /**
     * Validate password bytes. Does not trim or transform.
     */
    protected function validatePassword(string $password): ?string
    {
        if ($password === '') {
            return 'Password cannot be empty';
        }
        if (str_contains($password, "\0") || str_contains($password, "\n") || str_contains($password, "\r")) {
            return 'Password contains unsupported control characters';
        }

        return null;
    }

    /**
     * Encode a validated password as a dotenv assignment value (quotes included).
     *
     * Uses Symfony Dotenv concatenation when apostrophes are present so combinations
     * such as apostrophe + backslash-quote round-trip without silent alteration.
     */
    protected function encodeDotenvValue(string $password): string
    {
        if (!str_contains($password, "'")) {
            return "'" . $password . "'";
        }

        $out = '';
        $len = strlen($password);
        $i = 0;
        while ($i < $len) {
            if ($password[$i] === "'") {
                $out .= "\"'\"";
                $i++;
                continue;
            }
            $start = $i;
            while ($i < $len && $password[$i] !== "'") {
                $i++;
            }
            $out .= "'" . substr($password, $start, $i - $start) . "'";
        }

        return $out;
    }

    /**
     * Build a full ADMIN_PASSWORD=… assignment statement (no trailing newline).
     */
    protected function buildAdminPasswordAssignment(string $password): string
    {
        return 'ADMIN_PASSWORD=' . $this->encodeDotenvValue($password);
    }

    protected function readEnvContent(string $envPath): ?string
    {
        if (is_link($envPath)) {
            $this->warning('Refusing to read .env through a symbolic link');

            return null;
        }
        if (!is_file($envPath)) {
            $this->warning(!file_exists($envPath)
                ? '.env file not found'
                : 'Failed to read .env file: destination is not a regular file');

            return null;
        }

        $envContent = file_get_contents($envPath);
        if ($envContent === false) {
            $this->warning('Failed to read .env file');

            return null;
        }

        return $envContent;
    }

    /**
     * Merge ADMIN_PASSWORD into existing .env content.
     *
     * Uses a Symfony-compatible statement scanner so assignment-like text inside
     * unrelated multiline quoted values is never treated as ADMIN_PASSWORD.
     *
     * @return string|null Merged content, or null when the file cannot be safely modified
     */
    protected function mergeAdminPassword(string $envContent, string $password): ?string
    {
        $assignment = $this->buildAdminPasswordAssignment($password);
        $scan = $this->scanEnvAssignments($envContent);
        if ($scan === null) {
            return null;
        }

        /** @var list<array{name: string, start: int, end: int}> $adminSpans */
        $adminSpans = [];
        $appEnvEnd = null;
        foreach ($scan as $stmt) {
            // Exact key match only (Symfony Dotenv keys are case-sensitive).
            if ($stmt['name'] === 'ADMIN_PASSWORD') {
                $adminSpans[] = $stmt;
            }
            if ($appEnvEnd === null && $stmt['name'] === 'APP_ENV') {
                $appEnvEnd = $stmt['end'];
            }
        }

        if ($adminSpans !== []) {
            $merged = $envContent;
            for ($i = count($adminSpans) - 1; $i >= 0; $i--) {
                $stmt = $adminSpans[$i];
                $merged = substr($merged, 0, $stmt['start']) . $assignment . substr($merged, $stmt['end']);
            }

            return $merged;
        }

        return $this->insertAdminPasswordAssignment($envContent, $assignment, $appEnvEnd);
    }

    /**
     * Insert ADMIN_PASSWORD after APP_ENV (when present) or append.
     * Uses a single detected EOL; never duplicates CR bytes.
     */
    protected function insertAdminPasswordAssignment(string $envContent, string $assignment, ?int $appEnvEnd): string
    {
        $eol = $this->detectEol($envContent);

        if ($appEnvEnd !== null) {
            $afterEol = $this->consumeEol($envContent, $appEnvEnd);
            if ($afterEol > $appEnvEnd) {
                return substr($envContent, 0, $afterEol) . $assignment . $eol . substr($envContent, $afterEol);
            }

            // APP_ENV at EOF without trailing newline.
            return substr($envContent, 0, $appEnvEnd) . $eol . $assignment . $eol;
        }

        if ($envContent === '') {
            return $assignment . $eol;
        }

        if ($this->endsWithEol($envContent)) {
            return $envContent . $assignment . $eol;
        }

        return $envContent . $eol . $assignment . $eol;
    }

    /**
     * Scan top-level dotenv assignments with Symfony-compatible quoting rules.
     *
     * @return list<array{name: string, start: int, end: int}>|null null when ambiguous/unsupported
     */
    protected function scanEnvAssignments(string $data): ?array
    {
        $n = strlen($data);
        $i = 0;
        $statements = [];

        while ($i < $n) {
            while ($i < $n && ($data[$i] === ' ' || $data[$i] === "\t")) {
                $i++;
            }

            if ($i >= $n) {
                break;
            }

            if ($data[$i] === "\n" || $data[$i] === "\r") {
                $i = $this->consumeEol($data, $i);
                continue;
            }

            if ($data[$i] === '#') {
                while ($i < $n && $data[$i] !== "\n" && $data[$i] !== "\r") {
                    $i++;
                }
                $i = $this->consumeEol($data, $i);
                continue;
            }

            $stmtStart = $i;

            if (
                $i + 6 <= $n
                && substr($data, $i, 6) === 'export'
                && ($i + 6 === $n || $data[$i + 6] === ' ' || $data[$i + 6] === "\t")
            ) {
                $i += 6;
                while ($i < $n && ($data[$i] === ' ' || $data[$i] === "\t")) {
                    $i++;
                }
                if ($i >= $n || $data[$i] === "\n" || $data[$i] === "\r" || $data[$i] === '#') {
                    $this->warning('Cannot safely update ADMIN_PASSWORD: unsupported export layout');

                    return null;
                }
            }

            if (preg_match('/(_?[A-Za-z][A-Za-z0-9_]*)/A', $data, $m, 0, $i) !== 1) {
                $this->warning('Cannot safely update ADMIN_PASSWORD: unsupported assignment layout');

                return null;
            }
            $name = $m[1];
            $i += strlen($name);

            if ($i < $n && ($data[$i] === ' ' || $data[$i] === "\t")) {
                $this->warning('Cannot safely update ADMIN_PASSWORD: whitespace after variable name is unsupported');

                return null;
            }

            if ($i >= $n || $data[$i] !== '=') {
                $this->warning('Cannot safely update ADMIN_PASSWORD: missing = in assignment');

                return null;
            }
            $i++;

            $valueEnd = $this->consumeDotenvValue($data, $i);
            if ($valueEnd === null) {
                $this->warning('Cannot safely update ADMIN_PASSWORD: existing assignment appears multiline or unclosed');

                return null;
            }

            $statements[] = [
                'name' => $name,
                'start' => $stmtStart,
                'end' => $valueEnd,
            ];

            $i = $this->skipSameLineCommentAndEol($data, $valueEnd);
        }

        return $statements;
    }

    /**
     * Consume a dotenv value starting at $offset (immediately after '=').
     * Mirrors Symfony Dotenv lexValue quoting/concatenation, preserving original EOLs.
     * Every loop iteration advances, terminates at EOL/comment, or returns null.
     *
     * @return int|null End offset (exclusive), or null on unclosed/unsupported value
     */
    protected function consumeDotenvValue(string $data, int $offset): ?int
    {
        $n = strlen($data);
        $i = $offset;

        if ($i < $n && ($data[$i] === ' ' || $data[$i] === "\t")) {
            // Symfony rejects whitespace before the value.
            return null;
        }

        if ($i >= $n || $this->isEolChar($data[$i]) || $data[$i] === '#') {
            return $i;
        }

        $guard = $n + 8;
        $steps = 0;
        do {
            if (++$steps > $guard) {
                return null;
            }
            $before = $i;

            if ($data[$i] === "'") {
                $i++;
                while ($i < $n && $data[$i] !== "'") {
                    $i++;
                }
                if ($i >= $n) {
                    return null;
                }
                $i++;
            } elseif ($data[$i] === '"') {
                $i++;
                while ($i < $n) {
                    if ($data[$i] === '"') {
                        $escaped = false;
                        if ($i > 0 && $data[$i - 1] === '\\') {
                            $backslashCount = 0;
                            $k = $i - 1;
                            while ($k >= 0 && $data[$k] === '\\') {
                                $backslashCount++;
                                $k--;
                            }
                            $escaped = ($backslashCount % 2) === 1;
                        }
                        if (!$escaped) {
                            break;
                        }
                    }
                    $i++;
                }
                if ($i >= $n) {
                    return null;
                }
                $i++;
            } else {
                $prev = $i > 0 ? $data[$i - 1] : '';
                while (
                    $i < $n
                    && !$this->isEolChar($data[$i])
                    && $data[$i] !== '"'
                    && $data[$i] !== "'"
                    && !(
                        ($prev === ' ' || $prev === "\t")
                        && $data[$i] === '#'
                    )
                ) {
                    if (
                        $data[$i] === '\\'
                        && isset($data[$i + 1])
                        && ($data[$i + 1] === '"' || $data[$i + 1] === "'")
                    ) {
                        $i++;
                    }
                    $prev = $data[$i];
                    $i++;
                }
                // Unquoted value ends at inline comment; do not re-enter the loop on '#'.
                if ($i < $n && $data[$i] === '#') {
                    break;
                }
            }

            if ($i === $before) {
                return null;
            }
        } while ($i < $n && !$this->isEolChar($data[$i]));

        return $i;
    }

    /**
     * @return int Offset after optional same-line comment and EOL
     */
    private function skipSameLineCommentAndEol(string $data, int $offset): int
    {
        $n = strlen($data);
        $i = $offset;
        while ($i < $n && ($data[$i] === ' ' || $data[$i] === "\t")) {
            $i++;
        }
        if ($i < $n && $data[$i] === '#') {
            while ($i < $n && !$this->isEolChar($data[$i])) {
                $i++;
            }
        }

        return $this->consumeEol($data, $i);
    }

    private function detectEol(string $content): string
    {
        if (str_contains($content, "\r\n")) {
            return "\r\n";
        }
        if (str_contains($content, "\r")) {
            return "\r";
        }

        return "\n";
    }

    private function isEolChar(string $char): bool
    {
        return $char === "\n" || $char === "\r";
    }

    private function endsWithEol(string $content): bool
    {
        return str_ends_with($content, "\n") || str_ends_with($content, "\r");
    }

    /**
     * Consume one EOL sequence at $offset (\r\n, \n, or \r). Returns unchanged offset if none.
     */
    private function consumeEol(string $data, int $offset): int
    {
        $n = strlen($data);
        if ($offset >= $n) {
            return $offset;
        }
        if ($data[$offset] === "\r") {
            if ($offset + 1 < $n && $data[$offset + 1] === "\n") {
                return $offset + 2;
            }

            return $offset + 1;
        }
        if ($data[$offset] === "\n") {
            return $offset + 1;
        }

        return $offset;
    }

    /**
     * Atomically replace destination. POSIX: exclusive temp + mode 0600 before secrets;
     * rename replaces the inode (ownership becomes that of the temp file). Never broadens
     * permissions; never logs secrets. Not a general defense against malicious concurrent FS races.
     *
     * @param string|null $expectedPreviousContent Content observed at read time (concurrent-change guard)
     */
    protected function writeEnvContentAtomically(
        string $envPath,
        string $envContent,
        ?string $expectedPreviousContent = null
    ): bool {
        clearstatcache(true, $envPath);

        if (is_link($envPath) || (file_exists($envPath) && !is_file($envPath)) || is_dir($envPath)) {
            $this->warning('Refusing to write .env: destination must be a regular file (not a symlink, directory, or special file)');

            return false;
        }

        $dir = dirname($envPath);
        if (is_link($dir) || !is_dir($dir) || !is_writable($dir)) {
            $this->warning('Refusing to write .env: destination directory is not writable');

            return false;
        }

        if ($expectedPreviousContent !== null) {
            if (!is_file($envPath)) {
                $this->warning('Refusing to write .env: destination disappeared during update');

                return false;
            }
            if (!$this->destinationOwnershipAndModeAllowReplace($envPath)) {
                return false;
            }
        } elseif (is_file($envPath)) {
            $this->warning('Refusing to write .env: destination already exists without a verified baseline');

            return false;
        }

        $tempPath = $dir . DIRECTORY_SEPARATOR . self::TEMP_PREFIX . bin2hex(random_bytes(8));
        $tempCreated = false;
        $fh = null;

        try {
            $fh = $this->openExclusiveTemp($tempPath);
            if ($fh === false) {
                $this->warning('Failed to create exclusive temporary file for .env update');

                return false;
            }
            $tempCreated = true;

            if (DIRECTORY_SEPARATOR !== '\\') {
                if (!@chmod($tempPath, self::MODE_SENSITIVE)) {
                    $this->warning('Failed to set restrictive permissions on temporary file');

                    return false;
                }
                clearstatcache(true, $tempPath);
                $modeNow = @fileperms($tempPath);
                if ($modeNow === false || (($modeNow & 0077) !== 0)) {
                    $this->warning('Temporary file permissions were not restrictive enough');

                    return false;
                }
            }

            $this->inspectTempFileBeforeSensitiveWrite($tempPath);

            $payload = $this->stagingPayload($envContent);
            $length = strlen($payload);
            if ($length === 0) {
                $this->warning('Incomplete write while staging .env update');

                return false;
            }
            $writtenBytes = $this->writeStagingBytes($fh, $payload);
            if ($writtenBytes === false || $writtenBytes !== $length) {
                $this->warning('Incomplete write while staging .env update');

                return false;
            }
            if (!fflush($fh)) {
                $this->warning('Failed to flush staged .env content');

                return false;
            }
            fclose($fh);
            $fh = null;

            $this->afterStagingClosed($tempPath);

            $verify = @file_get_contents($tempPath);
            if ($verify === false || !hash_equals($payload, $verify)) {
                $this->warning('Staged .env content verification failed');

                return false;
            }

            clearstatcache(true, $envPath);
            if (!$this->isReplaceableEnvDestination($envPath)) {
                $this->warning('Refusing to replace .env: destination changed during update');

                return false;
            }

            if ($expectedPreviousContent !== null) {
                if (!$this->destinationOwnershipAndModeAllowReplace($envPath)) {
                    return false;
                }
                $current = @file_get_contents($envPath);
                if ($current === false || !hash_equals($expectedPreviousContent, $current)) {
                    $this->warning('Refusing to replace .env: destination content changed during update');

                    return false;
                }
            }

            $this->beforeReplaceDestination($tempPath, $envPath);

            if (!@rename($tempPath, $envPath)) {
                $this->warning('Failed to replace .env file');

                return false;
            }
            $tempCreated = false;

            // rename installs the temp inode/mode (MODE_SENSITIVE on POSIX). No post-chmod broaden.

            return true;
        } catch (\Throwable $e) {
            $this->warning('Failed to update .env file');

            return false;
        } finally {
            if (is_resource($fh)) {
                fclose($fh);
            }
            if ($tempCreated) {
                $this->cleanupOwnedTemp($tempPath);
            }
        }
    }

    /**
     * Refuse intentionally read-only destinations and ownership-changing replaces when detectable.
     *
     * @phpstan-impure
     */
    private function destinationOwnershipAndModeAllowReplace(string $envPath): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return true;
        }

        clearstatcache(true, $envPath);
        $perms = @fileperms($envPath);
        if ($perms !== false && ($perms & 0200) === 0) {
            $this->warning('Refusing to replace .env: destination is not owner-writable');

            return false;
        }

        if (function_exists('posix_geteuid')) {
            $owner = @fileowner($envPath);
            $euid = posix_geteuid();
            if ($owner !== false && $owner !== $euid) {
                $this->warning('Refusing to replace .env: destination ownership differs from the current user');

                return false;
            }
        }

        return true;
    }

    /**
     * @phpstan-impure Depends on live filesystem state between staging and rename.
     */
    private function isReplaceableEnvDestination(string $envPath): bool
    {
        if (is_link($envPath)) {
            return false;
        }
        if ($envPath !== '' && !is_file($envPath) && file_exists($envPath)) {
            return false;
        }
        if (!is_file($envPath)) {
            return false;
        }

        return true;
    }

    /**
     * @internal Test seam / production open for exclusive temp creation.
     *
     * @return resource|false
     */
    protected function openExclusiveTemp(string $tempPath)
    {
        return @fopen($tempPath, 'x');
    }

    /**
     * @internal Test seam — observe temp mode immediately before sensitive bytes are written.
     */
    protected function inspectTempFileBeforeSensitiveWrite(string $tempPath): void
    {
    }

    /**
     * @internal Test seam — allow failure injection without mocking the whole write path.
     */
    protected function stagingPayload(string $envContent): string
    {
        return $envContent;
    }

    /**
     * @param resource $fh
     * @return int|false
     * @internal Test seam
     */
    protected function writeStagingBytes($fh, string $payload): int|false
    {
        return fwrite($fh, $payload);
    }

    /**
     * @internal Test seam — after temp is closed, before content verification.
     */
    protected function afterStagingClosed(string $tempPath): void
    {
    }

    /**
     * @internal Test seam — run immediately before rename (after concurrent-content checks).
     */
    protected function beforeReplaceDestination(string $tempPath, string $envPath): void
    {
    }

    /**
     * Delete only a temp file created by this operation (TEMP_PREFIX + our path).
     */
    private function cleanupOwnedTemp(string $tempPath): void
    {
        $base = basename($tempPath);
        if (!str_starts_with($base, self::TEMP_PREFIX)) {
            return;
        }
        if (is_file($tempPath) || is_link($tempPath)) {
            @unlink($tempPath);
        }
    }

    protected function updateEnvFile(string $envPath, string $password): bool
    {
        $validationError = $this->validatePassword($password);
        if ($validationError !== null) {
            $this->warning($validationError);

            return false;
        }

        $envContent = $this->readEnvContent($envPath);
        if ($envContent === null) {
            return false;
        }

        $merged = $this->mergeAdminPassword($envContent, $password);
        if ($merged === null) {
            return false;
        }

        return $this->writeEnvContentAtomically($envPath, $merged, $envContent);
    }

    /**
     * Read password from user input.
     * Unix: attempt hidden input via stty; always restore echo.
     * Windows: input may be visible — documented limitation.
     *
     * Only the trailing line terminator is removed; leading/trailing spaces are preserved.
     *
     * @return string|null null on EOF/failure
     */
    protected function readPassword(string $prompt): ?string
    {
        echo $prompt;

        $hidden = false;
        if (DIRECTORY_SEPARATOR !== '\\' && function_exists('shell_exec')) {
            shell_exec('stty -echo 2>/dev/null');
            $hidden = true;
        }

        try {
            $line = fgets(STDIN);
            if ($line === false) {
                return null;
            }

            return preg_replace("/(?:\r\n|\n|\r)\z/", '', $line) ?? $line;
        } finally {
            if ($hidden) {
                shell_exec('stty echo 2>/dev/null');
                echo "\n";
            }
        }
    }

    public function execute(): bool
    {
        try {
            $this->info('Setting admin password for system pages...');

            $rootDir = ProjectHelper::rootDir();
            $envPath = $rootDir . DIRECTORY_SEPARATOR . '.env';

            if (!file_exists($envPath)) {
                $this->warning(".env file not found. Please run 'gemvc init' first.");

                return false;
            }

            $password = $this->readPassword('Enter admin password: ');
            if ($password === null) {
                $this->warning('Failed to read password');

                return false;
            }

            $validationError = $this->validatePassword($password);
            if ($validationError !== null) {
                $this->warning($validationError);

                return false;
            }

            $confirmPassword = $this->readPassword('Confirm admin password: ');
            if ($confirmPassword === null) {
                $this->warning('Failed to read password confirmation');

                return false;
            }

            if ($password !== $confirmPassword) {
                $this->warning('Passwords do not match');

                return false;
            }

            if ($this->updateEnvFile($envPath, $password)) {
                $this->success('Admin password set successfully!', false);
                $this->info('You can now access system pages using this password.');

                return true;
            }

            return false;
        } catch (\Exception $e) {
            $this->warning('Failed to set admin password');

            return false;
        }
    }
}
