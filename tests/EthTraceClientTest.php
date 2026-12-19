<?php

declare(strict_types=1);

namespace Amashukov\EthRpc\Tests;

use Amashukov\EthRpc\EthTraceClient;
use Amashukov\EthRpc\EthTraceInvalidException;
use Amashukov\EthRpc\EthTraceUnavailableException;
use Amashukov\EthRpc\Tests\Support\StubClientException;
use Amashukov\EthRpc\Tests\Support\StubHttpClient;
use Amashukov\EthRpc\Vo\CallTraceType;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EthTraceClientTest extends TestCase
{
    private const string HASH  = '0x' . '000000000000000000000000000000000000000000000000000000000000000a';
    private const string BLOCK = '0x' . '000000000000000000000000000000000000000000000000000000000000000b';
    private const string PAYER = '0x1111111111111111111111111111111111111111';
    private const string BATCH = '0x2222222222222222222222222222222222222222';
    private const string PAID  = '0x3333333333333333333333333333333333333333';

    public function testReadsEveryCallOfTheTransactionWithItsPositionAndValue(): void
    {
        $http = new StubHttpClient($this->answer([
            $this->call([], 4, self::PAYER, self::BATCH, '0x0'),
            $this->call([0], 0, self::BATCH, self::PAID, '0xde0b6b3a7640000'),
            $this->call([1], 0, self::BATCH, self::PAID, '0x5', ['error' => 'Reverted']),
            $this->call([2], 0, self::BATCH, self::PAID, '0x7', ['type' => 'create', 'action' => ['from' => self::BATCH, 'value' => '0x7', 'init' => '0x'], 'result' => ['address' => '0xABCDEFabcdefABCDEFabcdefABCDEFabcdefABCD']]),
            $this->call([3], 0, self::BATCH, self::PAID, '0x9', ['type' => 'suicide', 'action' => ['address' => self::BATCH, 'refundAddress' => self::PAID, 'balance' => '0x9']]),
        ]));

        $traces = $this->client($http)->traceTransaction(self::HASH);

        self::assertSame([[], [0], [1], [2], [3]], array_map(static fn($trace): array => $trace->path, $traces));
        self::assertTrue($traces[0]->isRoot());
        self::assertSame(['1000000000000000000', self::BATCH, self::PAID, 'call'], [$traces[1]->value, $traces[1]->from, $traces[1]->to, $traces[1]->callType]);
        self::assertTrue($traces[2]->failed);
        self::assertSame([CallTraceType::Create, '0xabcdefabcdefabcdefabcdefabcdefabcdefabcd', null], [$traces[3]->type, $traces[3]->to, $traces[3]->callType]);
        self::assertSame([CallTraceType::SelfDestruct, self::PAID, '9'], [$traces[4]->type, $traces[4]->to, $traces[4]->value]);
        self::assertSame([self::BLOCK, 16], [$traces[1]->blockHash, $traces[1]->blockNumber]);

        $payload = json_decode((string) $http->lastRequest()?->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['jsonrpc' => '2.0', 'method' => 'trace_transaction', 'params' => [self::HASH], 'id' => 1], $payload);
    }

    #[DataProvider('unavailable')]
    public function testANodeThatDoesNotAnswerLeavesTheTraceUnavailable(StubHttpClient $http): void
    {
        $this->expectException(EthTraceUnavailableException::class);

        $this->client($http)->traceTransaction(self::HASH);
    }

    /**
     * @return iterable<string, array{StubHttpClient}>
     */
    public static function unavailable(): iterable
    {
        yield 'connection failure' => [new StubHttpClient(throw: new StubClientException('timeout'))];
        yield 'unknown method' => [new StubHttpClient(new Response(200, [], '{"error":{"code":-32601,"message":"method not found"}}'))];
        yield 'error as a text' => [new StubHttpClient(new Response(200, [], '{"error":"too many requests"}'))];
        yield 'rate limit answer' => [new StubHttpClient(new Response(429, [], '{"message":"slow down"}'))];
        yield 'gateway page' => [new StubHttpClient(new Response(502, [], '<html>bad gateway</html>'))];
        yield 'answer with an error status' => [new StubHttpClient(new Response(503, [], '{"result":[{}]}'))];
        yield 'no trace' => [new StubHttpClient(new Response(200, [], '{"result":null}'))];
        yield 'empty trace' => [new StubHttpClient(new Response(200, [], '{"result":[]}'))];
    }

    /**
     * @param list<mixed>|string $result
     */
    #[DataProvider('invalid')]
    public function testAnAnswerThatIsNotOneWholeTreeOfTheTransactionIsInvalid(array|string $result): void
    {
        $this->expectException(EthTraceInvalidException::class);

        $this->client(new StubHttpClient(is_string($result) ? new Response(200, [], $result) : $this->answer($result)))->traceTransaction(self::HASH);
    }

    /**
     * @return iterable<string, array{list<mixed>|string}>
     */
    public static function invalid(): iterable
    {
        $call = self::call(...);
        $root = $call([], 1, self::PAYER, self::BATCH, '0x0');

        yield 'broken JSON' => ['{"result":['];
        yield 'no result' => ['{"id":1}'];
        yield 'not a list' => ['{"result":"0x"}'];
        yield 'an entry that is not an object' => [['0x']];
        yield 'no root call' => [[$call([0], 0, self::BATCH, self::PAID, '0x1')]];
        yield 'a missing child' => [[$root]];
        yield 'a repeated call' => [[$call([], 2, self::PAYER, self::BATCH, '0x0'), $call([0], 0, self::BATCH, self::PAID, '0x1'), $call([0], 0, self::BATCH, self::PAID, '0x1')]];
        yield 'a call without its parent' => [[$root, $call([0, 0], 0, self::BATCH, self::PAID, '0x1')]];
        yield 'another transaction' => [[$root, $call([0], 0, self::BATCH, self::PAID, '0x1', ['transactionHash' => self::BLOCK])]];
        yield 'another block' => [[$root, $call([0], 0, self::BATCH, self::PAID, '0x1', ['blockHash' => self::HASH])]];
        yield 'an unreadable value' => [[$root, $call([0], 0, self::BATCH, self::PAID, '0x')]];
        yield 'an unreadable address' => [[$root, $call([0], 0, self::BATCH, '0x33', '0x1')]];
        yield 'an unknown kind' => [[$root, $call([0], 0, self::BATCH, self::PAID, '0x1', ['type' => 'reward'])]];
        yield 'an unreadable position' => [[$root, $call([0], 0, self::BATCH, self::PAID, '0x1', ['traceAddress' => ['0']])]];
    }

    /**
     * @param list<int>            $path
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private static function call(array $path, int $children, string $from, string $to, string $value, array $changes = []): array
    {
        return [...[
            'type'            => 'call',
            'action'          => ['callType' => 'call', 'from' => $from, 'to' => $to, 'value' => $value, 'gas' => '0x0', 'input' => '0x'],
            'result'          => ['gasUsed' => '0x0', 'output' => '0x'],
            'subtraces'       => $children,
            'traceAddress'    => $path,
            'transactionHash' => self::HASH,
            'blockHash'       => self::BLOCK,
            'blockNumber'     => 16,
        ], ...$changes];
    }

    /**
     * @param list<mixed> $rows
     */
    private function answer(array $rows): Response
    {
        return new Response(200, [], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $rows], \JSON_THROW_ON_ERROR));
    }

    private function client(StubHttpClient $http): EthTraceClient
    {
        $factory = new Psr17Factory();

        return new EthTraceClient($http, $factory, $factory, 'https://eth-node.example/trace');
    }
}
