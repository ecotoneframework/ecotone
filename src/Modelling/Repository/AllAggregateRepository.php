<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Modelling\Repository;

use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\ResolvedAggregate;

class AllAggregateRepository implements AggregateRepository
{
    /**
     * @param AggregateRepository[] $aggregateRepositories
     */
    public function __construct(private array $aggregateRepositories)
    {
    }

    public function canHandle(string $aggregateClassName): bool
    {
        foreach ($this->aggregateRepositories as $aggregateRepository) {
            if ($aggregateRepository->canHandle($aggregateClassName)) {
                return true;
            }
        }

        return false;
    }

    public function findBy(string $aggregateClassName, array $identifiers): ?ResolvedAggregate
    {
        foreach ($this->aggregateRepositories as $aggregateRepository) {
            if ($aggregateRepository->canHandle($aggregateClassName)) {
                return $aggregateRepository->findBy($aggregateClassName, $identifiers);
            }
        }

        return null;
    }

    public function save(ResolvedAggregate $aggregate, array $metadata): ?int
    {
        foreach ($this->aggregateRepositories as $aggregateRepository) {
            if ($aggregateRepository->canHandle($aggregate->getAggregateClassName())) {
                return $aggregateRepository->save($aggregate, $metadata);
            }
        }
        throw InvalidArgumentException::create(
            'There is no repository available for aggregate: ' . $aggregate->getAggregateClassName() . '. '
            . 'No registered repository takes it: either none is registered for this kind of aggregate (state-stored or event-sourced), or several are, so each decides in canHandle() which aggregates it keeps, and none of them took this one. '
            . 'Either register a #[Repository] service whose canHandle() returns true for this class, '
            . 'or for an event-sourced aggregate enable ModulePackageList::EVENT_SOURCING_PACKAGE, whose event store keeps it when no other event-sourced repository is registered, '
            . 'or for a state-stored aggregate name the class where a repository is configured, as in DbalConfiguration::withDoctrineORMRepositories(true, [' . $aggregate->getAggregateClassName() . '::class]), '
            . 'or enable DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true) without documentStoreRelatedAggregates, which keeps every state-stored aggregate the other repositories leave.'
        );
    }
}
