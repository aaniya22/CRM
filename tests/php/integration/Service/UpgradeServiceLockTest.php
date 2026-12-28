<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\UpgradeService;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SchemaRebuildLock;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'upgrade_lock_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema`");

try {
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $db->exec("INSERT INTO version_ver (ver_version) VALUES ('7.8.0')");

    SystemURLs::init('', [], APP_ROOT);
    SystemConfig::init();
    $container = Propel::getServiceContainer();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');

    $installed = json_decode(file_get_contents(APP_ROOT . '/composer.json'), true)['version'];
    $changed = false;
    // This log line is written after the first version read and before the lock
    LoggerUtils::getAppLogger()->pushProcessor(static function ($record) use ($db, $installed, &$changed) {
        if (!$changed && str_starts_with($record->message, 'Current Version:')) {
            $db->prepare('INSERT INTO version_ver (ver_version) VALUES (?)')->execute([$installed]);
            $changed = true;
        }

        return $record;
    });

    Assert::true(UpgradeService::upgradeDatabaseVersion(false));
    Assert::true($changed);
    Assert::false(SchemaRebuildLock::isHeld());
} finally {
    $admin->exec("DROP DATABASE `$schema`");
}
