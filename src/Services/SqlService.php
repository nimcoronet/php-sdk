<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Client;

class SqlService
{
    public function __construct(public Client $client)
    {
    }
}
