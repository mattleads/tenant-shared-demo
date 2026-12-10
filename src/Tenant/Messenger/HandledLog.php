<?php

namespace App\Tenant\Messenger;

use App\Tenant\TenantConnection;
use App\Tenant\TenantContext;
use Doctrine\DBAL\Connection;

/** One line per handled message in var/log/handled.log: when, which process, which tenant, how many connects so far. */
final class HandledLog
{
    public static function line(string $what, Connection $connection): void
    {
        $line = sprintf("%s pid=%d tenant=%s %s connects=%d open=%d\n",
            (new \DateTimeImmutable())->format('H:i:s.v'), getmypid(), substr(TenantContext::current()->uuid, 0, 8), $what, TenantConnection::$connects, $connection instanceof TenantConnection ? count($connection->open()) : -1);
        file_put_contents(dirname(__DIR__, 3).'/var/log/handled.log', $line, FILE_APPEND);
        file_put_contents('php://stderr', $line);
    }
}
