<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Componenta\Mail\{Address, Attachment, Body, Envelope, Message, RecipientResult, RecipientStatus, SendResult};

/**
 * @template Value
 * @param Closure(): Value $operation
 * @param Closure(Value): bool $matches
 * @param int<1,max> $iterations
 */
function measure(string $label, Closure $operation, int $iterations, Closure $matches): void
{
    if (!$matches($operation())) {
        throw new LogicException("Unexpected benchmark result for $label.");
    }

    for ($i = 0; $i < min(20, $iterations); ++$i) {
        $operation();
    }
    $samples = [];
    $peak = 0;
    for ($sample = 0; $sample < 5; ++$sample) {
        gc_collect_cycles();
        $baseline = memory_get_usage(false);
        memory_reset_peak_usage();
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $operation();
        }
        $samples[] = (hrtime(true) - $start) / $iterations / 1000;
        $peak = max($peak, memory_get_peak_usage(false) - $baseline);
    }
    sort($samples);
    printf("%-38s %12.2f us/op %12d bytes peak delta (%d iterations x 5)\n", $label, $samples[2], $peak, $iterations);
}

printf("PHP %s | %s | median of 5 samples | CLI OPcache=%s\n", PHP_VERSION, PHP_OS_FAMILY, ini_get('opcache.enable_cli') ?: '0');

$from = new Address('from@example.org');
$one = [new Address('recipient@example.net')];
$many = array_map(static fn(int $i): Address => new Address("user$i@example.net"), range(1, 1000));
$body = Body::plain('Hello');
$envelope = new Envelope($from, $many);
$expectedRecipients = array_map(static fn(int $i): string => "user$i@example.net", range(1, 1000));
$emails = static fn(array $addresses): array => array_map(static fn(Address $address): string => $address->email, $addresses);
$messageMatches = static fn(Message $message, array $expected): bool =>
    $message->from->email === 'from@example.org'
    && $message->subject === 'Subject'
    && $message->body->text === 'Hello'
    && $emails($message->to) === $expected
    && $emails($message->envelope()->recipients) === $expected;

measure('Address ASCII', static fn() => new Address('test.user+tag@EXAMPLE.org'), 10000,
    static fn(Address $address): bool => $address->email === 'test.user+tag@example.org' && !$address->requiresSmtpUtf8);
measure('Address UTF-8 local part', static fn() => new Address('почта@example.org'), 10000,
    static fn(Address $address): bool => $address->email === 'почта@example.org' && $address->requiresSmtpUtf8);
measure('Message: one recipient', static fn() => new Message($from, 'Subject', $body, $one), 5000,
    static fn(Message $message): bool => $messageMatches($message, ['recipient@example.net']));
measure('Message: 1000 recipients', static fn() => new Message($from, 'Subject', $body, $many), 100,
    static fn(Message $message): bool => $messageMatches($message, $expectedRecipients));
measure('SendResult: 1000 recipients', static fn() => SendResult::uniform($envelope, RecipientStatus::Accepted), 100,
    static fn(SendResult $result): bool => $result->envelope === $envelope
        && array_map(static fn(RecipientResult $outcome): array => [$outcome->recipient->email, $outcome->status], $result->recipients)
            === array_map(static fn(string $email): array => [$email, RecipientStatus::Accepted], $expectedRecipients));
$stream = fopen('php://temp/maxmemory:2097152', 'w+b');
if ($stream === false) {
    throw new RuntimeException('Cannot create benchmark stream.');
}
try {
    $length = 1024 * 1024;
    if (fwrite($stream, str_repeat('x', $length)) !== $length) {
        throw new RuntimeException('Cannot write the full benchmark attachment.');
    }
    measure('Attachment: read 1 MiB', static function () use ($stream, $length): Attachment {
        rewind($stream);
        return Attachment::fromStream($stream, 'file.bin', $length);
    }, 30, static fn(Attachment $attachment): bool => $attachment->filename === 'file.bin'
        && $attachment->content === str_repeat('x', $length));
} finally {
    fclose($stream);
}
