<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once __DIR__ . '/RouterTest.php';
require_once __DIR__ . '/EngineTest.php';
require_once __DIR__ . '/MatchTest.php';
require_once __DIR__ . '/StreakTest.php';
require_once __DIR__ . '/PushTest.php';
require_once __DIR__ . '/TournamentTest.php';
require_once __DIR__ . '/ClubTest.php';
require_once __DIR__ . '/EventTest.php';
require_once __DIR__ . '/I18nTest.php';
require_once __DIR__ . '/HolidayTest.php';
require_once __DIR__ . '/OAuthTest.php';
require_once __DIR__ . '/AchievementTest.php';
require_once __DIR__ . '/SeasonTest.php';
require_once __DIR__ . '/BoardThemeTest.php';
require_once __DIR__ . '/LegalTest.php';
require_once __DIR__ . '/PaymentTest.php';

RouterTest::run();
EngineTest::run();
MatchTest::run();
StreakTest::run();
PushTest::run();
TournamentTest::run();
ClubTest::run();
EventTest::run();
I18nTest::run();
HolidayTest::run();
OAuthTest::run();
AchievementTest::run();
SeasonTest::run();
BoardThemeTest::run();
LegalTest::run();
PaymentTest::run();
echo "tests/run.php: OK\n";
