<?php

namespace App\Tests;

use App\Security\TelegramAuth;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

final class TelegramAuthTest extends TestCase
{
    private function auth(string $ids = '', bool $demo = false, string $environment = 'prod'): TelegramAuth
    {
        return new TelegramAuth('123456:test-only-token', $ids, $demo, $environment);
    }

    public function testAnyCorrectlySignedTelegramUserCanEnter(): void
    {
        self::assertSame('101', $this->auth()->validate(TelegramData::signed(), time())['id']);
        self::assertSame('202', $this->auth()->validate(TelegramData::signed(202), time())['id']);
    }

    public function testModifiedUserIdCannotImpersonateAnotherAccount(): void
    {
        $signed = TelegramData::signed();
        $tampered = str_replace(rawurlencode('"id":101'), rawurlencode('"id":202'), $signed);
        self::assertNotSame($signed, $tampered);
        $this->expectException(UnauthorizedHttpException::class);
        $this->auth()->validate($tampered, time());
    }

    public function testExpiredLaunchDataIsRejected(): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->auth()->validate(TelegramData::signed(101, time() - 3601), time());
    }

    public function testFutureLaunchDataIsRejected(): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->auth()->validate(TelegramData::signed(101, time() + 60), time());
    }

    public function testDuplicateKeysAreRejected(): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->auth()->validate(TelegramData::signed().'&auth_date='.time(), time());
    }

    public function testOptionalAllowlistCanRestrictDeployment(): void
    {
        self::assertSame('101', $this->auth('101, 202')->validate(TelegramData::signed(), time())['id']);
        $this->expectException(AccessDeniedHttpException::class);
        $this->auth('202')->validate(TelegramData::signed(), time());
    }

    public function testDemoCannotBypassProductionOrRemoteAccess(): void
    {
        $local = Request::create('/', server: ['REMOTE_ADDR' => '127.0.0.1']);
        $remote = Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.8']);
        self::assertFalse($this->auth('', true)->isDemo($local));
        self::assertFalse($this->auth('', true, 'dev')->isDemo($remote));
        self::assertTrue($this->auth('', true, 'dev')->isDemo($local));
    }
}
