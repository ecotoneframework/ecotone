<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling\Unit;

use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\Messaging\BaseEcotoneTestCase;
use Test\Ecotone\Modelling\Fixture\CommandHandler\Aggregate\InMemoryStateStoredRepository;
use Test\Ecotone\Modelling\Fixture\CustomRepositories\EventSourcing\Comment;
use Test\Ecotone\Modelling\Fixture\CustomRepositories\Standard\Article;
use Test\Ecotone\Modelling\Fixture\CustomRepositories\Standard\ArticleRepository;
use Test\Ecotone\Modelling\Fixture\CustomRepositories\Standard\Author;
use Test\Ecotone\Modelling\Fixture\CustomRepositories\Standard\Page;
use Test\Ecotone\Modelling\Fixture\CustomRepositories\Standard\PageRepository;
use Test\Ecotone\Modelling\Fixture\CustomRepositories\Standard\RepositoryBusinessInterface;

/**
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class CustomRepositoriesTest extends BaseEcotoneTestCase
{
    public function test_using_custom_repository_for_standard_aggregates()
    {
        $articleRepository = ArticleRepository::createEmpty();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [Article::class, ArticleRepository::class, RepositoryBusinessInterface::class, Page::class, Author::class],
            [ArticleRepository::class => $articleRepository],
            enabledModules: [],
        );

        $this->verify(Article::create('123'), $ecotoneLite, 'create.article', Article::class, $articleRepository);
        $this->assertEquals(
            Article::create('123'),
            $ecotoneLite->getGateway(RepositoryBusinessInterface::class)->getArticle('123')
        );
    }

    public function test_using_two_custom_repositories_for_standard_aggregates()
    {
        $articleRepository = ArticleRepository::createEmpty();
        $pageRepository = PageRepository::createEmpty();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [Article::class, ArticleRepository::class, Page::class, Author::class, PageRepository::class, RepositoryBusinessInterface::class],
            [
                ArticleRepository::class => $articleRepository,
                PageRepository::class => $pageRepository,
            ],
            enabledModules: [],
        );

        $this->verify(Article::create('123'), $ecotoneLite, 'create.article', Article::class, $articleRepository);
        $this->verify(Page::create('123'), $ecotoneLite, 'create.page', Page::class, $pageRepository);
        $this->assertEquals(
            Article::create('123'),
            $ecotoneLite->getGateway(RepositoryBusinessInterface::class)->getArticle('123')
        );
        $this->assertEquals(
            Page::create('123'),
            $ecotoneLite->getGateway(RepositoryBusinessInterface::class)->getPage('123')
        );
    }

    public function test_aggregate_is_refused_when_none_of_the_registered_repositories_takes_it(): void
    {
        $articleRepository = ArticleRepository::createEmpty();
        $pageRepository = PageRepository::createEmpty();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [Article::class, ArticleRepository::class, Page::class, PageRepository::class, Author::class, RepositoryBusinessInterface::class],
            [
                ArticleRepository::class => $articleRepository,
                PageRepository::class => $pageRepository,
            ],
            enabledModules: [],
        );

        $this->expectExceptionMessage(
            'There is no repository available for aggregate: ' . Author::class . '. '
            . 'No registered repository takes it: either none is registered for this kind of aggregate (state-stored or event-sourced), or several are, so each decides in canHandle() which aggregates it keeps, and none of them took this one. '
            . 'Either register a #[Repository] service whose canHandle() returns true for this class, '
            . 'or for an event-sourced aggregate enable ModulePackageList::EVENT_SOURCING_PACKAGE, whose event store keeps it when no other event-sourced repository is registered, '
            . 'or for a state-stored aggregate name the class where a repository is configured, as in DbalConfiguration::withDoctrineORMRepositories(true, [' . Author::class . '::class]), '
            . 'or enable DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true) without documentStoreRelatedAggregates, which keeps every state-stored aggregate the other repositories leave.'
        );

        $ecotoneLite->sendCommandWithRouting('create.author', '123');
    }

    #[DataProvider('enterpriseMode')]
    public function test_default_repository_is_used_when_multiple_repositories_are_registered_for_different_type(
        bool $isEnterprise
    ) {
        $articleRepository = ArticleRepository::createEmpty();
        $pageRepository = PageRepository::createEmpty();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [Article::class, ArticleRepository::class, Page::class, PageRepository::class, Comment::class],
            [
                ArticleRepository::class => $articleRepository,
                PageRepository::class => $pageRepository,
            ],
            enabledModules: [],
            licenceKey: $isEnterprise ? LicenceTesting::VALID_LICENCE : null,
        );

        // We have provided multiple standard repositories, therefore there is single Event Sourced repository
        $ecotoneLite->sendCommandWithRouting('create.comment', '123');

        $this->assertNotNull($ecotoneLite->getAggregate(Comment::class, '123'));
    }

    private function verify(object $expectedAggregate, FlowTestSupport $ecotoneLite, string $creationMethod, string $className, ?InMemoryStateStoredRepository $customRepository): void
    {
        $this->assertEquals(
            $expectedAggregate,
            $ecotoneLite
                ->sendCommandWithRouting($creationMethod, '123')
                ->getAggregate($className, '123')
        );

        if ($customRepository) {
            $this->assertEquals(
                $expectedAggregate,
                $customRepository->findBy($className, ['id' => '123'])
            );
        }
    }
}
