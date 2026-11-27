<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$explicit = getenv('CQRS_QUEUE_AUTOLOAD');
$autoload = $explicit === false
    ? (is_file($root . '/vendor/autoload.php') ? $root . '/vendor/autoload.php' : $root . '/integration/development/vendor/autoload.php')
    : $explicit;
$loader = require $autoload;
$loader->addPsr4('Componenta\\CQRS\\Queue\\', $root . '/src');
$loader->addPsr4('Componenta\\CQRS\\Queue\\Tests\\', __DIR__);
$loader->addPsr4('Componenta\\CQRS\\Queue\\Benchmarks\\', $root . '/benchmarks');
