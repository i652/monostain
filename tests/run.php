<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once __DIR__ . '/RouterTest.php';
require_once __DIR__ . '/EngineTest.php';
require_once __DIR__ . '/MatchTest.php';
require_once __DIR__ . '/StreakTest.php';

RouterTest::run();
EngineTest::run();
MatchTest::run();
StreakTest::run();
echo "tests/run.php: OK\n";
