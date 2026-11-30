<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Componenta\\Mail\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

require __DIR__ . '/cases.php';

$count = 0;
foreach (\Componenta\Mail\Tests\cases() as $name => $case) {
    try {
        $case();
        ++$count;
        echo "PASS: $name\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "FAIL: $name: $e\n");
        exit(1);
    }
}
echo "$count contract scenarios passed.\n";
