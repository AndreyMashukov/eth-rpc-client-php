<?php

declare(strict_types=1);

namespace Amashukov\EthRpc\Vo;

enum CallTraceType: string
{
    case Call         = 'call';
    case Create       = 'create';
    case SelfDestruct = 'suicide';
}
