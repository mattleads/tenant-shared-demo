<?php

namespace App\Tests;

use App\Message\SlowJob;
use App\Tenant\Messenger\TenantStamp;
use App\Tenant\Tenant;
use App\Tenant\TenantContext;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Part 4: the queue in each tenant's own database (`tenant-doctrine://default?kind=main`). A message sent for a tenant
 * is a row in that tenant's `messenger_messages` and nowhere else, a send inside a transaction rolls back with it, and
 * the shared worker gets every tenant's messages back stamped with the tenant whose table held them. Needs the tenant
 * databases of scripts/demo.sh.
 */
final class TenantQueueTableTest extends KernelTestCase
{
    private const string A = '11111111-1111-4111-8111-111111111111';
    private const string B = '22222222-2222-4222-8222-222222222222';

    private TransportInterface $transport;
    private Connection $connection;
    /** @var array{?string, ?string} */
    private array $dsnBefore;

    protected function setUp(): void
    {
        // phpunit.dist.xml points the transport at Redis; the kernel reads the DSN at runtime, from $_ENV first
        $this->dsnBefore = [$_ENV['MESSENGER_TRANSPORT_DSN'] ?? null, $_SERVER['MESSENGER_TRANSPORT_DSN'] ?? null];
        $_ENV['MESSENGER_TRANSPORT_DSN'] = $_SERVER['MESSENGER_TRANSPORT_DSN'] = 'tenant-doctrine://default?kind=main';
        self::bootKernel();
        $this->transport = static::getContainer()->get('messenger.transport.async');
        $this->connection = static::getContainer()->get('doctrine.dbal.default_connection');
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
        TenantContext::reset();
        [$_ENV['MESSENGER_TRANSPORT_DSN'], $_SERVER['MESSENGER_TRANSPORT_DSN']] = $this->dsnBefore;
    }

    public function testAMessageSentForATenantIsARowInThatTenantsDatabaseOnly(): void
    {
        TenantContext::set(new Tenant(self::A));
        $this->transport->send(new Envelope(new SlowJob(1, 'for A')));
        TenantContext::clear();

        self::assertSame(1, $this->rows(self::A));
        self::assertSame(0, $this->rows(self::B));
    }

    public function testASendInsideATransactionRollsBackWithIt(): void
    {
        TenantContext::set(new Tenant(self::A));
        $this->connection->beginTransaction();
        $this->transport->send(new Envelope(new SlowJob(1, 'never committed')));
        $this->connection->rollBack();
        TenantContext::clear();

        self::assertSame(0, $this->rows(self::A));
    }

    public function testTheWorkerGetsEveryTenantsMessagesStampedWithTheirTenant(): void
    {
        foreach ([self::A, self::B] as $tenant) {
            TenantContext::set(new Tenant($tenant));
            $this->transport->send(new Envelope(new SlowJob(1, 'for '.substr($tenant, 0, 8))));
        }
        TenantContext::clear();

        $seen = [];
        for ($i = 0; $i < 2; ++$i) {
            foreach ($this->transport->get() as $envelope) {
                $stamp = $envelope->last(TenantStamp::class);
                self::assertNotNull($stamp);
                self::assertSame('for '.substr($stamp->tenant, 0, 8), $envelope->getMessage()->label);
                $seen[] = $stamp->tenant;
                $this->transport->ack($envelope);
            }
        }

        self::assertEqualsCanonicalizing([self::A, self::B], $seen);
        self::assertSame([], iterator_to_array($this->transport->get(), false));
        self::assertSame(0, $this->rows(self::A));
        self::assertSame(0, $this->rows(self::B));
        self::assertFalse(TenantContext::has(), 'the transport leaves no tenant behind on a worker');
    }

    private function rows(string $tenant): int
    {
        TenantContext::set(new Tenant($tenant));
        try {
            return (int) $this->connection->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'main'");
        } finally {
            TenantContext::clear();
        }
    }

    private function purge(): void
    {
        foreach ([self::A, self::B] as $tenant) {
            TenantContext::set(new Tenant($tenant));
            $this->connection->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'main'");
        }
        TenantContext::clear();
    }
}
