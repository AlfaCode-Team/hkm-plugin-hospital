<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;

/**
 * THE ONE DATABASE CONNECTION THIS REQUEST USES.
 *
 * This class holds nothing and does nothing. It exists because of a lifetime,
 * and the lifetime is load-bearing.
 *
 * `DatabasePort` is published by the Database plugin with `bind()`, not
 * `singleton()`. Every `make(DatabasePort::class)` therefore returns a NEW
 * adapter with its own PDO handle. Fourteen repositories each asking the
 * container for one is fourteen connections, and a transaction belongs to a
 * connection: `UnitOfWork` would begin one on a fifteenth handle and the
 * repositories would write outside it, committing row by row as they were
 * issued.
 *
 * Nothing about that is visible. Every write still succeeds, every test that
 * binds a single shared port still passes, and the damage only appears when a
 * write FAILS half way — a patient registered with no visit, a bill with no
 * payment, a sale whose stock never moved. Worse, the revision lock
 * {@see SequenceRepository::nextRevision()} takes to serialise this branch's
 * writers would be taken on a connection holding no transaction, so it would be
 * released at the end of its own statement and serialise nothing: two tills
 * could be handed the same receipt number, which is the single failure SRS 6.3
 * exists to prevent.
 *
 * So the module resolves the port ONCE per request and hands THIS object to
 * every repository and to its own `TransactionManager`. `bindInternal` is
 * shared within the request, so one instance is one connection, and the module
 * is correct whether the port behind it is bound transiently, as a singleton,
 * or swapped per request by a tenancy stage.
 *
 * {@see \Tests\Unit\Plugins\Hospital\Integration\TransactionWiringTest} wires a
 * container the way a live request wires one and fails if this is ever undone.
 */
final readonly class Connection
{
    public function __construct(public DatabasePort $db)
    {
    }
}
