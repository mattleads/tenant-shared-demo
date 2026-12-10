<?php

namespace App\Tenant\Messenger;

use App\Tenant\PlacementReader;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * `tenant-doctrine://<dbal connection>?kind=main|reports[&<doctrine transport options>]`: the queue tables of a shared
 * deployment's tenants. As with `tenant-multi://`, the transport keeps its name in config/packages/messenger.yaml and
 * only the DSN changes, so routing and `fromTransport` match in both modes. A dedicated deployment uses Symfony's own
 * `doctrine://default?queue_name=main`, which is the same table in its one database.
 *
 * @implements TransportFactoryInterface<MultiTenantDoctrineTransport>
 */
final class MultiTenantDoctrineTransportFactory implements TransportFactoryInterface
{
    private const string SCHEME = 'tenant-doctrine://';

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly PlacementReader $placement,
        private readonly FairUse $fairUse,
    ) {
    }

    public function createTransport(#[\SensitiveParameter] string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        $parts = parse_url($dsn);
        if ($parts === false || !isset($parts['host'])) {
            throw new \InvalidArgumentException('A tenant-doctrine DSN names a DBAL connection, e.g. tenant-doctrine://default');
        }
        parse_str($parts['query'] ?? '', $query);
        $kind = (string) ($query['kind'] ?? 'main');
        if (!isset(MultiTenantTransport::KINDS[$kind])) {
            throw new \InvalidArgumentException(sprintf('Unknown tenant queue kind "%s"', $kind));
        }

        // Only what Symfony's Doctrine Connection accepts; the queue of a kind is the queue_name of the same table.
        $accepted = array_flip(['table_name', 'redeliver_timeout', 'auto_setup']);
        $configuration = Connection::buildConfiguration('doctrine://'.$parts['host'], ['queue_name' => $kind] + array_intersect_key($query + $options, $accepted));

        return new MultiTenantDoctrineTransport($this->registry->getConnection($configuration['connection']), $configuration, $serializer, $this->placement, $kind, $this->fairUse);
    }

    public function supports(#[\SensitiveParameter] string $dsn, array $options): bool
    {
        return str_starts_with($dsn, self::SCHEME);
    }
}
