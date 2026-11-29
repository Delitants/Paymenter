<?php

namespace App\Services\BillmanagerMigration\Opening;

use RuntimeException;

/** Shared originals for one recorded-receipt verification. */
final class HistoricalProofFiles
{
    private const RETAINED_BYTES = 33554432;

    private const RETAINED_FILES = 4096;

    private array $originals = [];

    private int $bytes = 0;

    public function read(string $path, int $maxBytes): array
    {
        if (isset($this->originals[$path])) {
            $original = $this->originals[$path];
            if (strlen($original['bytes']) > $maxBytes) {
                throw new RuntimeException('Private proof byte limit exceeded.');
            }

            return $original;
        }

        $file = PrivateProofFile::read($path, 0, $maxBytes);
        $size = strlen($file['bytes']);
        if ($size <= self::RETAINED_BYTES - $this->bytes && count($this->originals) < self::RETAINED_FILES) {
            $this->originals[$path] = $file;
            $this->bytes += $size;
        }

        return $file;
    }

    public function assertUnchanged(): void
    {
        foreach ($this->originals as $path => $original) {
            $current = PrivateProofFile::fingerprint($path, 0, strlen($original['bytes']));
            if ($current !== array_diff_key($original, ['bytes' => true])) {
                throw new RuntimeException('Recorded lease original changed during verification.');
            }
        }
    }
}
