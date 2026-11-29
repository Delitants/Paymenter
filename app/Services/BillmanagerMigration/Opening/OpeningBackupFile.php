<?php

namespace App\Services\BillmanagerMigration\Opening;

use RuntimeException;

/** The original backup bytes, with optional kernel sealing by the native runner. */
final class OpeningBackupFile
{
    public const DESCRIPTOR = 200;

    public const SEALED_PATH = '/proc/self/fd/' . self::DESCRIPTOR;

    private const MAX_SEALED_BYTES = 2 * 1024 ** 3;

    /** @var resource|null */
    private $sealedFile = null;

    private ?array $identity = null;

    private ?array $fingerprint = null;

    public function __construct(private readonly string $path) {}

    public function usesSealedDescriptor(): bool
    {
        return $this->path === self::SEALED_PATH;
    }

    public function fingerprint(?int $maxBytes = null, bool $fresh = false): array
    {
        if (!$this->usesSealedDescriptor()) {
            return PrivateProofFile::fingerprint($this->path, 0, $maxBytes);
        }
        if (!$fresh && $this->fingerprint !== null) {
            $this->assertSealedCurrent($maxBytes);

            return $this->fingerprint;
        }

        return $this->fingerprint = $this->inspect(static function ($file, int $size): array {
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $file, $size) !== $size) {
                throw new RuntimeException('Incomplete sealed opening backup.');
            }

            return ['sha256' => hash_final($hash)];
        }, $maxBytes);
    }

    public function inspect(callable $consume, ?int $maxBytes = null): array
    {
        if (!$this->usesSealedDescriptor()) {
            return PrivateProofFile::inspect($this->path, 0, $consume, $maxBytes);
        }
        $this->assertSealedCurrent($maxBytes);
        $file = $this->sealedFile;
        $size = $this->identity['size'];
        if (!rewind($file)) {
            throw new RuntimeException('Sealed opening backup cannot be read.');
        }
        $result = $consume($file, $size);
        if (ftell($file) !== $size) {
            throw new RuntimeException('Incomplete sealed opening backup.');
        }
        $this->assertSealedCurrent($maxBytes);

        return [...$result, 'device' => $this->identity['dev'], 'inode' => $this->identity['ino']];
    }

    private function assertSealedCurrent(?int $maxBytes): void
    {
        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            throw new RuntimeException('A native root opening operator is required for sealed backups.');
        }
        $current = @fopen('php://fd/' . self::DESCRIPTOR, 'rb');
        if (!is_resource($current)) {
            throw new RuntimeException('The sealed opening backup descriptor is missing.');
        }
        try {
            $identity = self::identity($current);
            if ($identity['size'] > min($maxBytes ?? self::MAX_SEALED_BYTES, self::MAX_SEALED_BYTES)) {
                throw new RuntimeException('Sealed opening backup byte limit exceeded.');
            }
            if ($this->sealedFile !== null) {
                if ($identity !== $this->identity || self::identity($this->sealedFile) !== $identity) {
                    throw new RuntimeException('Sealed opening backup descriptor changed.');
                }

                return;
            }
            self::assertKernelSeals($current);
            // Keep the original inode alive for subsequent descriptor checks.
            $this->sealedFile = $current;
            $this->identity = $identity;
            $current = null;
        } finally {
            if (is_resource($current)) {
                fclose($current);
            }
        }
    }

    private static function identity($file): array
    {
        $info = fstat($file);
        if (!$info || ($info['mode'] & 0177777) !== 0100600 || $info['uid'] !== 0 || $info['gid'] !== 0 || $info['nlink'] !== 0 || $info['size'] <= 0) {
            throw new RuntimeException('A private anonymous opening backup file is required.');
        }

        return array_intersect_key($info, array_flip(['dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'size', 'mtime', 'ctime']));
    }

    private static function assertKernelSeals($file): void
    {
        $probe = <<<'PYTHON'
import fcntl
required = fcntl.F_SEAL_WRITE | fcntl.F_SEAL_GROW | fcntl.F_SEAL_SHRINK | fcntl.F_SEAL_SEAL
raise SystemExit((fcntl.fcntl(0, fcntl.F_GET_SEALS) & required) != required)
PYTHON;
        $process = proc_open(['/usr/bin/python3', '-I', '-B', '-S', '-c', $probe], [
            0 => $file, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
        ], $pipes, '/', ['LANG' => 'C']);
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException('The opening backup is missing its required kernel seals.');
        }
    }

    public function __destruct()
    {
        if (is_resource($this->sealedFile)) {
            fclose($this->sealedFile);
        }
    }
}
