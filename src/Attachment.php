<?php

declare(strict_types=1);

namespace Componenta\Mail;

use Componenta\Mail\Exception\AttachmentReadException;
use Componenta\Mail\Exception\InvalidMessageException;
use Componenta\Mail\Internal\Field;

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
        Field::singleLine($filename, 'Attachment filename');
        if ($filename === '' || $filename === '.' || $filename === '..' || strpbrk($filename, "/\\") !== false) {
            throw new InvalidMessageException('Attachment filename must be a non-empty basename.');
        }
        // Only concrete MIME type/subtype tokens; parameters and wire encoding belong to the adapter.
        if (preg_match('~\A[A-Za-z0-9!#$&^_.+\x2d]+/[A-Za-z0-9!#$&^_.+\x2d]+\z~D', $mediaType) !== 1) {
            throw new InvalidMessageException('Expected a concrete, bare MIME media type.');
        }
        $this->mediaType = strtolower($mediaType);
        if ($contentId !== null) {
            $id = new Address($contentId);
            if ($id->requiresSmtpUtf8 || preg_match('/[^\x00-\x7f]/', $contentId) === 1) {
                throw new InvalidMessageException('Content-ID must be a bare ASCII identifier.');
            }
        }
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
        if ($maxBytes < 0 || $maxBytes === PHP_INT_MAX) {
            throw new InvalidMessageException('Invalid attachment byte limit.');
        }
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream'
            || (stream_get_meta_data($stream)['blocked'] ?? true) === false
        ) {
            throw new AttachmentReadException('Expected a readable blocking stream.');
        }
        $content = @stream_get_contents($stream, $maxBytes + 1);
        if ($content === false || strlen($content) > $maxBytes || !feof($stream)) {
            throw new AttachmentReadException('Attachment read failed, was incomplete or exceeded the byte limit.');
        }
        return new self($filename, $content, $mediaType, $contentId);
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
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '://') || !is_file($path)) {
            throw new AttachmentReadException('Expected a trusted local regular file.');
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new AttachmentReadException('Unable to open attachment.');
        }
        try {
            $stat = fstat($stream);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                throw new AttachmentReadException('Attachment is not a regular file.');
            }
            return self::fromStream($stream, $filename ?? basename($path), $maxBytes, $mediaType, $contentId);
        } finally {
            fclose($stream);
        }
    }
}
