<?php

declare(strict_types=1);

namespace Amashukov\EthRpc;

use Amashukov\EthRpc\Vo\Wire;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class JsonRpcTransport
{
    private int $idCounter = 0;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly string $rpcUrl,
    ) {}

    /**
     * @param list<mixed> $params
     *
     * @throws JsonRpcCallException
     */
    public function call(string $method, array $params): JsonRpcReply
    {
        $response = $this->send($method, $params);
        $rawBody  = (string) $response->getBody();

        try {
            $json = json_decode($rawBody, true, 512, \JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JsonRpcCallException(
                sprintf('Invalid JSON response from %s: HTTP %d, body[0..256]=%s', $method, $response->getStatusCode(), substr($rawBody, 0, 256)),
                $this->unreadable($response),
                0,
                $exception,
            );
        }

        if (!is_array($json)) {
            throw new JsonRpcCallException(sprintf('Invalid ETH RPC response from %s: not a JSON object', $method), $this->unreadable($response));
        }

        if (isset($json['error']) && is_array($json['error'])) {
            $err     = $json['error'];
            $codeRaw = $err['code'] ?? null;
            $code    = is_numeric($codeRaw) ? (int) $codeRaw : 0;
            $message = Wire::str($err['message'] ?? null, 'unknown error');

            throw new JsonRpcCallException(sprintf('ETH RPC error from %s: [%d] %s', $method, $code, $message), JsonRpcFailure::RpcError, $code);
        }

        if (!\array_key_exists('result', $json)) {
            throw new JsonRpcCallException(sprintf('Invalid ETH RPC response from %s: missing "result" field', $method), isset($json['error']) ? JsonRpcFailure::RpcError : $this->unreadable($response));
        }

        return new JsonRpcReply($json['result'], $response->getStatusCode());
    }

    private function unreadable(ResponseInterface $response): JsonRpcFailure
    {
        return $response->getStatusCode() >= 400 ? JsonRpcFailure::HttpStatus : JsonRpcFailure::Malformed;
    }

    /**
     * @param list<mixed> $params
     */
    private function send(string $method, array $params): ResponseInterface
    {
        $payload = [
            'jsonrpc' => '2.0',
            'method'  => $method,
            'params'  => $params,
            'id'      => ++$this->idCounter,
        ];

        try {
            $body = json_encode($payload, \JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JsonRpcCallException(sprintf('Failed to encode request for %s', $method), JsonRpcFailure::Encoding, 0, $exception);
        }

        $request = $this->requestFactory
            ->createRequest('POST', $this->rpcUrl)
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streamFactory->createStream($body));

        try {
            return $this->http->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new JsonRpcCallException(sprintf('HTTP transport error calling %s: %s', $method, $exception->getMessage()), JsonRpcFailure::Transport, 0, $exception);
        }
    }
}
