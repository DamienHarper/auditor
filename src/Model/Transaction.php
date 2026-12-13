<?php

declare(strict_types=1);

namespace DH\Auditor\Model;

use DH\Auditor\Event\Dto\AssociateEventDto;
use DH\Auditor\Event\Dto\DissociateEventDto;
use DH\Auditor\Event\Dto\InsertEventDto;
use DH\Auditor\Event\Dto\RemoveEventDto;
use DH\Auditor\Event\Dto\UpdateEventDto;
use DH\Auditor\Tests\Model\TransactionTest;
use Symfony\Component\Uid\Ulid;

/**
 * @see TransactionTest
 */
class Transaction implements TransactionInterface
{
    private ?string $transaction_id = null;

    /**
     * @var InsertEventDto[]
     */
    private array $inserted = [];

    /**
     * @var UpdateEventDto[]
     */
    private array $updated = [];

    /**
     * @var RemoveEventDto[]
     */
    private array $removed = [];

    /**
     * Sources already in $removed: keeps remove() in constant time.
     *
     * @var null|\WeakMap<object, true>
     */
    private ?\WeakMap $removedSources = null;

    /**
     * @var AssociateEventDto[]
     */
    private array $associated = [];

    /**
     * @var DissociateEventDto[]
     */
    private array $dissociated = [];

    /**
     * Returns transaction ID (ULID).
     */
    public function getTransactionId(): string
    {
        if (null === $this->transaction_id) {
            $this->transaction_id = (string) new Ulid();
        }

        return $this->transaction_id;
    }

    /**
     * @return array<InsertEventDto>
     */
    public function getInserted(): array
    {
        return $this->inserted;
    }

    /**
     * @return array<UpdateEventDto>
     */
    public function getUpdated(): array
    {
        return $this->updated;
    }

    /**
     * @return array<RemoveEventDto>
     */
    public function getRemoved(): array
    {
        return $this->removed;
    }

    /**
     * @return array<AssociateEventDto>
     */
    public function getAssociated(): array
    {
        return $this->associated;
    }

    /**
     * @return array<DissociateEventDto>
     */
    public function getDissociated(): array
    {
        return $this->dissociated;
    }

    public function reset(): void
    {
        $this->transaction_id = null;
        $this->inserted = [];
        $this->updated = [];
        $this->removed = [];
        $this->removedSources = null;
        $this->associated = [];
        $this->dissociated = [];
    }

    public function insert(object $source, array $changeset): void
    {
        $this->inserted[] = new InsertEventDto($source, $changeset);
    }

    public function update(object $source, array $changeset): void
    {
        $this->updated[] = new UpdateEventDto($source, $changeset);
    }

    public function remove(object $source, mixed $id): void
    {
        // Deduplicate: a soft-delete (Gedmo) can cause the same entity to be added
        // both from TransactionHydrator::hydrateWithScheduledDeletions() and from
        // DoctrineSubscriber::postSoftDelete(), depending on listener registration order.
        // @see https://github.com/DamienHarper/auditor/issues/296
        $this->removedSources ??= new \WeakMap();
        if (isset($this->removedSources[$source])) {
            return;
        }

        $this->removedSources[$source] = true;
        $this->removed[] = new RemoveEventDto($source, $id);
    }

    public function associate(object $source, object $target, array $mapping): void
    {
        $this->associated[] = new AssociateEventDto($source, $target, $mapping);
    }

    public function dissociate(object $source, object $target, array $mapping): void
    {
        $this->dissociated[] = new DissociateEventDto($source, $target, $mapping);
    }
}
