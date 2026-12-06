<?php

namespace App\Tenant\Messenger;

use App\Tenant\PlacementReader;
use App\Tenant\Tenant;
use App\Tenant\TenantContext;
use Doctrine\DBAL\Connection as DBALConnection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineReceiver;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineSender;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The queue lives in each tenant's own database: one `messenger_messages` table per tenant, read and written through
 * Symfony's Doctrine transport over the DBAL connection the application itself uses. A send from a request joins the
 * request's transaction, so a note and the messages about it commit or roll back together, and nothing a tenant
 * queues leaves its database.
 *
 * One Doctrine transport Connection serves every tenant: TenantConnection picks the database from TenantContext
 * before each query, so this class only sets the tenant around each call. get() polls the placed tenants in rotation,
 * as the Redis MultiTenantTransport does. There is no LISTEN/NOTIFY: a worker can block on one database connection
 * at a time, and a shared worker has one per tenant.
 *
 * Fair use works as on Redis: a tenant at its in-flight cap is skipped until one of its messages is acked or rejected.
 */
final class MultiTenantDoctrineTransport implements TransportInterface, KeepaliveReceiverInterface, MessageCountAwareInterface
{
    private readonly DoctrineReceiver $receiver;
    private readonly DoctrineSender $sender;

    /** Rotates the first tenant read, so a busy tenant cannot starve the others. */
    private int $next = 0;

    /** @param array<string, mixed> $configuration Symfony Doctrine transport configuration (table_name, queue_name, redeliver_timeout) */
    public function __construct(
        DBALConnection $dbal,
        array $configuration,
        SerializerInterface $serializer,
        private readonly PlacementReader $placement,
        private readonly string $kind,
        private readonly ?FairUse $fairUse = null,
    ) {
        // auto_setup would CREATE TABLE on the first miss, inside whatever transaction is open; the table comes from the migrations
        $connection = new Connection(['auto_setup' => false] + $configuration, $dbal);
        $this->receiver = new DoctrineReceiver($connection, $serializer);
        $this->sender = new DoctrineSender($connection, $serializer);
    }

    public function get(int $fetchSize = 1): iterable
    {
        $tenants = $this->placement->tenants();
        $count = \count($tenants);
        for ($i = 0; $i < $count; ++$i) {
            $uuid = $tenants[($this->next + $i) % $count];
            if ($this->fairUse !== null && !$this->fairUse->canTake($uuid, $this->kind)) {
                continue;
            }
            // the receiver returns a generator: it has to be drained while the tenant is set
            $received = $this->as($uuid, fn (): array => iterator_to_array($this->receiver->get(), false));
            foreach ($received as $envelope) {
                $this->next = ($this->next + $i + 1) % $count;
                if ($this->fairUse?->counts($envelope->getMessage())) {
                    $this->fairUse->took($uuid, $this->kind);
                }

                return [$envelope->withoutAll(TenantStamp::class)->with(new TenantStamp($uuid))];
            }
        }

        return [];
    }

    public function ack(Envelope $envelope): void
    {
        $uuid = $this->tenantOf($envelope);
        try {
            $this->as($uuid, fn () => $this->receiver->ack($envelope));
        } finally {
            $this->release($envelope, $uuid);
        }
    }

    public function reject(Envelope $envelope): void
    {
        $uuid = $this->tenantOf($envelope);
        try {
            $this->as($uuid, fn () => $this->receiver->reject($envelope));
        } finally {
            $this->release($envelope, $uuid);
        }
    }

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $uuid = $this->tenantOf($envelope);
        $this->as($uuid, fn () => $this->receiver->keepalive($envelope, $seconds));
        $this->fairUse?->stillWorking($uuid, $this->kind);
    }

    /** Lands in the table of the envelope's tenant, or of the current one: from a request, that is the request's own transaction. */
    public function send(Envelope $envelope): Envelope
    {
        $uuid = $envelope->last(TenantStamp::class)?->tenant ?? TenantContext::current()->uuid;

        return $this->as($uuid, fn (): Envelope => $this->sender->send($envelope->withoutAll(TenantStamp::class)));
    }

    public function getMessageCount(): int
    {
        $total = 0;
        foreach ($this->placement->tenants() as $uuid) {
            $total += $this->as($uuid, fn (): int => $this->receiver->getMessageCount());
        }

        return $total;
    }

    private function release(Envelope $envelope, string $uuid): void
    {
        if ($this->fairUse?->counts($envelope->getMessage())) {
            $this->fairUse->done($uuid, $this->kind);
        }
    }

    private function tenantOf(Envelope $envelope): string
    {
        return $envelope->last(TenantStamp::class)?->tenant
            ?? throw new LogicException('A tenant message without a TenantStamp: it was not read by this transport');
    }

    /** Runs $fn with the tenant set, then puts back whatever was set before (the request's tenant, or none on a worker). */
    private function as(string $uuid, callable $fn): mixed
    {
        $previous = TenantContext::has() ? TenantContext::current() : null;
        TenantContext::set(new Tenant($uuid));
        try {
            return $fn();
        } finally {
            $previous !== null ? TenantContext::set($previous) : TenantContext::clear();
        }
    }
}
