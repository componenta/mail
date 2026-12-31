<?php

declare(strict_types=1);

namespace Componenta\Mail;

use Componenta\Mail\Exception\AttachmentReadException;
use Componenta\Mail\Exception\InvalidMessageException;
use Componenta\Mail\Internal\Field;

use function max;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strtolower;

/** Immutable, in-memory bytes; never a deferred path or an open stream. */
final readonly class Attachment
{
    public string $mediaType;

    public function __construct(
        public string $filename,
        public string $content,
        string $mediaType = 'application/octet-stream',
        public ?string $contentId = null,
    ) {
        $this->mediaType = self::validateMetadata($filename, $mediaType, $contentId);
    }

    /** Validate metadata independently of reading any attachment bytes. */
    private static function validateMetadata(string $filename, string $mediaType, ?string $contentId): string
    {
        Field::singleLine($filename, 'Attachment filename');
        if ($filename === '' || $filename === '.' || $filename === '..' || strpbrk($filename, "/\\") !== false) {
            throw new InvalidMessageException('Attachment filename must be a non-empty basename.');
        }
        // Only concrete MIME type/subtype tokens; parameters and wire encoding belong to the adapter.
        if (preg_match('~\A[A-Za-z0-9][A-Za-z0-9!#$&^_.+\x2d]{0,126}/[A-Za-z0-9][A-Za-z0-9!#$&^_.+\x2d]{0,126}\z~D', $mediaType) !== 1) {
            throw new InvalidMessageException('Expected a concrete, bare MIME media type.');
        }
        if ($contentId !== null) {
            $id = new Address($contentId);
            if ($id->requiresSmtpUtf8 || preg_match('/[^\x00-\x7f]/', $contentId) === 1) {
                throw new InvalidMessageException('Content-ID must be a bare ASCII identifier.');
            }
        }
        return strtolower($mediaType);
    }

    public function isInline(): bool
    {
        return $this->contentId !== null;
    }

    /**
     * Read from the current stream position until EOF, consuming at most maxBytes + 1.
     * The caller owns the stream, its timeout and any rewind. Failure may advance it.
     *
     * @param resource $stream
     * @throws AttachmentReadException|InvalidMessageException
     */
    public static function fromStream(
        mixed $stream,
        string $filename,
        int $maxBytes,
        string $mediaType = 'application/octet-stream',
        ?string $contentId = null,
    ): self {
        self::validateLimit($maxBytes);
        self::validateMetadata($filename, $mediaType, $contentId);
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new AttachmentReadException('Expected a readable blocking stream.');
        }

        // @ does not prevent an application error handler from receiving
        // the warning, and a stream may report both a warning and EOF.
        // Treat I/O warnings as failed reads rather than complete snapshots.
        set_error_handler(static function (): never {
            throw new AttachmentReadException('Attachment stream read failed.');
        }, E_WARNING | E_USER_WARNING);
        try {
            $metadata = stream_get_meta_data($stream);
            if (!self::isBlocking($metadata) || !self::isReadable($metadata)) {
                throw new AttachmentReadException('Expected a readable blocking stream.');
            }
            $content = '';
            $remaining = $maxBytes;
            while (!feof($stream)) {
                // A bounded chunk avoids allocation proportional to the declared maximum.
                // At the limit, read one sentinel byte to distinguish exact length from overflow.
                $chunk = fread($stream, max(1, min(8192, $remaining)));
                if ($chunk === false || self::timedOut(stream_get_meta_data($stream))
                    || ($chunk === '' && !feof($stream))
                ) {
                    throw new AttachmentReadException('Attachment read failed or was incomplete.');
                }
                $length = strlen($chunk);
                if ($length > $remaining) {
                    throw new AttachmentReadException('Attachment exceeded the byte limit.');
                }
                $content .= $chunk;
                $remaining -= $length;
            }
        } catch (AttachmentReadException $e) {
            throw $e;
        } catch (\Throwable) {
            // Custom wrappers can throw; do not leak their diagnostic text.
            throw new AttachmentReadException('Attachment stream read failed.');
        } finally {
            restore_error_handler();
        }
        return new self($filename, $content, $mediaType, $contentId);
    }

    private static function validateLimit(int $maxBytes): void
    {
        if ($maxBytes < 0 || $maxBytes === PHP_INT_MAX) {
            throw new InvalidMessageException('Invalid attachment byte limit.');
        }
    }

    /** @param array<string, mixed> $metadata */
    private static function isReadable(array $metadata): bool
    {
        $mode = $metadata['mode'] ?? null;
        return is_string($mode) && (str_starts_with($mode, 'r') || str_contains($mode, '+'));
    }

    /** PHP local-file and memory streams need not expose the blocked key.
     * @param array<string, mixed> $metadata
     */
    private static function isBlocking(array $metadata): bool
    {
        return ($metadata['blocked'] ?? true) === true;
    }

    /** @param array<string, mixed> $metadata */
    private static function timedOut(array $metadata): bool
    {
        return ($metadata['timed_out'] ?? false) === true;
    }

    /**
     * Read a trusted local regular file; paths must not originate from untrusted input.
     * No URL wrappers. The opened stream is always closed.
     *
     * @throws AttachmentReadException|InvalidMessageException
     */
    public static function fromFile(
        string $path,
        int $maxBytes,
        ?string $filename = null,
        string $mediaType = 'application/octet-stream',
        ?string $contentId = null,
    ): self {
        self::validateLimit($maxBytes);
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '://')) {
            throw new AttachmentReadException('Expected a trusted local regular file.');
        }
        $filename ??= basename($path);
        self::validateMetadata($filename, $mediaType, $contentId);

        set_error_handler(static function (): never {
            throw new AttachmentReadException('Attachment file read failed.');
        }, E_WARNING | E_USER_WARNING);
        try {
            if (!is_file($path)) {
                throw new AttachmentReadException('Expected a trusted local regular file.');
            }
            $stream = fopen($path, 'rb');
            if ($stream === false) {
                throw new AttachmentReadException('Unable to open attachment.');
            }
            try {
                $stat = fstat($stream);
                if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                    throw new AttachmentReadException('Attachment is not a regular file.');
                }
                return self::fromStream($stream, $filename, $maxBytes, $mediaType, $contentId);
            } finally {
                if (!fclose($stream)) {
                    throw new AttachmentReadException('Unable to close attachment file.');
                }
            }
        } catch (AttachmentReadException|InvalidMessageException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new AttachmentReadException('Attachment file read failed.');
        } finally {
            restore_error_handler();
        }
    }
}
