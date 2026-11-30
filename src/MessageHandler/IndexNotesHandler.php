<?php

namespace App\MessageHandler;

use App\Message\IndexNote;
use App\Tenant\Messenger\HandledLog;
use App\Tenant\Tenant;
use App\Tenant\TenantContext;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;

/**
 * A batch handler on a shared worker: one UPDATE per tenant per flush.
 *
 * Messages of several tenants land in the same batch, because the parallel worker pins a batching message class to
 * one child and knows nothing about tenants. A flush is dispatched through the bus with the envelope of one of the
 * batched messages, so at flush time the tenant is that message's tenant, whichever it is. The batch therefore
 * remembers the tenant each message arrived for and sets it again, per group, when it flushes.
 */
#[AsMessageHandler]
final class IndexNotesHandler implements BatchHandlerInterface
{
    private const int BATCH_SIZE = 10;

    /** @var list<array{IndexNote, Acknowledger, string}> The message, its ack and the tenant it arrived for */
    private array $jobs = [];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function __invoke(IndexNote $message, ?Acknowledger $ack = null): mixed
    {
        $tenant = TenantContext::current()->uuid;
        if ($ack === null) {
            $this->index($tenant, [$message->noteId]);

            return null;
        }
        $this->jobs[] = [$message, $ack, $tenant];
        if (\count($this->jobs) >= self::BATCH_SIZE && !$ack->deferFlush()) {
            $this->flush(true);
        }

        return \count($this->jobs);
    }

    public function flush(bool $force): void
    {
        if (!$force && \count($this->jobs) < self::BATCH_SIZE) {
            return;
        }
        $byTenant = [];
        foreach ($this->jobs as [$message, $ack, $tenant]) {
            $byTenant[$tenant][] = [$message, $ack];
        }
        $this->jobs = [];

        $previous = TenantContext::has() ? TenantContext::current() : null;
        try {
            foreach ($byTenant as $tenant => $group) {
                TenantContext::set(new Tenant($tenant));
                try {
                    $this->index($tenant, array_map(static fn (array $job) => $job[0]->noteId, $group));
                    foreach ($group as [, $ack]) {
                        $ack->ack();
                    }
                } catch (\Throwable $e) {
                    foreach ($group as [, $ack]) {
                        $ack->nack($e);
                    }
                }
            }
        } finally {
            $previous !== null ? TenantContext::set($previous) : TenantContext::clear();
        }
    }

    /** @param list<int> $ids */
    private function index(string $tenant, array $ids): void
    {
        $this->connection->executeStatement('UPDATE note SET indexed_at = NOW() WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        HandledLog::line(sprintf('indexed %s for %s', implode(',', $ids), substr($tenant, 0, 8)), $this->connection);
    }
}
