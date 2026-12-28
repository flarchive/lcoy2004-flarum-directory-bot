<?php

declare(strict_types=1);

/*
 * 测试引导：作为包安装在论坛 vendor/lcoy/directory-bot 下时，论坛的
 * autoloader 已加载 Flarum 与 bot-platform，但扩展自身的 autoload-dev
 * 不会进入论坛 autoloader；这里手动注册扩展与测试的命名空间。
 */

$candidates = [
    dirname(__DIR__).'/vendor/autoload.php',
    dirname(__DIR__).'/../../autoload.php',
];

foreach ($candidates as $autoload) {
    if (! is_file($autoload)) {
        continue;
    }

    require $autoload;

    date_default_timezone_set('UTC');

    spl_autoload_register(static function (string $class): void {
        $prefixes = [
            'Lcoy\\DirectoryBot\\Tests\\' => __DIR__.'/',
            'Lcoy\\DirectoryBot\\' => dirname(__DIR__).'/src/',
        ];

        foreach ($prefixes as $prefix => $baseDir) {
            if (! str_starts_with($class, $prefix)) {
                continue;
            }

            $file = $baseDir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';

            if (is_file($file)) {
                require $file;
            }

            return;
        }
    });

    return;
}

throw new RuntimeException('Composer autoloader not found. Run `composer install` first.');
