<?php

declare(strict_types=1);

namespace Componenta\Mail\Tests;

use Componenta\Mail\{Address, Attachment, Body, Envelope, Headers, Message, MessageBuilder, RecipientResult, RecipientStatus, SendResult};
use Componenta\Mail\Exception\{AttachmentReadException, InvalidMessageException, MailExceptionInterface};
use Componenta\Mail\Testing\RecordingMailer;

/** @return array<string, \Closure(): void> */
function cases(): array
{
    $from = static fn(): Address => new Address('Sender@EXAMPLE.org', 'Sender');
    $to = static fn(string $name = 'recipient'): Address => new Address($name . '@example.net');
    $message = static fn(): Message => new Message($from(), 'Subject', Body::plain('Text'), [$to()]);
    return [
        'normalizes domain but preserves mailbox case and display name' => static function () use ($from): void {
            $a = $from();
            same('Sender@example.org', (string) $a);
            same('Sender', $a->localPart);
            same('example.org', $a->domain);
            same('Sender', $a->name);
            same(false, $a->requiresSmtpUtf8);
        },
        'rejects malformed mailboxes and injection' => static function (): void {
            foreach (['', 'a', '@example.net', 'a@', 'a..b@example.net', '.a@example.net', 'a.@example.net',
                'a b@example.net', 'a@example..net', 'a@-example.net', 'a@example-.net', 'a@example.net.',
                'a@exam_ple.net', 'a@x@y', "a@example.net\r\nBcc: victim@example.org", 'a@[127.0.0.1]',
                '"a b"@example.net', str_repeat('a', 65) . '@example.net',
                'a@' . str_repeat('b', 64) . '.net', "a\xff@example.net", "a\u{2028}b@example.net"] as $invalid) {
                throws(InvalidMessageException::class, static fn() => new Address($invalid));
            }
            throws(InvalidMessageException::class, static fn() => new Address('a@example.net', "name\nBcc: x"));
        },
        'supports UTF-8 local part and optional IDNA domains' => static function (): void {
            $a = new Address('почта@EXAMPLE.net');
            same(true, $a->requiresSmtpUtf8);
            same('почта@example.net', $a->email);
            same(str_repeat('é', 32) . '@example.org', (new Address(str_repeat('é', 32) . '@example.org'))->email);
            throws(InvalidMessageException::class, static fn() => new Address(str_repeat('é', 33) . '@example.org'));
            if (function_exists('idn_to_ascii')) {
                same('user@xn--bcher-kva.example', (new Address('user@bücher.example'))->email);
                same(false, (new Address('user@bücher.example'))->requiresSmtpUtf8);
            } else {
                throws(InvalidMessageException::class, static fn() => new Address('user@bücher.example'));
            }
        },
        'mailbox octet limits and IDNA policy are enforced at boundaries' => static function (): void {
            same('', (new Address('a@example.org'))->name);
            $domain = implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 63), str_repeat('d', 60)]);
            same(252, strlen($domain));
            same('a@' . $domain, (new Address('a@' . $domain))->email);
            throws(InvalidMessageException::class, static fn() => new Address('aa@' . $domain));
            throws(InvalidMessageException::class, static fn() => new Address('a@' . $domain . 'd'));
            throws(InvalidMessageException::class, static fn() => new Address('a@' . $domain . 'dd'));
            same(str_repeat('x', 64) . '@example.org', (new Address(str_repeat('x', 64) . '@example.org'))->email);
            if (function_exists('idn_to_ascii')) {
                // Nontransitional processing must not silently map sharp-s to ss.
                same('a@xn--fa-hia.de', (new Address('a@faß.de'))->email);
                // Bidi and CONTEXTJ restrictions apply to DNS labels.
                foreach (["a@a\u{200d}b.example", "a@a\u{200c}b.example", 'a@abcא.example', 'a@bü_cher.example'] as $email) {
                    throws(InvalidMessageException::class, static fn() => new Address($email));
                }
            }
        },
        'body representations are explicit and preserve empty and multiline content' => static function (): void {
            same('', Body::plain('')->text);
            same(null, Body::plain('<b>plain</b>')->html);
            $b = Body::html('<b>Hello</b>', "Hello\nworld");
            same('<b>Hello</b>', $b->html);
            same("Hello\nworld", $b->text);
            same(null, Body::html('')->text);
            throws(InvalidMessageException::class, static fn() => new Body());
            throws(InvalidMessageException::class, static fn() => Body::plain("\xff"));
            throws(InvalidMessageException::class, static fn() => Body::html("x\0"));
        },
        'preserves binary attachment and validates wire metadata' => static function (): void {
            $a = new Attachment('résumé.bin', "\x00\xff", 'Application/Octet-Stream');
            same("\x00\xff", $a->content);
            same('application/octet-stream', $a->mediaType);
            same(false, $a->isInline());
            foreach (['', '.', '..', '../a', 'dir\\a', "a\r\n"] as $filename) {
                throws(InvalidMessageException::class, static fn() => new Attachment($filename, ''));
            }
            foreach (['text/*', 'text/-plain', '-text/plain', 'text/' . str_repeat('a', 128), 'text/plain; charset=utf-8', "text/plain\n", '', 'plain'] as $type) {
                throws(InvalidMessageException::class, static fn() => new Attachment('file', '', $type));
            }
            $inline = new Attachment('image.png', 'bytes', 'image/png', 'image@example.org');
            same(true, $inline->isInline());
            throws(InvalidMessageException::class, static fn() => new Attachment('file', '', contentId: '<a@example.org>'));
            throws(InvalidMessageException::class, static fn() => new Attachment('file', '', contentId: 'é@example.org'));
            throws(InvalidMessageException::class, static fn() => new Attachment('file', '', contentId: 'id@bücher.example'));
        },
        'stream snapshot uses current position and retains caller ownership' => static function (): void {
            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) { throw new \RuntimeException('Cannot open fixture'); }
            try {
                fwrite($stream, 'prefixDATA');
                fseek($stream, 6);
                $attachment = Attachment::fromStream($stream, 'data', 4);
                same('DATA', $attachment->content);
                same(true, is_resource($stream));
                same(10, ftell($stream));
                rewind($stream);
                throws(AttachmentReadException::class, static fn() => Attachment::fromStream($stream, 'data', 3));
                same(4, ftell($stream));
                same(true, is_resource($stream));
                rewind($stream);
                same('prefixDATA', Attachment::fromStream($stream, 'small', 100_000_000)->content);
                fseek($stream, 0, SEEK_END);
                same('', Attachment::fromStream($stream, 'empty', 0)->content);
                throws(InvalidMessageException::class, static fn() => Attachment::fromStream($stream, 'data', -1));
                throws(InvalidMessageException::class, static fn() => Attachment::fromStream($stream, 'data', PHP_INT_MAX));
            } finally { fclose($stream); }
            throws(AttachmentReadException::class, static fn() => Attachment::fromStream($stream, 'data', 1));
        },
        'stream limits apply across multiple chunks and reject nonblocking input' => static function (): void {
            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) { throw new \RuntimeException('Cannot open fixture'); }
            $bytes = str_repeat("\x00\xffAB", 6000);
            try {
                fwrite($stream, $bytes);
                rewind($stream);
                same($bytes, Attachment::fromStream($stream, 'large', strlen($bytes))->content);
                rewind($stream);
                throws(AttachmentReadException::class, static fn() => Attachment::fromStream($stream, 'large', strlen($bytes) - 1));
                same(strlen($bytes), ftell($stream));
            } finally { fclose($stream); }
            if (function_exists('stream_socket_pair')) {
                $family = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
                $pair = stream_socket_pair($family, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($pair === false) { throw new \RuntimeException('Cannot create socket fixture'); }
                [$a, $b] = $pair;
                try {
                    stream_set_blocking($a, false);
                    fwrite($b, 'x');
                    stream_socket_shutdown($b, STREAM_SHUT_WR);
                    // A ready nonblocking stream is still outside the contract.
                    throws(AttachmentReadException::class, static fn() => Attachment::fromStream($a, 'socket', 1));
                    same(true, is_resource($a));
                    stream_set_blocking($a, true);
                    same('x', Attachment::fromStream($a, 'socket', 1)->content);
                } finally { fclose($a); fclose($b); }
            }
        },
        'invalid attachment metadata is rejected before consuming a stream' => static function (): void {
            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) { throw new \RuntimeException('Cannot open fixture'); }
            try {
                fwrite($stream, 'payload');
                rewind($stream);
                throws(InvalidMessageException::class, static fn() => Attachment::fromStream($stream, '../bad', 7));
                same(0, ftell($stream));
                throws(InvalidMessageException::class, static fn() => Attachment::fromStream($stream, 'file', 7, 'text/*'));
                same(0, ftell($stream));
                throws(InvalidMessageException::class, static fn() => Attachment::fromStream($stream, 'file', 7, contentId: '<bad>'));
                same(0, ftell($stream));
                same('payload', Attachment::fromStream($stream, 'file', 7)->content);
            } finally { fclose($stream); }
        },
        'write-only streams and throwing stream wrappers are rejected without leaking exceptions' => static function (): void {
            $path = tempnam(sys_get_temp_dir(), 'mail-write-');
            if ($path === false) { throw new \RuntimeException('Cannot create fixture'); }
            try {
                $stream = fopen($path, 'wb');
                if ($stream === false) { throw new \RuntimeException('Cannot open fixture'); }
                try {
                    throws(AttachmentReadException::class, static fn() => Attachment::fromStream($stream, 'file', 0));
                    same(true, is_resource($stream));
                } finally { fclose($stream); }
            } finally { unlink($path); }

            $scheme = 'componentamailtest';
            if (!stream_wrapper_register($scheme, ThrowingAttachmentStream::class)) {
                throw new \RuntimeException('Cannot register fixture');
            }
            try {
                $stream = fopen($scheme . '://fixture', 'rb');
                if ($stream === false) { throw new \RuntimeException('Cannot open fixture'); }
                try {
                    throws(AttachmentReadException::class, static fn() => Attachment::fromStream($stream, 'file', 1));
                    same(true, is_resource($stream));
                } finally { fclose($stream); }
            } finally { stream_wrapper_unregister($scheme); }
        },
        'stream warnings are failed reads even at EOF and never reach the application handler' => static function (): void {
            $scheme = 'componentamailwarning';
            if (!stream_wrapper_register($scheme, WarningAttachmentStream::class)) {
                throw new \RuntimeException('Cannot register warning fixture');
            }
            $warnings = [];
            $handler = static function (int $severity, string $message) use (&$warnings): bool {
                $warnings[] = $message;
                return true;
            };
            set_error_handler($handler, E_WARNING | E_USER_WARNING);
            try {
                foreach (['empty', 'partial'] as $mode) {
                    $stream = fopen($scheme . '://' . $mode, 'rb');
                    if ($stream === false) { throw new \RuntimeException('Cannot open fixture'); }
                    try {
                        try {
                            Attachment::fromStream($stream, 'data.bin', 16);
                            throw new \RuntimeException('An incomplete attachment was accepted');
                        } catch (AttachmentReadException $e) {
                            same('Attachment stream read failed.', $e->getMessage());
                            same(null, $e->getPrevious());
                        }
                        same(true, is_resource($stream));
                        same([], $warnings);
                        $current = set_error_handler(static fn (): bool => true);
                        restore_error_handler();
                        same($handler, $current);
                    } finally {
                        fclose($stream);
                    }
                }
                $path = tempnam(sys_get_temp_dir(), 'mail-warning-');
                if ($path === false) { throw new \RuntimeException('Cannot create fixture'); }
                try {
                    file_put_contents($path, 'complete');
                    same('complete', Attachment::fromFile($path, 8)->content);
                    throws(AttachmentReadException::class, static fn() => Attachment::fromFile($path, 7));
                    $current = set_error_handler(static fn (): bool => true);
                    restore_error_handler();
                    same($handler, $current);
                    same([], $warnings);
                } finally {
                    unlink($path);
                }
            } finally {
                restore_error_handler();
                stream_wrapper_unregister($scheme);
            }
        },
        'blocking stream timeout and false read are not mistaken for successful EOF' => static function (): void {
            if (function_exists('stream_socket_pair')) {
                $family = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
                $pair = stream_socket_pair($family, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($pair === false) { throw new \RuntimeException('Cannot create socket fixture'); }
                [$a, $b] = $pair;
                try {
                    stream_set_timeout($a, 0, 100000);
                    fwrite($b, 'prefix');
                    throws(AttachmentReadException::class, static fn() => Attachment::fromStream($a, 'socket', 64));
                    same(true, is_resource($a));
                    same(true, stream_get_meta_data($a)['timed_out']);
                } finally { fclose($a); fclose($b); }
            }
            foreach (['componentamailfalse' => FalseAttachmentStream::class, 'componentamailstall' => StalledAttachmentStream::class] as $scheme => $wrapper) {
                if (!stream_wrapper_register($scheme, $wrapper)) { throw new \RuntimeException('Cannot register fixture'); }
                try {
                    $stream = fopen($scheme . '://fixture', 'rb');
                    if ($stream === false) { throw new \RuntimeException('Cannot open fixture'); }
                    try {
                        throws(AttachmentReadException::class, static fn() => Attachment::fromStream($stream, 'file', 32));
                        same(true, is_resource($stream));
                    } finally { fclose($stream); }
                } finally { stream_wrapper_unregister($scheme); }
            }
        },
        'file snapshot is bounded independent of later changes and rejects wrappers' => static function (): void {
            $path = tempnam(sys_get_temp_dir(), 'mail-test-');
            if ($path === false) { throw new \RuntimeException('Cannot open fixture'); }
            try {
                file_put_contents($path, 'abc');
                $a = Attachment::fromFile($path, 3, 'test.txt');
                same('abc', $a->content);
                same('test.txt', $a->filename);
                same(basename($path), Attachment::fromFile($path, 3)->filename);
                chmod($path, 0755);
                same('abc', Attachment::fromFile($path, 3)->content);
                throws(InvalidMessageException::class, static fn() => Attachment::fromFile($path, -1));
                throws(InvalidMessageException::class, static fn() => Attachment::fromFile($path, 3, '../bad'));
                file_put_contents($path, 'defg');
                same('abc', $a->content);
                throws(AttachmentReadException::class, static fn() => Attachment::fromFile($path, 3));
                throws(AttachmentReadException::class, static fn() => Attachment::fromFile('php://memory', 100));
                throws(AttachmentReadException::class, static fn() => Attachment::fromFile(dirname($path), 100));
            } finally { unlink($path); }
            throws(AttachmentReadException::class, static fn() => Attachment::fromFile($path, 100));
            // The invalid limit and metadata must take precedence over I/O.
            throws(InvalidMessageException::class, static fn() => Attachment::fromFile($path, -1));
            throws(InvalidMessageException::class, static fn() => Attachment::fromFile($path, 100, '../bad'));
            throws(AttachmentReadException::class, static fn() => Attachment::fromFile('', 1));
            throws(AttachmentReadException::class, static fn() => Attachment::fromFile("bad\0path", 1));
        },
        'headers are case-insensitive and do not accept duplicates or reserved fields' => static function (): void {
            $headers = new Headers(['X-Trace' => 'a', 'List-Unsubscribe' => '<mailto:out@example.net>']);
            same('a', $headers->get('x-TRACE'));
            same(null, $headers->get('X-Other'));
            foreach (['To', 'Cc', 'BCC', 'Subject', 'Content-Type', 'MIME-Version', 'Return-Path', 'Received', 'Sender',
                'Message-ID', 'DKIM-Signature', 'Resent-Bcc', 'Bad:Header', "X-bad\n"] as $name) {
                throws(InvalidMessageException::class, static fn() => new Headers([$name => 'a']));
            }
            throws(InvalidMessageException::class, static fn() => new Headers(['X-A' => 'a', 'x-a' => 'b']));
            throws(InvalidMessageException::class, static fn() => new Headers(['X-A' => "a\r\nBcc: x"]));
            throws(InvalidMessageException::class, static fn() => new Headers(['X-A' => "a\0"]));
        },
        'all permitted supplemental header fields and actual array types are validated' => static function (): void {
            $fields = [
                'In-Reply-To' => '<a@example.org>', 'References' => '<b@example.org>',
                'Auto-Submitted' => 'auto-generated', 'Precedence' => 'bulk',
                'Feedback-ID' => 'campaign:sender', 'Comments' => 'Information', 'Keywords' => 'a,b',
            ];
            $headers = new Headers($fields);
            foreach ($fields as $name => $value) {
                same($value, $headers->get($name));
            }
            same('', (new Headers(['X-Empty' => '']))->get('x-empty'));
            foreach ([[1 => 'bad'], ['X-Numeric' => 123], ['X-Null' => null], ['X-Object' => new \stdClass()]] as $invalid) {
                throws(InvalidMessageException::class, static fn() => new Headers($invalid));
            }
        },
        'all recipient roles and attachments survive message construction' => static function () use ($from, $to): void {
            $a = $to('a'); $b = $to('b'); $c = $to('c'); $d = $to('d'); $e = $to('e');
            $x = new Attachment('a.txt', 'a');
            $y = new Attachment('b.txt', 'b');
            $m = new Message($from(), 'Subject', Body::plain('body'), [$a, $b], [$c], [$d], [$e], $e, [$x, $y]);
            same([$a, $b], $m->to);
            same([$c], $m->cc);
            same([$d], $m->bcc);
            same([$e], $m->replyTo);
            same([$a, $b, $c, $d], $m->envelope()->recipients);
            same($e, $m->envelope()->sender);
            same([$x, $y], $m->attachments);
            same('Subject', $m->subject);
            same('body', $m->body->text);
            same(false, $m->requiresSmtpUtf8());
            same($from()->email, (new Message($from(), '', Body::plain(''), bcc: [$d]))->envelope()->sender?->email);
        },
        'message rejects empty recipient list, duplicate roles and injection' => static function () use ($from, $to): void {
            $a = $to();
            throws(InvalidMessageException::class, static fn() => new Message($from(), 's', Body::plain('b')));
            throws(InvalidMessageException::class, static fn() => new Message($from(), 's', Body::plain('b'), [$a, $a]));
            throws(InvalidMessageException::class, static fn() => new Message($from(), 's', Body::plain('b'), [$a], bcc: [new Address('recipient@EXAMPLE.NET')]));
            throws(InvalidMessageException::class, static fn() => new Message($from(), "s\nBcc: x", Body::plain('b'), [$a]));
            throws(InvalidMessageException::class, static fn() => new Message($from(), 's', Body::plain('b'), ['bad']));
            throws(InvalidMessageException::class, static fn() => new Message($from(), 's', Body::plain('b'), [$a], attachments: ['bad']));
            same(2, count((new Message($from(), 's', Body::plain('b'), [$a, $to('Recipient')]))->to));
        },
        'message rejects non-list keys even when all entries have the expected type' => static function () use ($from, $to): void {
            $recipient = $to();
            $body = Body::plain('body');
            $part = new Attachment('part.txt', 'data');
            throws(InvalidMessageException::class, static fn() => new Message($from(), 's', $body, [1 => $recipient]));
            throws(InvalidMessageException::class, static fn() => new Message($from(), 's', $body, [$recipient], attachments: ['part' => $part]));
        },
        'inline parts require HTML and unique IDs' => static function () use ($from, $to): void {
            $a = new Attachment('a.png', 'bytes', 'image/png', 'a@example.org');
            $b = new Attachment('b.png', 'bytes', 'image/png', 'a@example.org');
            throws(InvalidMessageException::class, static fn() => new Message($from(), 's', Body::plain('b'), [$to()], attachments: [$a]));
            throws(InvalidMessageException::class, static fn() => new Message($from(), 's', Body::html('b'), [$to()], attachments: [$a, $b]));
            same([$a], (new Message($from(), 's', Body::html('b'), [$to()], attachments: [$a]))->attachments);
        },
        'builder and caller arrays cannot mutate built messages' => static function () use ($from, $to): void {
            $a = $to('a'); $b = $to('b'); $c = $to('c');
            $builder = new MessageBuilder($from(), 's', Body::plain('b'));
            $first = $builder->addTo($a, $b)->build();
            $d = $to('d'); $e = $to('e');
            $headers = new Headers(['X-Test' => 'yes']);
            $second = $builder->addCc($c)->addBcc($d)->addReplyTo($e)->sender($e)
                ->headers($headers)->addAttachment(new Attachment('a', 'b'))->build();
            same([$a, $b], $first->to);
            same([], $first->cc);
            same([], $first->attachments);
            same([$c], $second->cc);
            same([$d], $second->bcc);
            same([$e], $second->replyTo);
            same($e, $second->sender);
            same($headers, $second->headers);
            same([], $first->bcc);
            same(null, $first->sender);
            same(1, count($second->attachments));
            $ref = $a;
            $array = [&$ref];
            $m = new Message($from(), 's', Body::plain('b'), $array);
            $ref = $b;
            same([$a], $m->to);
            throws(\Error::class, static function () use ($m, $b): void { $m->to[] = $b; });
        },
        'envelope preserves null sender and checks SMTPUTF8 independently' => static function () use ($to): void {
            $e = new Envelope(null, [$to()]);
            same(null, $e->sender);
            same(false, $e->requiresSmtpUtf8());
            same(true, (new Envelope(null, [new Address('é@example.net')]))->requiresSmtpUtf8());
            throws(InvalidMessageException::class, static fn() => new Envelope(null, []));
            throws(InvalidMessageException::class, static fn() => new Envelope(null, [$to(), $to()]));
        },
        'SMTPUTF8 requirements use visible headers and the effective envelope' => static function () use ($from, $to): void {
            $blind = new Address('é@example.org');
            $visible = $to();
            $m = new Message($from(), 's', Body::plain('b'), [$visible], bcc: [$blind]);
            same(true, $m->requiresSmtpUtf8());
            same(false, $m->requiresSmtpUtf8(new Envelope(null, [$visible])));
            same(true, $m->requiresSmtpUtf8(new Envelope(null, [$blind])));
            $m = new Message($from(), 's', Body::plain('b'), [$visible], replyTo: [$blind]);
            same(true, $m->requiresSmtpUtf8(new Envelope(null, [$visible])));
            $m = new Message($from(), 's', Body::plain('b'), [$visible]);
            same(true, $m->requiresSmtpUtf8(new Envelope($blind, [$visible])));
            $e = new Envelope(null, [$visible]);
            foreach ([
                new Message($blind, 's', Body::plain('b'), [$visible]),
                new Message($from(), 's', Body::plain('b'), [$visible], sender: $blind),
                new Message($from(), 's', Body::plain('b'), [$blind]),
                new Message($from(), 's', Body::plain('b'), [$visible], cc: [$blind]),
            ] as $m) {
                same(true, $m->requiresSmtpUtf8($e));
            }
        },
        'outcomes cover every envelope recipient exactly once in envelope order' => static function () use ($to): void {
            $a = $to('a'); $b = $to('b'); $c = $to('c'); $d = $to('d');
            $e = new Envelope(null, [$a, $b, $c, $d]);
            $r = new SendResult($e, [
                new RecipientResult($d, RecipientStatus::Unknown), new RecipientResult($b, RecipientStatus::TemporaryFailure),
                new RecipientResult($a, RecipientStatus::Accepted), new RecipientResult($c, RecipientStatus::PermanentFailure),
            ], 'provider-id');
            same($e, $r->envelope);
            same('provider-id', $r->transportId);
            same([
                [$a, RecipientStatus::Accepted], [$b, RecipientStatus::TemporaryFailure],
                [$c, RecipientStatus::PermanentFailure], [$d, RecipientStatus::Unknown],
            ], array_map(static fn(RecipientResult $result): array => [$result->recipient, $result->status], $r->recipients));
            same(false, $r->allAccepted());
            same([$a], $r->recipientsWithStatus(RecipientStatus::Accepted));
            same([$b], $r->recipientsWithStatus(RecipientStatus::TemporaryFailure));
            same([$c], $r->recipientsWithStatus(RecipientStatus::PermanentFailure));
            same([$d], $r->recipientsWithStatus(RecipientStatus::Unknown));
            $mixed = new SendResult($e, [
                new RecipientResult($d, RecipientStatus::Accepted), new RecipientResult($b, RecipientStatus::TemporaryFailure),
                new RecipientResult($a, RecipientStatus::Accepted), new RecipientResult($c, RecipientStatus::PermanentFailure),
            ]);
            same([$a, $d], $mixed->recipientsWithStatus(RecipientStatus::Accepted));
            same(true, SendResult::uniform($e, RecipientStatus::Accepted)->allAccepted());
            $one = new Envelope(null, [$a]);
            throws(InvalidMessageException::class, static fn() => new SendResult($one, []));
            throws(InvalidMessageException::class, static fn() => new SendResult($one, [new RecipientResult($b, RecipientStatus::Accepted)]));
            throws(InvalidMessageException::class, static fn() => new SendResult($one, [new RecipientResult($a, RecipientStatus::Accepted), new RecipientResult($a, RecipientStatus::Unknown)]));
            throws(InvalidMessageException::class, static fn() => SendResult::uniform($e, RecipientStatus::Accepted, "x\n"));
            throws(InvalidMessageException::class, static fn() => SendResult::uniform($e, RecipientStatus::Accepted, ''));
            throws(InvalidMessageException::class, static fn() => new SendResult($one, ['bad']));
            throws(InvalidMessageException::class, static fn() => new SendResult($one, ['a' => new RecipientResult($a, RecipientStatus::Accepted)]));
            $alias = new Address($a->email, 'Alias');
            $r = new SendResult($one, [new RecipientResult($alias, RecipientStatus::Accepted)]);
            same($a, $r->recipients[0]->recipient);
            same([], $r->recipientsWithStatus(RecipientStatus::Unknown));
            same(null, $r->transportId);
        },
        'recording transport honors effective envelope and has no message carryover' => static function () use ($message, $to): void {
            $m = $message();
            $mailer = new RecordingMailer();
            $e = new Envelope(null, [$to('override')]);
            $first = $mailer->send($m, $e);
            $second = $mailer->send($m);
            same($e, $first->envelope);
            same($m->envelope(), $second->envelope);
            same([$to('override')->email], array_map(static fn(Address $a): string => $a->email, $first->recipientsWithStatus(RecipientStatus::Accepted)));
            same($m, $mailer->records()[0]->message);
            same($e, $mailer->records()[0]->envelope);
            same($m->envelope(), $mailer->records()[1]->envelope);
            same(false, (new RecordingMailer(RecipientStatus::Unknown))->send($m)->allAccepted());
            $mailer->clear();
            same([], $mailer->records());
        },
        'validation and reading exceptions implement public exception contract' => static function (): void {
            same(true, is_a(InvalidMessageException::class, MailExceptionInterface::class, true));
            same(true, is_a(AttachmentReadException::class, MailExceptionInterface::class, true));
        },
    ];
}

