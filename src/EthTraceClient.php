<?php

declare(strict_types=1);

namespace Amashukov\EthRpc;

use Amashukov\EthRpc\Numeric\HexBig;
use Amashukov\EthRpc\Vo\CallTrace;
use Amashukov\EthRpc\Vo\CallTraceType;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class EthTraceClient implements EthTraceClientInterface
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

    public function traceTransaction(string $hash): array
    {
        $rows = $this->rows($hash);
        if (null === $rows || [] === $rows) {
            throw new EthTraceUnavailableException(sprintf('The node returned no trace of %s', $hash));
        }
        if (!is_array($rows)) {
            throw new EthTraceInvalidException(sprintf('The trace of %s is not a list', $hash));
        }

        $traces = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new EthTraceInvalidException(sprintf('The trace of %s holds an entry that is not an object', $hash));
            }
            $traces[] = $this->trace($hash, $row);
        }

        return $this->wholeTree($hash, $traces);
    }

    private function rows(string $hash): mixed
    {
        try {
            $reply = $this->transport->call('trace_transaction', [$hash]);
        } catch (JsonRpcCallException $exception) {
            throw JsonRpcFailure::Malformed === $exception->failure
                ? new EthTraceInvalidException($exception->getMessage(), 0, $exception)
                : new EthTraceUnavailableException($exception->getMessage(), $exception->rpcCode, $exception);
        }
        if ($reply->httpStatus >= 400) {
            throw new EthTraceUnavailableException(sprintf('The trace of %s answered HTTP %d', $hash, $reply->httpStatus));
        }

        return $reply->result;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function trace(string $hash, array $row): CallTrace
    {
        $type   = is_string($row['type'] ?? null) ? CallTraceType::tryFrom($row['type']) : null;
        $action = $row['action'] ?? null;
        if (null === $type || !is_array($action)) {
            throw new EthTraceInvalidException(sprintf('The trace of %s holds a call of an unknown kind', $hash));
        }
        $failed  = isset($row['error']);
        $created = is_array($row['result'] ?? null) ? ($row['result']['address'] ?? null) : null;

        [$from, $to, $value] = match ($type) {
            CallTraceType::Call         => [$action['from'] ?? null, $action['to'] ?? null, $action['value'] ?? null],
            CallTraceType::Create       => [$action['from'] ?? null, $created, $action['value'] ?? null],
            CallTraceType::SelfDestruct => [$action['address'] ?? null, $action['refundAddress'] ?? null, $action['balance'] ?? null],
        };

        return new CallTrace(
            path: $this->path($hash, $row['traceAddress'] ?? null),
            type: $type,
            callType: CallTraceType::Call === $type ? $this->text($hash, 'callType', $action['callType'] ?? null) : null,
            from: $this->address($hash, $from),
            to: CallTraceType::Create === $type && $failed ? null : $this->address($hash, $to),
            value: $this->wei($hash, $value),
            failed: $failed,
            children: $this->count($hash, 'subtraces', $row['subtraces'] ?? null),
            transactionHash: strtolower($this->text($hash, 'transactionHash', $row['transactionHash'] ?? null)),
            blockHash: strtolower($this->text($hash, 'blockHash', $row['blockHash'] ?? null)),
            blockNumber: $this->count($hash, 'blockNumber', $row['blockNumber'] ?? null),
        );
    }

    /**
     * @param non-empty-list<CallTrace> $traces
     *
     * @return non-empty-list<CallTrace>
     */
    private function wholeTree(string $hash, array $traces): array
    {
        if (!$traces[0]->isRoot()) {
            throw new EthTraceInvalidException(sprintf('The trace of %s does not start with its root call', $hash));
        }
        $found = [];
        foreach ($traces as $trace) {
            if ($trace->transactionHash !== strtolower($hash) || $trace->blockHash !== $traces[0]->blockHash || $trace->blockNumber !== $traces[0]->blockNumber) {
                throw new EthTraceInvalidException(sprintf('The trace of %s mixes transactions or blocks', $hash));
            }
            $key = implode('.', $trace->path);
            if (isset($found[$key])) {
                throw new EthTraceInvalidException(sprintf('The trace of %s repeats the call [%s]', $hash, $key));
            }
            $found[$key] = 0;
            if ($trace->isRoot()) {
                continue;
            }
            $parent = implode('.', \array_slice($trace->path, 0, -1));
            if (!isset($found[$parent])) {
                throw new EthTraceInvalidException(sprintf('The trace of %s holds the call [%s] without its parent', $hash, $key));
            }
            ++$found[$parent];
        }
        foreach ($traces as $trace) {
            if ($found[implode('.', $trace->path)] !== $trace->children) {
                throw new EthTraceInvalidException(sprintf('The trace of %s misses calls under [%s]', $hash, implode('.', $trace->path)));
            }
        }

        return $traces;
    }

    /**
     * @return list<int>
     */
    private function path(string $hash, mixed $value): array
    {
        if (!is_array($value)) {
            throw new EthTraceInvalidException(sprintf('The trace of %s holds a call without its position', $hash));
        }
        $path = [];
        foreach ($value as $step) {
            $path[] = $this->count($hash, 'traceAddress', $step);
        }

        return $path;
    }

    private function count(string $hash, string $field, mixed $value): int
    {
        if (!is_int($value) || $value < 0) {
            throw new EthTraceInvalidException(sprintf('The trace of %s holds an unreadable %s', $hash, $field));
        }

        return $value;
    }

    private function text(string $hash, string $field, mixed $value): string
    {
        if (!is_string($value) || '' === $value) {
            throw new EthTraceInvalidException(sprintf('The trace of %s holds an unreadable %s', $hash, $field));
        }

        return $value;
    }

    private function address(string $hash, mixed $value): string
    {
        if (!is_string($value) || 1 !== preg_match('/^0x[0-9a-fA-F]{40}$/D', $value)) {
            throw new EthTraceInvalidException(sprintf('The trace of %s holds an unreadable address', $hash));
        }

        return strtolower($value);
    }

    /**
     * @return numeric-string
     */
    private function wei(string $hash, mixed $value): string
    {
        try {
            return HexBig::fromHex($this->text($hash, 'value', $value));
        } catch (InvalidArgumentException $exception) {
            throw new EthTraceInvalidException(sprintf('The trace of %s holds an unreadable value', $hash), 0, $exception);
        }
    }
}
