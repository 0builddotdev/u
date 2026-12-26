<?php

declare(strict_types=1);

/**
 * Loads u without Composer: require this file, then use U\U.
 */

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'U\\')) {
        return;
    }
    $name = substr($class, 2);
    $file = __DIR__ . '/src/' . $name . '.php';
    if (is_file($file)) {
        require $file;
    }
});
