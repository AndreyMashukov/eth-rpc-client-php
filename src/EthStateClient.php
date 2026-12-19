<?php

declare(strict_types=1);

namespace Amashukov\EthRpc;

use Amashukov\EthRpc\Numeric\HexBig;
use Amashukov\EthRpc\Vo\MinedReceipt;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class EthStateClient implements EthStateClientInterface
{
    private JsonRpcTransport $transport;

    public function __construct(
        ClientInterface $http,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        string $rpcUrl,
    ) {
        $this->transport = new JsonRpcTransport($http, $requestFactory, $streamFactory, $rpcUrl);
    }

    public function balanceAtBlock(string $address, string $blockHash): string
    {
        return $this->quantity('balance', $this->call('eth_getBalance', [$address, ['blockHash' => $blockHash, 'requireCanonical' => true]]));
    }

    public function minedReceipt(string $hash): ?MinedReceipt
    {
        $receipt = $this->call('eth_getTransactionReceipt', [$hash]);
        if (null === $receipt) {
            return null;
        }
        if (!is_array($receipt) || strtolower($this->match('transactionHash', $receipt['transactionHash'] ?? null, '/^0x[0-9a-fA-F]{64}$/D')) !== strtolower($hash)) {
            throw new EthRpcException(sprintf('The receipt the node returned is not the one of %s', $hash));
        }
        $to = $receipt['to'] ?? null;

        return new MinedReceipt(
            hash: strtolower($hash),
            succeeded: '0x1' === $this->match('status', $receipt['status'] ?? null, '/^0x[01]$/D'),
            blockHash: strtolower($this->match('blockHash', $receipt['blockHash'] ?? null, '/^0x[0-9a-fA-F]{64}$/D')),
            blockNumber: (int) $this->quantity('blockNumber', $receipt['blockNumber'] ?? null),
            from: strtolower($this->match('from', $receipt['from'] ?? null, '/^0x[0-9a-fA-F]{40}$/D')),
            to: null === $to ? null : strtolower($this->match('to', $to, '/^0x[0-9a-fA-F]{40}$/D')),
            fee: $this->fee($receipt),
        );
    }

    /**
     * @param array<array-key, mixed> $receipt
     *
     * @return numeric-string
     */
    private function fee(array $receipt): string
    {
        $fee = gmp_mul($this->quantity('gasUsed', $receipt['gasUsed'] ?? null), $this->quantity('effectiveGasPrice', $receipt['effectiveGasPrice'] ?? null));
        $blobGas = $this->quantity('blobGasUsed', $receipt['blobGasUsed'] ?? '0x0');
        if ('0' !== $blobGas) {
            $fee = gmp_add($fee, gmp_mul($blobGas, $this->quantity('blobGasPrice', $receipt['blobGasPrice'] ?? null)));
        }

        return HexBig::fromHex(gmp_strval($fee, 16));
    }

    /**
     * @param list<mixed> $params
     */
    private function call(string $method, array $params): mixed
    {
        try {
            $reply = $this->transport->call($method, $params);
        } catch (JsonRpcCallException $exception) {
            throw new EthRpcException($exception->getMessage(), $exception->rpcCode, $exception);
        }
        if ($reply->httpStatus >= 400) {
            throw new EthRpcException(sprintf('%s answered HTTP %d', $method, $reply->httpStatus));
        }

        return $reply->result;
    }

    /**
     * @return numeric-string
     */
    private function quantity(string $field, mixed $value): string
    {
        return HexBig::fromHex($this->match($field, $value, '/^0x[0-9a-fA-F]{1,64}$/D'));
    }

    private function match(string $field, mixed $value, string $pattern): string
    {
        if (!is_string($value) || 1 !== preg_match($pattern, $value)) {
            throw new EthRpcException(sprintf('The node returned an unreadable %s: %s', $field, substr(var_export($value, true), 0, 64)));
        }

        return $value;
    }
}
