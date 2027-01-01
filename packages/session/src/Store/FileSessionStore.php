<?php

declare(strict_types=1);

namespace Kinetis\Session\Store;

use Kinetis\Session\Exception\SessionException;
use Kinetis\Session\GarbageCollectableStoreInterface;
use Kinetis\Session\SessionStoreInterface;
use Kinetis\Session\Support\SessionExpiry;

/**
 * One JSON file per session under a single directory, needing no
 * backing service at all, suited to local development. Expiry is an
 * `expiresAt` timestamp inside the envelope, checked on read; an
 * expired file is deleted when next read, and gc() sweeps the rest;
 * schedule the `session:gc` command for that, nothing runs it
 * implicitly. A session is live only while `expiresAt` is strictly in
 * the future, the same `expires_at > now`/`expires_at <= now` boundary
 * {@see SqlSessionStore} enforces at the database level, so both stores
 * agree on the exact second a session expires. `expiresAt` comes from
 * {@see SessionExpiry::timestampFor()} (never `time() +
 * $lifetimeSeconds` directly), so an invalid lifetime fails here rather
 * than corrupting the stored envelope.
 *
 * Multi-process safe only in the last-write-wins sense the store
 * contract already declares; not intended for production fleets, where
 * every worker would need the same shared filesystem anyway.
 *
 * Confidentiality is enforced, not merely intended: the session
 * directory must have no group or world permissions at all (validated
 * at construction against its real, current mode: a pre-existing,
 * externally-provisioned directory is refused rather than silently
 * corrected), and every session file's real, resulting mode is verified
 * as private (0600) before it can ever become the live session; a
 * chmod() call that reports success without genuinely narrowing the
 * file's permissions never gets to publish it.
 */
