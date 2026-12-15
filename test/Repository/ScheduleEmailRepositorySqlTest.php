<?php

// test/Repository/ScheduleEmailRepositorySqlTest.php
// Proves markEmailAsSending() puts only integer ids into its SQL.
// The hole: the public ScheduleEmailService::markEmailAsSending() hands its array to the repository,
// which implodes it into "WHERE id IN(...)" as is, so any caller passing request data injects SQL.
// RELEVANT FILES: src/Repository/ScheduleEmailRepository.php, src/Service/ScheduleEmailService.php

namespace SolcreFrameworkTest;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Solcre\EmailSchedule\Repository\ScheduleEmailRepository;

class ScheduleEmailRepositorySqlTest extends TestCase
{
    public function testOnlyIntegerIdsReachTheQuery(): void
    {
        $statements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn($this->createMock(Driver::class));
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql) use (&$statements) {
                $statements[] = $sql;

                return 0;
            }
        );
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $class = new ReflectionClass(ScheduleEmailRepository::class);
        $repository = $class->newInstanceWithoutConstructor();
        $property = $class->getParentClass()->getProperty('_em');
        $property->setAccessible(true);
        $property->setValue($repository, $entityManager);

        $repository->markEmailAsSending([7, '8) OR 1=1 -- ']);

        self::assertCount(2, $statements);
        foreach ($statements as $sql) {
            self::assertStringContainsString('IN(7,8)', $sql);
            self::assertStringNotContainsString('OR 1=1', $sql);
        }
    }
}
