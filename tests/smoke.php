<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Novora\\UserCenterBundle\\';
    if (str_starts_with($class, $prefix)) {
        $path = __DIR__.'/../src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

use Novora\UserCenterBundle\Directory\Column;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryPage;
use Novora\UserCenterBundle\Directory\DirectoryQuery;
use Novora\UserCenterBundle\Directory\UserRecord;

$passed = 0;
$check = static function (bool $valid, string $message) use (&$passed): void {
    if (!$valid) {
        throw new RuntimeException('FAIL: '.$message);
    }
    ++$passed;
    echo 'PASS: '.$message.PHP_EOL;
};
$rejects = static function (callable $call): bool {
    try {
        $call();
    } catch (InvalidArgumentException) {
        return true;
    }

    return false;
};
$config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
    'display' => ['field' => 'fullName', 'label' => 'Name', 'searchable' => true, 'sortable' => true],
    'enabled' => ['field' => 'active', 'label' => 'Status', 'type' => 'boolean'],
], 25, 'enabled');
$q = DirectoryQuery::fromInput(['q' => '  100%_! ', 'sort' => 'display', 'direction' => 'desc', 'status' => 'disabled', 'page' => '3'], $config);
$check('100%_!' === $q->search, 'Search is trimmed');
$check('%100!%!_!!%' === $q->searchPattern(), 'LIKE metacharacters are escaped');
$check('display' === $q->sort && 'desc' === $q->direction, 'Configured sorting is retained');
$check(false === $q->enabled, 'Disabled is distinct from an absent filter');
$check(3 === $q->page && 25 === $q->pageSize, 'Pagination is parsed');
$check('disabled' === $q->parameters()['status'], 'Disabled filter survives pagination links');
$bad = DirectoryQuery::fromInput(['q' => ['bad'], 'sort' => 'passwordHash', 'direction' => 'DROP', 'status' => ['active'], 'page' => ['1']], $config);
$check('' === $bad->search && null === $bad->sort && 'asc' === $bad->direction && null === $bad->enabled && 1 === $bad->page, 'Malformed inputs are neutralized');
$check(null === DirectoryQuery::fromInput(['sort' => 'enabled'], $config)->sort, 'Non-sortable columns are rejected');
$check(1000001 === DirectoryQuery::fromInput(['page' => '1000001'], $config)->page, 'Large directory pages survive normalization');
$check(1 === DirectoryQuery::fromInput(['page' => (string) PHP_INT_MAX], $config)->page, 'Overflowing offsets are rejected');
$check('' === DirectoryQuery::fromInput(['q' => str_repeat('a', 201)], $config)->search, 'Oversized searches are rejected');
$check('' === DirectoryQuery::fromInput(['q' => "\xFF"], $config)->search, 'Invalid UTF-8 search is rejected');
$check($rejects(fn () => new Column('exposed', 'passwordHash', 'Secret')), 'Credential-like fields are forbidden');
$check($rejects(fn () => new Column('name', 'roles;DROP', 'Bad')), 'Invalid field expressions are forbidden');
$check($rejects(fn () => new DirectoryConfiguration('ROLE_USER', ['name' => ['label' => 'Name']])), 'Broad default user role is forbidden');
$check($rejects(fn () => new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']], 25, 'name')), 'Status filter requires a boolean column');
$check($rejects(fn () => new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']], 101)), 'Page size is bounded');
$check(1 === DirectoryPage::pageCountFor(0, 25) && 2 === DirectoryPage::pageCountFor(26, 25), 'Empty and partial page count');
$record = new UserRecord('01JPNCXQ7G2VPTK2XMRTX93MRQ', ['display' => 'Maria', 'enabled' => false, 'roles' => ['ROLE_USER']]);
$check(false === $record->values['enabled'], 'Boolean false is preserved in the view model');
$check($rejects(fn () => new UserRecord('1', ['name' => new stdClass()])), 'Raw entity-like objects cannot enter view model');
$check($rejects(fn () => new UserRecord('1', ['roles' => [['secret']]])), 'Nested lists are forbidden');
$check($rejects(fn () => new DirectoryPage([], 0, 2, 25)), 'Out-of-range pages are rejected');
echo sprintf("\n%d checks passed.\n", $passed);
