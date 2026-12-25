<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$feedModule = dirname(__DIR__, 2);
$magento = getenv('KRAMKIT_FEED_TEST_MAGENTO');
if ($magento === false || $magento === '') {
    $installed = dirname($feedModule, 4);
    $magento = is_file($installed . '/app/bootstrap.php') ? $installed : getcwd();
}
if (!is_file($magento . '/vendor/autoload.php')) {
    throw new RuntimeException('Set KRAMKIT_FEED_TEST_MAGENTO to a Magento installation with Composer dependencies.');
}
require_once $magento . '/vendor/autoload.php';

spl_autoload_register(static function (string $class) use ($feedModule): void {
    $prefix = 'KramKit\\ProductFeed\\';
    if (str_starts_with($class, $prefix)) {
        $file = $feedModule . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
}, true, true);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $process = proc_open(
        [PHP_BINARY, $magento . '/vendor/bin/phpunit', '--no-configuration', '--do-not-cache-result',
            '--bootstrap', __FILE__, $feedModule . '/Test/Unit/Api'],
        [STDIN, STDOUT, STDERR],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start PHPUnit.');
    }
    exit(proc_close($process));
}
