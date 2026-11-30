<?php

namespace App\MessageHandler;

use App\Message\SlowJob;
use App\Tenant\Messenger\HandledLog;
use Doctrine\DBAL\Connection;
use App\Tenant\TenantContext;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class SlowJobHandler
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function __invoke(SlowJob $message): void
    {
        if ($message->label === 'fail') {
            throw new \RuntimeException('This job always fails, to show where failures land');
        }
        HandledLog::line('job '.$message->label.' start', $this->connection);
        sleep($message->seconds);
        $this->connection->executeQuery('SELECT 1');
        HandledLog::line('job '.$message->label.' done', $this->connection);
    }
}
