<?php

namespace App\Tests;

use App\Lotto\RunStore;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class LottoApiTest extends WebTestCase
{
    public function testPageLoadsWithoutExposingUserData(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'твоя шістка');
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
    }

    public function testMissingAuthorizationAndForgedWebhookAreDenied(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/cabinet');
        self::assertResponseStatusCodeSame(401);
        $client->request('POST', '/telegram/webhook', content: '{}');
        self::assertResponseStatusCodeSame(403);
    }

    public function testPublicAccountsHaveSeparateHistoriesAndCanSimulate(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        static::getContainer()->set(RunStore::class, new RunStore(':memory:'));
        $headers = ['HTTP_AUTHORIZATION' => 'tma '.TelegramData::signed(), 'CONTENT_TYPE' => 'application/json'];
        $client->request('POST', '/api/runs', server: $headers, content: json_encode(['ticket' => [1, 2, 3, 4, 5, 49]]));
        self::assertResponseStatusCodeSame(201);
        $run = json_decode($client->getResponse()->getContent(), true);
        $client->request('POST', '/api/runs/'.$run['id'].'/advance', server: $headers, content: '{"version":0}');
        self::assertResponseIsSuccessful();
        $advanced = json_decode($client->getResponse()->getContent(), true);
        self::assertGreaterThan(0, $advanced['attempts']);
        self::assertSame($advanced['attempts'], array_sum($advanced['matches']));
        $other = ['HTTP_AUTHORIZATION' => 'tma '.TelegramData::signed(202), 'CONTENT_TYPE' => 'application/json'];
        $client->request('GET', '/api/cabinet', server: $other);
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode($client->getResponse()->getContent(), true)['runs']);
        $client->request('POST', '/api/runs/'.$run['id'].'/stop', server: $other, content: '{"version":1}');
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', '/api/runs/'.$run['id'].'/stop', server: $headers, content: json_encode(['version' => $advanced['version']]));
        self::assertResponseIsSuccessful();
        self::assertSame('stopped', json_decode($client->getResponse()->getContent(), true)['status']);
    }

    public function testInvalidTicketIsRejected(): void
    {
        $client = static::createClient();
        static::getContainer()->set(RunStore::class, new RunStore(':memory:'));
        $client->request('POST', '/api/runs', server: ['HTTP_AUTHORIZATION' => 'tma '.TelegramData::signed(), 'CONTENT_TYPE' => 'application/json'], content: '{"ticket":[1,1,2,3,4,5]}');
        self::assertResponseStatusCodeSame(400);
    }
}
