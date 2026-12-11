<?php

declare(strict_types=1);

use App\Entity\Employee;
use App\Kernel;
use Doctrine\ORM\Tools\SchemaTool;

require dirname(__DIR__).'/vendor/autoload.php';

$password = getenv('HOST_FIXTURE_PASSWORD');
if (!is_string($password) || strlen($password) < 16 || file_exists(dirname(__DIR__).'/var/host.sqlite')) {
    throw new LogicException('A fresh disposable host and generated fixture password are required.');
}
$kernel = new Kernel('test', true);
try {
    $kernel->boot();
    $manager = $kernel->getContainer()->get('test.service_container')->get('doctrine')->getManagerForClass(Employee::class);
    (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(Employee::class)]);
    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    foreach ([
        new Employee('E-001', 'fixture-admin', 'Fixture Administrator', 'Engineering', true, ['ROLE_USER', 'ROLE_USER_CENTER_ADMIN'], $hash),
        new Employee('E-002', 'fixture-reader', 'Fixture Reader', 'Logistics', true, ['ROLE_USER'], $hash),
        new Employee('E-003', '00003', 'ПРИМЕР Потребител', 'Logistics', false, ['ROLE_USER'], $hash),
    ] as $employee) {
        $manager->persist($employee);
    }
    $manager->flush();
} finally {
    $kernel->shutdown();
}
