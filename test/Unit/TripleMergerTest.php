<?php

declare(strict_types=1);

namespace LinkedDataSetsTest\Unit;

use EasyRdf\Graph;
use EasyRdf\Literal;
use EasyRdf\RdfNamespace;
use EasyRdf\Resource;
use LinkedDataSets\Application\Service\TripleMerger;
use PHPUnit\Framework\TestCase;

/**
 * EasyRdf ships with Omeka core, not with this module. Inside the omekas
 * container (module at modules/LinkedDataSets) its namespace is registered
 * from Omeka's vendor folder; elsewhere the tests are skipped.
 */
final class TripleMergerTest extends TestCase
{
    private const API = 'http://my-lando-app.lndo.site/api/';
    private const O = 'http://omeka.org/s/vocabs/o#';

    private static Graph $graph;

    public static function setUpBeforeClass(): void
    {
        if (!class_exists(Graph::class)) {
            $easyRdf = dirname(__DIR__, 4) . '/vendor/sweetrdf/easyrdf/lib/';
            if (is_dir($easyRdf)) {
                spl_autoload_register(static function (string $class) use ($easyRdf): void {
                    if (str_starts_with($class, 'EasyRdf\\')) {
                        $file = $easyRdf . str_replace('\\', '/', substr($class, 8)) . '.php';
                        if (is_file($file)) {
                            require $file;
                        }
                    }
                });
            }
        }
        if (class_exists(Graph::class)) {
            RdfNamespace::set('o', self::O);
            self::$graph = (new TripleMerger())->merge(__DIR__ . '/../_files/merge');
        }
    }

    protected function setUp(): void
    {
        if (!class_exists(Graph::class)) {
            self::markTestSkipped('EasyRdf (Omeka core) is not available; run in the omekas container.');
        }
    }

    public function testAllTriplesOfAllFilesAreMerged(): void
    {
        self::assertSame(23, self::$graph->countTriples());
    }

    public function testTemplatePropertiesOfDifferentTemplatesStayDistinct(): void
    {
        $template5 = $this->templateProperties(5);
        $template6 = $this->templateProperties(6);

        self::assertCount(2, $template5);
        self::assertCount(2, $template6);
        self::assertSame([], array_intersect($template5, $template6));
    }

    public function testNoBlankNodeCarriesValuesFromTwoTemplates(): void
    {
        foreach (array_merge($this->templateProperties(5), $this->templateProperties(6)) as $bnode) {
            $node = self::$graph->resource($bnode);
            self::assertCount(1, $node->all('o:property'), "$bnode has properties of several templates");
            self::assertCount(1, $node->all('o:alternate_label'), "$bnode has labels of several templates");
        }
    }

    public function testThumbnailStructuresOfDifferentMediaStayDistinct(): void
    {
        $thumb30 = self::$graph->resource(self::API . 'media/30')->get('o:thumbnail_urls');
        $thumb31 = self::$graph->resource(self::API . 'media/31')->get('o:thumbnail_urls');

        self::assertInstanceOf(Resource::class, $thumb30);
        self::assertInstanceOf(Resource::class, $thumb31);
        self::assertNotSame($thumb30->getUri(), $thumb31->getUri());
        self::assertCount(1, $thumb30->all('o:large'));
        self::assertStringEndsWith('/30.jpg', $this->literal($thumb30, 'o:large'));
        self::assertStringEndsWith('/31.jpg', $this->literal($thumb31, 'o:large'));
    }

    public function testBlankNodesStayBlankNodes(): void
    {
        $thumb = self::$graph->resource(self::API . 'media/30')->get('o:thumbnail_urls');

        self::assertInstanceOf(Resource::class, $thumb);
        self::assertTrue($thumb->isBNode());
        foreach ($this->templateProperties(5) as $bnode) {
            self::assertStringStartsWith('_:', $bnode);
        }
    }

    public function testLiteralsContainingBlankNodeLabelsAreUnchanged(): void
    {
        self::assertSame(
            'Blank node labels such as _:genid1 in text must stay as they are',
            $this->literal(self::$graph->resource(self::API . 'resource_templates/6'), 'o:comment')
        );
    }

    public function testEmptyFolderGivesEmptyGraph(): void
    {
        $folder = sys_get_temp_dir() . '/' . uniqid('lds_merge_');
        mkdir($folder);
        try {
            self::assertSame(0, (new TripleMerger())->merge($folder)->countTriples());
        } finally {
            rmdir($folder);
        }
    }

    private function literal(Resource $resource, string $property): string
    {
        $value = $resource->get($property);
        self::assertInstanceOf(Literal::class, $value);

        return (string) $value;
    }

    /**
     * @return list<string> blank-node identifiers of a template's properties
     */
    private function templateProperties(int $templateId): array
    {
        $ids = [];
        $template = self::$graph->resource(self::API . 'resource_templates/' . $templateId);
        foreach ($template->all('o:resource_template_property') as $node) {
            self::assertInstanceOf(Resource::class, $node);
            $ids[] = $node->getUri();
        }
        sort($ids);

        return $ids;
    }
}