final readonly class FileSessionStore implements SessionStoreInterface, GarbageCollectableStoreInterface
{
    private const int DIRECTORY_MODE = 0700;

    private const int FILE_MODE = 0600;

    /** The one failure a caller sees for a write that did not complete, wherever it stopped. */
    private const string WRITE_FAILED = 'A session file could not be written.';

    /**
     * A freshly created directory always gets DIRECTORY_MODE (mkdir()'s
     * mode argument has no group/world bits for umask to strip in the
     * first place), but a pre-existing, externally-provisioned directory
     * is never trusted just because it exists; its actual permissions
     * are validated here, every construction, so a group- or
     * world-accessible directory can never silently widen the window
     * create() relies on staying private between writing a temp file and
     * chmod()ing it. Refused, not corrected: this store does not own the
     * directory's permissions and must not silently broaden or take
     * ownership of a path it did not create.
     */
    public function __construct(private string $directory)
    {
        if (!\is_dir($directory) && !@\mkdir($directory, self::DIRECTORY_MODE, true) && !\is_dir($directory)) {
            throw new SessionException("Session directory \"{$directory}\" could not be created.");
        }

        $actualMode = @\fileperms($directory);

        if ($actualMode === false) {
            throw new SessionException("Session directory \"{$directory}\" could not be inspected.");
        }

        if (($actualMode & 0077) !== 0) {
            throw new SessionException(\sprintf(
                'Session directory "%s" is group- or world-accessible (mode 0%o); it must have no group or '
                . 'world permissions at all, since session payloads are confidential. Fix its permissions '
                . 'directly (e.g. chmod 0700) rather than relying on this store to change them for you.',
                $directory,
                $actualMode & 0777,
            ));
        }
    }

    /**
     * @return ?array<string, mixed>
     */
    #[\Override]
    public function read(string $id): ?array
    {
        $path = $this->pathFor($id);
        $raw = @\file_get_contents($path);

        if ($raw === false) {
            return null;
        }

        $envelope = \json_decode($raw, true);

        if (!\is_array($envelope) || !\is_array($envelope['data'] ?? null) || !\is_int($envelope['expiresAt'] ?? null)) {
            return null;
        }

        if ($envelope['expiresAt'] <= \time()) {
            @\unlink($path);

            return null;
        }

        /** @var array<string, mixed> */
        return $envelope['data'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[\Override]
    public function create(string $id, array $data, int $lifetimeSeconds): void
    {
        $payload = self::envelope($data, $lifetimeSeconds);
        $path = $this->pathFor($id);
        // Same directory as $path, not sys_get_temp_dir(): rename() is
        // only atomic within one filesystem, and writing straight to
        // $path lets a concurrent, lock-free read() observe a
        // truncated file. Write-then-rename is what this project's own
        // AOT CacheStore already does for the same reason; a session
        // file additionally gets 0600, matching this store's own 0700
        // directory, since it's not meant to be group/world-readable
        // the way the AOT cache is.
        //
        // Named ".sess-tmp-*", outside gc()'s own "sess_*" glob
        // pattern, so a sweep landing between the write and the rename
        // cannot collect the file this call is about to publish.
        $tmpPath = $this->directory . '/.sess-tmp-' . \bin2hex(\random_bytes(8)) . '.tmp';

        // Compared against the exact expected byte count, not merely
        // "not false": file_put_contents() can create a partial file
        // before failing (e.g. the disk fills up mid-write), and a short
        // write must never be published under the live session path:
        // the next read would see truncated, invalid JSON and treat a
        // session that existed a moment ago as simply missing.
        if (@\file_put_contents($tmpPath, $payload) !== \strlen($payload)) {
            @\unlink($tmpPath);

            throw new SessionException(self::WRITE_FAILED);
        }

        // A chmod() that reports success is not proof enough on its own:
        // its actual resulting mode is verified directly before this temp
        // file is ever allowed to become the live session, so a silent
        // mismatch here (the call "succeeding" without genuinely
        // narrowing the file to FILE_MODE) can never publish a session
        // payload wider than intended.
        if (!@\chmod($tmpPath, self::FILE_MODE)) {
            @\unlink($tmpPath);

            throw new SessionException('A session file could not be secured with private permissions.');
        }

        $actualFileMode = @\fileperms($tmpPath);

        if ($actualFileMode === false || ($actualFileMode & 0777) !== self::FILE_MODE) {
            @\unlink($tmpPath);

            throw new SessionException('A session file could not be secured with private permissions.');
        }

        if (!@\rename($tmpPath, $path)) {
            @\unlink($tmpPath);

            throw new SessionException(self::WRITE_FAILED);
        }
    }

    /**
     * Writes through a handle on the existing file, opened "r+" so this
     * never creates one: a record unlinked before the call cannot be
     * opened, and one unlinked after it takes this handle's bytes with
     * it, so an update can never restore an id another request retired.
     *
     * The replacement is written in full before the file is truncated to
     * its length, so no step empties a live record. A read overlapping
     * that write still sees a mixed envelope, which decodes as absent:
     * this development store's limit, and it fails closed.
     *
     * @param array<string, mixed> $data
     */
    #[\Override]
    public function update(string $id, array $data, int $lifetimeSeconds): bool
    {
        $payload = self::envelope($data, $lifetimeSeconds);
        $path = $this->pathFor($id);
        $handle = @\fopen($path, 'r+');

        if ($handle === false) {
            // Gone is the ordinary case: destroyed, rotated, or swept.
            // A file still sitting there means an I/O or permission
            // failure instead, which must not read as a stale write.
            if (\file_exists($path)) {
                throw new SessionException('A session file could not be opened for update.');
            }

            return false;
        }

        try {
            $stored = \stream_get_contents($handle);

            if ($stored === false || (self::expiryOf($stored) ?? 0) <= \time()) {
                return false;
            }

            if (!@\rewind($handle) || !self::writeAll($handle, $payload) || !@\ftruncate($handle, \strlen($payload))) {
                throw new SessionException(self::WRITE_FAILED);
            }
        } finally {
            \fclose($handle);
        }

        return true;
    }

    #[\Override]
    public function destroy(string $id): void
    {
        $path = $this->pathFor($id);

        if (@\unlink($path)) {
            return;
        }

        // unlink() fails for two genuinely different reasons: the file
        // was already gone (a benign, idempotent no-op, since a
        // concurrent destroy(), an expiry-driven read(), or a gc()
        // sweep could easily have removed it first) or a real I/O/
        // permission failure that left the file still on disk. Only
        // the second one is an actual error; checking which one
        // happened is what keeps a genuinely failed logout/regenerate()
        // from being silently treated the same as a race that already
        // resolved correctly.
        if (\file_exists($path)) {
            throw new SessionException('A session file could not be deleted.');
        }
    }

    #[\Override]
    public function gc(): int
    {
        $removed = 0;

        $paths = \glob($this->directory . '/sess_*');

        foreach ($paths === false ? [] : $paths as $path) {
            if (self::isCollectable($path) && @\unlink($path)) {
                ++$removed;
            }
        }

        return $removed;
    }

    /** Expired, or unreadable as a session envelope at all. */
    private static function isCollectable(string $path): bool
    {
        $raw = @\file_get_contents($path);

        return $raw === false || (self::expiryOf($raw) ?? 0) <= \time();
    }

    /**
     * Every byte, or false: fwrite() may accept fewer bytes than given,
     * and a zero-length write means no further progress is being made.
     *
     * @param resource $handle
     */
    private static function writeAll($handle, string $payload): bool
    {
        $length = \strlen($payload);
        $written = 0;

        while ($written < $length) {
            $chunk = @\fwrite($handle, \substr($payload, $written));

            if ($chunk === false || $chunk === 0) {
                return false;
            }

            $written += $chunk;
        }

        return true;
    }

    /** The envelope's expiry, or null when $raw is not one at all. */
    private static function expiryOf(string $raw): ?int
    {
        $envelope = \json_decode($raw, true);

        return \is_array($envelope) && \is_int($envelope['expiresAt'] ?? null) ? $envelope['expiresAt'] : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function envelope(array $data, int $lifetimeSeconds): string
    {
        return \json_encode(
            ['expiresAt' => SessionExpiry::timestampFor($lifetimeSeconds), 'data' => $data],
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @psalm-taint-escape ssrf the id is 32 hex characters, so the path has no scheme or traversal
     */
    private function pathFor(string $id): string
    {
        // Ids are validated by the middleware before ever reaching a
        // store, but a filesystem path is built here, so this store
        // guards on its own too, as defense in depth against traversal.
        if (\preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            throw new SessionException('Invalid session id.');
        }

        return $this->directory . '/sess_' . $id;
    }
}
