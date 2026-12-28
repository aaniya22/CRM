<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\Service\ReleaseEmailService;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'release_email_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());

    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_Email, per_DateEntered) VALUES (2, 'Rita', 'Role', 'role@example.com', NOW()), (3, 'Vic', 'Legacy', 'v1@example.com', NOW())");
    $db->exec('UPDATE user_usr SET usr_IsOwner = 0');
    $db->exec('CREATE TEMPORARY TABLE user_copy SELECT * FROM user_usr WHERE usr_per_ID = 1');
    $db->exec("UPDATE user_copy SET usr_per_ID = 2, usr_UserName = 'rita.role', usr_Admin = 0, usr_apiKey = NULL, usr_PortalCalendarToken = NULL");
    $db->exec('INSERT INTO user_usr SELECT * FROM user_copy');
    $db->exec("UPDATE user_copy SET usr_per_ID = 3, usr_UserName = 'vic.legacy', usr_Admin = 1");
    $db->exec('INSERT INTO user_usr SELECT * FROM user_copy');
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 2, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'administrator'");

    $service = new class () extends ReleaseEmailService {
        public function recipients(): array
        {
            return $this->adminEmails();
        }
    };

    SystemConfig::setValue('sAuthorizationMode', 'both');
    Assert::contains('v1@example.com', $service->recipients());
    Assert::contains('role@example.com', $service->recipients());

    SystemConfig::setValue('sAuthorizationMode', 'roles-only');
    Assert::contains('role@example.com', $service->recipients());
    Assert::notContains('v1@example.com', $service->recipients());
} finally {
    $admin->exec("DROP DATABASE `$schema`");
}