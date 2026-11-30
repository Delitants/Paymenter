<?php

namespace App\Services\BillmanagerMigration\Opening;

use RuntimeException;

/** One verification's bounded original control documents; never financial authority. */
final class ControlProofGraph
{
    private const CONTROL_BYTES = 65536;

    private const HISTORY_BYTES = 4194304;

    private const TOTAL_BYTES = 33554432;

    private const MAX_DEPTH = 8;

    private int $bytes = 0;

    /** @var array<string,array{sha256:string,device:int,inode:int}> */
    private array $documents = [];

    /** @var array<string,array{sha256:string,device:int,inode:int}> */
    private array $paths = [];

    private array $limits = [];

    private ?HistoricalProofFiles $historicalFiles = null;

    /** Share original lease reads across branches of one receipt verification. */
    public function forRecordedReceipts(): self
    {
        $graph = clone $this;
        $graph->historicalFiles = new HistoricalProofFiles;

        return $graph;
    }

    /** @return array{bytes:string,sha256:string,device:int,inode:int} */
    public function read(array $reference, string $kind, array $ancestors = []): array
    {
        ProofSchema::keys($reference, ['path', 'sha256']);
        $expected = ProofSchema::hash($reference['sha256']);
        if (!is_string($reference['path'])) {
            throw new RuntimeException('Invalid control proof path.');
        }
        $file = $this->load($reference['path'], $kind, $ancestors);
        if (!hash_equals($expected, $file['sha256'])) {
            throw new RuntimeException('Control proof checksum changed.');
        }

        return $file;
    }

    /** @return array{bytes:string,sha256:string,device:int,inode:int} */
    public function readPath(string $path, string $kind): array
    {
        return $this->load($path, $kind, []);
    }

    /** @return array{bytes:string,sha256:string,device:int,inode:int} */
    public function readPublishedPointer(string $path): array
    {
        return $this->load($path, 'control', [], retryPublishedPointer: true);
    }

    /** @return array{bytes:int,documents:int} */
    public function usage(): array
    {
        return ['bytes' => $this->bytes, 'documents' => count($this->documents)];
    }

    /** A verified graph may include more files than this reference uses. */
    public function permitsOriginalReuse(self $verified, string $path, array $file): bool
    {
        $identity = $file['device'] . ':' . $file['inode'];
        $facts = ['sha256' => $file['sha256'], 'device' => $file['device'], 'inode' => $file['inode']];

        return $this->bytes + $verified->bytes <= self::TOTAL_BYTES
            && ($verified->documents[$identity] ?? $facts) === $facts
            && ($verified->paths[$path] ?? $facts) === $facts;
    }

    /** @param list<string>|null $paths */
    public function assertUnchanged(?array $paths = null): void
    {
        foreach ($paths ?? array_keys($this->paths) as $path) {
            $original = $this->paths[$path] ?? throw new RuntimeException('Original control proof was not verified.');
            $current = PrivateProofFile::fingerprint($path, 0, $this->limits[$path]);
            if ($current !== $original) {
                throw new RuntimeException('Control proof identity changed within verification.');
            }
        }
        $this->historicalFiles?->assertUnchanged();
    }

    private function load(string $path, string $kind, array $ancestors, bool $retryPublishedPointer = false): array
    {
        $limit = match ($kind) {
            'control' => self::CONTROL_BYTES,
            'history' => self::HISTORY_BYTES,
            default => throw new RuntimeException('Unknown control proof kind.'),
        };
        if (!array_is_list($ancestors) || count($ancestors) > self::MAX_DEPTH || $path === '' || $path[0] !== '/' || str_contains($path, '://') || str_contains($path, "\0")) {
            throw new RuntimeException('Control proof reference depth or path is invalid.');
        }
        clearstatcache();
        $stat = @lstat($path);
        $publicationDirectory = $retryPublishedPointer ? @lstat(dirname($path)) : false;
        foreach ($ancestors as $ancestor) {
            if (!is_string($ancestor) || $ancestor === '' || $ancestor[0] !== '/' || str_contains($ancestor, '://') || str_contains($ancestor, "\0")) {
                throw new RuntimeException('Invalid control proof ancestry.');
            }
            $parent = @lstat($ancestor);
            if ($ancestor === $path || ($parent && $stat && $parent['dev'] === $stat['dev'] && $parent['ino'] === $stat['ino'])) {
                throw new RuntimeException('Control proof reference cycle.');
            }
        }
        $identity = $stat ? $stat['dev'] . ':' . $stat['ino'] : '';
        $known = $this->documents[$identity] ?? null;
        // Known originals may be revalidated at a full budget. A new original
        // must fit the remaining allowance before any content is allocated.
        $readLimit = $known ? $limit : min($limit, self::TOTAL_BYTES - $this->bytes);
        try {
            $file = $kind === 'control' && $ancestors !== [] && $this->historicalFiles !== null
                ? $this->historicalFiles->read($path, $readLimit)
                : PrivateProofFile::read($path, 0, $readLimit);
            $facts = ['sha256' => $file['sha256'], 'device' => $file['device'], 'inode' => $file['inode']];
            if ((isset($this->paths[$path]) && $this->paths[$path] !== $facts) || ($known !== null && $known !== $facts)) {
                throw new RuntimeException('Control proof identity changed within verification.');
            }
            $openedIdentity = $file['device'] . ':' . $file['inode'];
            if ($openedIdentity !== $identity) {
                throw new RuntimeException('Control proof changed before bounded open.');
            }
        } catch (RuntimeException $failure) {
            if (!$retryPublishedPointer || isset($this->paths[$path]) || !self::pointerWasReplaced($path, $stat, $publicationDirectory)) {
                throw $failure;
            }

            // A publication can overlap the first read. Verify the current pointer once more.
            return $this->load($path, $kind, $ancestors);
        }
        if (!isset($this->documents[$openedIdentity])) {
            $this->bytes += strlen($file['bytes']);
            $this->documents[$openedIdentity] = $facts;
        }
        $this->paths[$path] = $facts;
        $this->limits[$path] = min($limit, $this->limits[$path] ?? $limit);

        return $file;
    }

    private static function pointerWasReplaced(string $path, array|false $before, array|false $directory): bool
    {
        if (!$before || $before['mode'] !== 0100600 || $before['uid'] !== 0 || $before['nlink'] !== 1 ||
            !$directory || $directory['mode'] !== 0040700 || $directory['uid'] !== 0) {
            return false;
        }

        clearstatcache();
        $after = @lstat($path);
        $currentDirectory = @lstat(dirname($path));

        return $after && $after['mode'] === $before['mode'] && $after['uid'] === 0 && $after['nlink'] === 1
            && $after['dev'] === $before['dev'] && $after['ino'] !== $before['ino']
            && $currentDirectory && $currentDirectory['mode'] === $directory['mode']
            && $currentDirectory['uid'] === 0 && $currentDirectory['gid'] === $directory['gid']
            && $currentDirectory['dev'] === $directory['dev'] && $currentDirectory['ino'] === $directory['ino'];
    }
}
