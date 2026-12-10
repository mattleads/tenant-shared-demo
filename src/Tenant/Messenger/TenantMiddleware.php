<?php

namespace App\Tenant\Messenger;

use App\Tenant\Tenant;
use App\Tenant\TenantContext;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * Sets the tenant of a received message for the handlers, in the process that runs them.
 *
 * With `messenger:consume --concurrency` (Symfony 8.2) the worker events fire in the parent process, which fetches,
 * acks and retries, while the bus and the handlers run in a child process. TenantWorkerListener therefore sets the
 * tenant where the retry and failure sends happen, and this middleware sets it where the handlers run: the stamp
 * travels with the envelope, the listener does not. Without --concurrency both run in the same process and agree.
 *
 * Entities of the previous tenant are dropped when the tenant changes; TenantConnection reconnects on the next query.
 *
 * On a plain worker the listener and this middleware run in the same process, so the middleware puts back what it
 * found rather than clearing: the failure transport (doctrine://default, the tenant's own table) sends after the
 * handler failed, and clearing here would leave that send without a tenant.
 */
final class TenantMiddleware implements MiddlewareInterface
{
    private ?string $last = null;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $stamp = $envelope->last(TenantStamp::class);
        if ($stamp === null) {
            return $stack->next()->handle($envelope, $stack);
        }
        if ($this->last !== null && $this->last !== $stamp->tenant) {
            $this->em->clear();
        }
        $this->last = $stamp->tenant;
        $previous = TenantContext::has() ? TenantContext::current() : null;
        TenantContext::set(new Tenant($stamp->tenant));
        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            $previous !== null ? TenantContext::set($previous) : TenantContext::clear();
        }
    }
}
