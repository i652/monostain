<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once __DIR__ . '/RouterTest.php';
require_once __DIR__ . '/EngineTest.php';

RouterTest::run();
EngineTest::run();
echo "tests/run.php: OK\n";
