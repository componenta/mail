<?php

declare(strict_types=1);

require_once __DIR__ . '/cases.php';

foreach (\Componenta\Mail\Tests\cases() as $name => $case) {
    test($name, static function () use ($case): void {
        $case();
        expect(true)->toBeTrue();
    });
}
