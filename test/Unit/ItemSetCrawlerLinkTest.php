<?php

declare(strict_types=1);

namespace LinkedDataSetsTest\Unit;

use Laminas\EventManager\SharedEventManager;
use Laminas\View\Helper\BasePath;
use Laminas\View\Helper\ServerUrl;
use LinkedDataSets\Application\Service\ItemSetCrawler;
use LinkedDataSets\Infrastructure\Helpers\UriHelper;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Exercises the crawler's queue bookkeeping without HTTP or RDF serialisation:
 * resources are registered directly and the queue is drained the way crawl() does.
 */
final class ItemSetCrawlerLinkTest extends TestCase
{
    private const API = 'http://my-lando-app.lndo.site/api/';

    private ItemSetCrawler $crawler;

    protected function setUp(): void
    {
        $serverUrl = (new ServerUrl())->setScheme('http')->setHost('my-lando-app.lndo.site');
        $basePath = (new BasePath())->setBasePath('');
        $viewHelperManager = new class ($serverUrl, $basePath) {
            /** @var array<string, object> */
            private array $helpers;

            public function __construct(ServerUrl $serverUrl, BasePath $basePath)
            {
                $this->helpers = ['ServerUrl' => $serverUrl, 'BasePath' => $basePath];
            }

            public function get(string $name): object
            {
                return $this->helpers[$name];
            }
        };

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnMap([
            ['LDS\UriHelper', new UriHelper($viewHelperManager)],
            ['SharedEventManager', new SharedEventManager()],
        ]);

        $this->crawler = new ItemSetCrawler($container);
    }

    public function testLinkCycleTerminatesAndQueuesEachUriOnce(): void
    {
        $resources = [
            self::API . 'items/1' => $this->itemLinkingTo(1, 2),
            self::API . 'items/2' => $this->itemLinkingTo(2, 1),
        ];
        $queued = [];

        $this->register($resources[self::API . 'items/1']);
        $queue = $this->getPrivate('resourcesToProcess');
        // Same drain loop as crawl(), with the HTTP fetch replaced by the fixture lookup.
        $iterations = 0;
        while (!empty($queue) && $iterations++ < 10) {
            $uri = array_shift($queue);
            self::assertIsString($uri);
            $queued[] = $uri;
            $this->setPrivate('resourcesToProcess', $queue);
            if (!isset($this->getPrivate('resourcesProcessed')[$uri])) {
                $this->register($resources[$uri]);
            }
            $queue = $this->getPrivate('resourcesToProcess');
        }

        self::assertSame([self::API . 'items/2'], $queued);
        self::assertSame([], $queue);
        self::assertSame(
            [self::API . 'items/1', self::API . 'items/2'],
            array_keys($this->getPrivate('resourcesProcessed'))
        );
    }

    public function testStructuralLinksAreNotQueued(): void
    {
        $this->register([
            '@id' => self::API . 'items/1',
            'o:site' => [['@id' => self::API . 'sites/4']],
            'o:owner' => ['@id' => self::API . 'users/3'],
            'o:media' => [['@id' => self::API . 'media/10']],
        ]);

        self::assertSame([self::API . 'media/10'], $this->getPrivate('resourcesToProcess'));
    }

    /**
     * @return array<string, mixed>
     */
    private function itemLinkingTo(int $id, int $targetId): array
    {
        return [
            '@id' => self::API . 'items/' . $id,
            'o:id' => $id,
            'dcterms:relation' => [[
                'type' => 'resource:item',
                '@id' => self::API . 'items/' . $targetId,
                'value_resource_id' => $targetId,
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $resource
     */
    private function register(array $resource): void
    {
        (new ReflectionMethod(ItemSetCrawler::class, 'registerResource'))->invoke($this->crawler, $resource);
    }

    /**
     * @return array<mixed>
     */
    private function getPrivate(string $name): array
    {
        $value = (new ReflectionProperty(ItemSetCrawler::class, $name))->getValue($this->crawler);
        self::assertIsArray($value);

        return $value;
    }

    private function setPrivate(string $name, mixed $value): void
    {
        (new ReflectionProperty(ItemSetCrawler::class, $name))->setValue($this->crawler, $value);
    }
}
