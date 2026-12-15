<?php

declare(strict_types=1);

use App\Security\UserSessionRevocationService;
use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\Session\Session;
use CodeIgniter\Test\CIUnitTestCase;

final class OwnerSessionRevocationTest extends CIUnitTestCase
{
    public function testReportsTheResultOfEachOwnerSessionWrite(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::exactly(2))->method('save')->willReturn(false, true);
        $cache->method('get')->willReturn(microtime(true) + 1);
        $service = new UserSessionRevocationService($cache, $this->createStub(Session::class));

        self::assertFalse($service->revokeAfterOwnerChange(1));
        self::assertTrue($service->revokeAfterOwnerChange(2));
    }

    public function testFallbackCacheCannotConfirmRevocation(): void
    {
        $service = new UserSessionRevocationService(
            new \CodeIgniter\Cache\Handlers\DummyHandler(),
            $this->createStub(Session::class),
        );

        self::assertFalse($service->revokeAfterOwnerChange(1));
    }

    public function testCacheExceptionDoesNotUndoCommittedOwnerChange(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('save')->willThrowException(new RuntimeException());
        $service = new UserSessionRevocationService($cache, $this->createStub(Session::class));

        self::assertFalse($service->revokeAfterOwnerChange(1));
    }
}
