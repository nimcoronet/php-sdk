<?php

declare(strict_types=1);

namespace App\Command;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\Record;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:setup', description: 'Create the "notes" collection idempotently')]
final class SetupCommand extends Command
{
    public function __construct(private readonly string $coronetUrl)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $email = $this->env('CORONET_SUPERUSER_EMAIL');
        $password = $this->env('CORONET_SUPERUSER_PASSWORD');
        if ($email === '' || $password === '') {
            $output->writeln('<error>Set CORONET_SUPERUSER_EMAIL and CORONET_SUPERUSER_PASSWORD (environment or .env.local).</error>');

            return Command::FAILURE;
        }

        $pb = new Client($this->coronetUrl);

        try {
            $pb->collection('_superusers')->authWithPassword($email, $password);

            $users = $pb->send('/api/collections/users', ['method' => 'GET']);
            $usersId = $this->extractId($users);
            if ($usersId === '') {
                $output->writeln('<error>Could not resolve the "users" collection id.</error>');

                return Command::FAILURE;
            }

            try {
                $pb->send('/api/collections/notes', ['method' => 'GET']);
                $output->writeln('Collection "notes" already exists; nothing to do.');

                return Command::SUCCESS;
            } catch (ClientResponseError $error) {
                if ($error->status !== 404) {
                    throw $error;
                }
            }

            $pb->send('/api/collections', [
                'method' => 'POST',
                'body' => [
                    'name' => 'notes',
                    'type' => 'base',
                    'fields' => [
                        ['name' => 'title', 'type' => 'text', 'required' => true],
                        ['name' => 'body', 'type' => 'editor'],
                        ['name' => 'image', 'type' => 'file', 'maxSelect' => 1, 'maxSize' => 5242880, 'thumbs' => ['200x200']],
                        [
                            'name' => 'user',
                            'type' => 'relation',
                            'collectionId' => $usersId,
                            'required' => true,
                            'cascadeDelete' => true,
                            'maxSelect' => 1,
                        ],
                        ['name' => 'created', 'type' => 'autodate', 'onCreate' => true],
                        ['name' => 'updated', 'type' => 'autodate', 'onCreate' => true, 'onUpdate' => true],
                    ],
                    'listRule' => 'user = @request.auth.id',
                    'viewRule' => 'user = @request.auth.id',
                    'createRule' => 'user = @request.auth.id',
                    'updateRule' => 'user = @request.auth.id',
                    'deleteRule' => 'user = @request.auth.id',
                ],
            ]);

            $output->writeln('Created collection "notes" with user-scoped rules.');

            return Command::SUCCESS;
        } catch (ClientResponseError $error) {
            $output->writeln('<error>' . $error->getMessage() . ' (HTTP ' . $error->status . ')</error>');

            return Command::FAILURE;
        }
    }

    private function env(string $name): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? trim($value) : '';
    }

    private function extractId(mixed $collection): string
    {
        if (is_array($collection)) {
            $id = $collection['id'] ?? null;
        } elseif ($collection instanceof Record) {
            $id = $collection->id !== '' ? $collection->id : $collection->get('id');
        } elseif (is_object($collection) && isset($collection->id)) {
            $id = $collection->id;
        } else {
            $id = null;
        }

        return is_string($id) ? $id : '';
    }
}
