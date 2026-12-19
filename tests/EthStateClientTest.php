<?php

declare(strict_types=1);

namespace Amashukov\EthRpc\Tests;

use Amashukov\EthRpc\EthRpcException;
use Amashukov\EthRpc\EthStateClient;
use Amashukov\EthRpc\Tests\Support\StubClientException;
use Amashukov\EthRpc\Tests\Support\StubHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EthStateClientTest extends TestCase
{
    private const string HASH    = '0x' . '000000000000000000000000000000000000000000000000000000000000000a';
    private const string BLOCK   = '0x' . '000000000000000000000000000000000000000000000000000000000000000b';
    private const string ADDRESS = '0x1111111111111111111111111111111111111111';

    #[DataProvider('balances')]
    public function testReadsTheBalanceOfACanonicalBlock(string $answer, string $wei): void
    {
        $http = new StubHttpClient($this->answer($answer));

        self::assertSame($wei, $this->client($http)->balanceAtBlock(self::ADDRESS, self::BLOCK));

        $payload = json_decode((string) $http->lastRequest()?->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['jsonrpc' => '2.0', 'method' => 'eth_getBalance', 'params' => [self::ADDRESS, ['blockHash' => self::BLOCK, 'requireCanonical' => true]], 'id' => 1], $payload);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function balances(): iterable
    {
        yield 'a balance' => ['0xde0b6b3a7640000', '1000000000000000000'];
        yield 'a real zero' => ['0x0', '0'];
    }

    #[DataProvider('unreadableBalances')]
    public function testAnUnreadableBalanceNeverReadsAsZero(mixed $answer): void
    {
        $this->expectException(EthRpcException::class);

        $this->client(new StubHttpClient($this->answer($answer)))->balanceAtBlock(self::ADDRESS, self::BLOCK);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadableBalances(): iterable
    {
        yield 'null' => [null];
        yield 'an empty string' => [''];
        yield 'a bare prefix' => ['0x'];
        yield 'a number' => [0];
        yield 'an object' => [['0x1']];
        yield 'not hex' => ['0xzz'];
    }

    public function testReadsAMinedReceiptWithTheFeeItsSenderPaid(): void
    {
        $receipt = $this->client(new StubHttpClient($this->answer($this->receipt(['blobGasUsed' => '0x2', 'blobGasPrice' => '0x3']))))->minedReceipt(self::HASH);

        self::assertNotNull($receipt);
        self::assertTrue($receipt->succeeded);
        self::assertSame([self::HASH, self::BLOCK, 16, self::ADDRESS, null, '42006'], [$receipt->hash, $receipt->blockHash, $receipt->blockNumber, $receipt->from, $receipt->to, $receipt->fee]);
    }

    public function testATransactionWithoutBlobsNeedsNoBlobPrice(): void
    {
        $receipt = $this->client(new StubHttpClient($this->answer($this->receipt(['blobGasUsed' => '0x0']))))->minedReceipt(self::HASH);

        self::assertSame('42000', $receipt?->fee);
    }

    public function testTellsARevertedTransactionFromAnUnknownOne(): void
    {
        self::assertFalse($this->client(new StubHttpClient($this->answer($this->receipt(['status' => '0x0']))))->minedReceipt(self::HASH)?->succeeded);
        self::assertNull($this->client(new StubHttpClient($this->answer(null)))->minedReceipt(self::HASH));
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('unreadableReceipts')]
    public function testAnUnreadableReceiptIsNotAFailedTransaction(array $changes): void
    {
        $this->expectException(EthRpcException::class);

        $this->client(new StubHttpClient($this->answer($this->receipt($changes))))->minedReceipt(self::HASH);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unreadableReceipts(): iterable
    {
        yield 'no status' => [['status' => null]];
        yield 'another transaction' => [['transactionHash' => self::BLOCK]];
        yield 'no block' => [['blockHash' => null]];
        yield 'blobs without their price' => [['blobGasUsed' => '0x2']];
        yield 'no gas price' => [['effectiveGasPrice' => null]];
    }

    #[DataProvider('outages')]
    public function testAnOutageIsAnException(StubHttpClient $http): void
    {
        $this->expectException(EthRpcException::class);

        $this->client($http)->minedReceipt(self::HASH);
    }

    /**
     * @return iterable<string, array{StubHttpClient}>
     */
    public static function outages(): iterable
    {
        yield 'connection failure' => [new StubHttpClient(throw: new StubClientException('timeout'))];
        yield 'an error status' => [new StubHttpClient(new Response(503, [], '{"result":null}'))];
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function receipt(array $changes = []): array
    {
        return [...['transactionHash' => self::HASH, 'status' => '0x1', 'blockHash' => self::BLOCK, 'blockNumber' => '0x10', 'from' => self::ADDRESS, 'to' => null, 'gasUsed' => '0x5208', 'effectiveGasPrice' => '0x2'], ...$changes];
    }

    private function answer(mixed $result): Response
    {
        return new Response(200, [], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result], \JSON_THROW_ON_ERROR));
    }

    private function client(StubHttpClient $http): EthStateClient
    {
        $factory = new Psr17Factory();

        return new EthStateClient($http, $factory, $factory, 'https://eth-node.example/rpc');
    }
}
