<?php

declare(strict_types=1);

require_once __DIR__ . '/cases.php';

foreach (\Componenta\Mail\Tests\cases() as $name => $case) {
    test($name, function () use ($case): void {
        $case();
    });
}
