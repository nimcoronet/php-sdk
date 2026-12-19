<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Client;

class BatchService
{
    public function __construct(public Client $client)
    {
    }
}
