<?php

declare(strict_types=1);

/*
 * The test run uses its own settings whatever the shell or a cached config
 * holds. PHPUnit's <env> reaches only $_ENV, while Laravel reads $_SERVER
 * first, so every setting of phpunit.xml is written to all three places.
 */
require dirname(__DIR__).'/vendor/autoload.php';

$settings = [];

foreach (simplexml_load_file(dirname(__DIR__).'/phpunit.xml')->php->env as $setting) {
    $settings[(string) $setting['name']] = (string) $setting['value'];
}

// A cached configuration or route file would ignore every setting above.
foreach (['APP_CONFIG_CACHE' => 'config', 'APP_ROUTES_CACHE' => 'routes', 'APP_EVENTS_CACHE' => 'events'] as $name => $file) {
    $settings[$name] = "bootstrap/cache/testing-{$file}.php";
}

foreach ($settings as $name => $value) {
    $_SERVER[$name] = $_ENV[$name] = $value;
    putenv("{$name}={$value}");
}