function same(mixed $expected, mixed $actual): void
{
    if (class_exists(\PHPUnit\Framework\Assert::class)) {
        \PHPUnit\Framework\Assert::assertSame($expected, $actual);
        return;
    }
    if ($expected !== $actual) {
        throw new \RuntimeException('Expected strict equality; expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** @param class-string<\Throwable> $type */
function throws(string $type, \Closure $call): void
{
    try {
        $call();
    } catch (\Throwable $e) {
        if (class_exists(\PHPUnit\Framework\Assert::class)) {
            \PHPUnit\Framework\Assert::assertInstanceOf($type, $e);
            return;
        }
        if ($e instanceof $type) {
            return;
        }
        throw new \RuntimeException('Expected ' . $type . ', got ' . $e::class, 0, $e);
    }
    throw new \RuntimeException('Expected ' . $type . ', but nothing was thrown.');
}


/** User stream wrapper that deliberately throws instead of returning false. */
final class ThrowingAttachmentStream
{
    /** @var resource */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return true;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_read(int $count): string
    {
        throw new \RuntimeException('private stream diagnostic');
    }

    public function stream_close(): void
    {
    }
}


/** A stream can fail with a false return value or stall before EOF. */
class FalseAttachmentStream
{
    /** @var resource */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return true;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_read(int $count): string|false
    {
        return false;
    }

    public function stream_close(): void
    {
    }
}

final class StalledAttachmentStream extends FalseAttachmentStream
{
    public function stream_read(int $count): string
    {
        return '';
    }
}


/** PHP can return a string and EOF after a custom wrapper reports an error. */
final class WarningAttachmentStream
{
    /** @var resource */
    public $context;

    private bool $done = false;
    private string $payload = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        $this->payload = str_ends_with($path, 'partial') ? 'prefix' : '';
        return true;
    }

    public function stream_read(int $count): string
    {
        $this->done = true;
        trigger_error('private attachment diagnostic', E_USER_WARNING);
        return $this->payload;
    }

    public function stream_eof(): bool
    {
        return $this->done;
    }

    public function stream_close(): void
    {
    }
}
