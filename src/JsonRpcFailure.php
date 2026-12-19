<?php

declare(strict_types=1);

namespace Amashukov\EthRpc;

enum JsonRpcFailure
{
    case Encoding;
    case Transport;
    case HttpStatus;
    case RpcError;
    case Malformed;
}
