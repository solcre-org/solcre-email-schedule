<?php

declare(strict_types=1);

namespace EmailScheduleTest\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Solcre\EmailSchedule\Repository\ScheduleEmailRepository;

/**
 * markEmailAsSending() binds its ids as integers: request data never becomes SQL.
 */
final class ScheduleEmailRepositorySqlTest extends TestCase
{
    public function testOnlyIntegerIdsReachTheQuery(): void
    {
        $calls = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn($this->createMock(Driver::class));
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$calls): int {
                $calls[] = [$sql, $params];

                return 0;
            }
        );
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $class = new ReflectionClass(ScheduleEmailRepository::class);
        $repository = $class->newInstanceWithoutConstructor();
        $class->getParentClass()->getProperty('_em')->setValue($repository, $entityManager);

        $repository->markEmailAsSending([7, '8) OR 1=1 -- ']);

        self::assertCount(2, $calls);
        foreach ($calls as [$sql, $params]) {
            self::assertStringNotContainsString('OR 1=1', $sql);
            self::assertSame([7, 8], array_values(array_filter($params, 'is_int')));
        }
    }
}
