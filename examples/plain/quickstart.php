<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Coronet\Client;
use Coronet\ClientResponseError;

$url = getenv('CORONET_URL') ?: 'http://127.0.0.1:8090';
$collection = getenv('CORONET_COLLECTION') ?: 'posts';
$email = getenv('CORONET_EMAIL') ?: 'demo@example.com';
$password = getenv('CORONET_PASSWORD') ?: '12345678';

$pb = new Client($url);

try {
    $pb->collection('users')->authWithPassword($email, $password);
    echo "Signed in as {$email}\n";
} catch (ClientResponseError $e) {
    if ($e->status !== 400) {
        throw $e;
    }
    $pb->collection('users')->create([
        'email' => $email,
        'password' => $password,
        'passwordConfirm' => $password,
        'name' => 'Demo User',
    ]);
    $pb->collection('users')->authWithPassword($email, $password);
    echo "Signed up and signed in as {$email}\n";
}

try {
    $list = $pb->collection($collection)->getList(1, 5);
} catch (ClientResponseError $e) {
    fwrite(STDERR, "Collection \"{$collection}\" is not available: {$e->getMessage()}\n");
    fwrite(STDERR, "Create it first (fields: title text, body text) or set CORONET_COLLECTION.\n");
    exit(1);
}

echo "{$collection} ({$list->totalItems} total):\n";
foreach ($list->items as $item) {
    echo " - {$item->id}: " . $item->get('title', '(untitled)') . "\n";
}

$created = $pb->collection($collection)->create([
    'title' => 'Hello from the Coronet PHP SDK',
    'body' => 'Created at ' . date(DATE_ATOM),
]);
echo "Created record {$created->id}\n";
