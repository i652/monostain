<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once __DIR__ . '/RouterTest.php';
require_once __DIR__ . '/EngineTest.php';
require_once __DIR__ . '/MatchTest.php';

RouterTest::run();
EngineTest::run();
MatchTest::run();
echo "tests/run.php: OK\n";
