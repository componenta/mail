<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

/**
 * @param Closure(): mixed $operation
 * @param int<1,max> $iterations
 */
function measure(string $label, Closure $operation, int $iterations): void
{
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

use Componenta\Mail\{Address, Attachment, Body, Envelope, Message, RecipientStatus, SendResult};

$from = new Address('from@example.org');
$one = [new Address('recipient@example.net')];
$many = array_map(static fn(int $i): Address => new Address("user$i@example.net"), range(1, 1000));
$body = Body::plain('Hello');
$envelope = new Envelope($from, $many);
measure('Address ASCII', static fn() => new Address('test.user+tag@EXAMPLE.org'), 10000);
measure('Address UTF-8 local part', static fn() => new Address('почта@example.org'), 10000);
measure('Message: one recipient', static fn() => new Message($from, 'Subject', $body, $one), 5000);
measure('Message: 1000 recipients', static fn() => new Message($from, 'Subject', $body, $many), 100);
measure('SendResult: 1000 recipients', static fn() => SendResult::uniform($envelope, RecipientStatus::Accepted), 100);
$stream = fopen('php://temp/maxmemory:2097152', 'w+b');
if ($stream === false) {
    throw new RuntimeException('Cannot create benchmark stream.');
}
try {
    fwrite($stream, str_repeat('x', 1024 * 1024));
    measure('Attachment: read 1 MiB', static function () use ($stream): Attachment {
        rewind($stream);
        return Attachment::fromStream($stream, 'file.bin', 1024 * 1024);
    }, 30);
} finally {
    fclose($stream);
}
