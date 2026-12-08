<?php

declare(strict_types=1);

namespace LinkedDataSetsTest\Unit;

use LinkedDataSets\Application\Service\LinkSelector;
use PHPUnit\Framework\TestCase;

final class LinkSelectorTest extends TestCase
{
    private const BASE_URL = 'http://my-lando-app.lndo.site';
    private const API = self::BASE_URL . '/api/';

    private LinkSelector $selector;

    protected function setUp(): void
    {
        $this->selector = new LinkSelector(self::BASE_URL);
    }

    /**
     * @return array<mixed>
     */
    private function fixture(string $name): array
    {
        $json = file_get_contents(__DIR__ . '/../_files/crawler/' . $name . '.json');
        self::assertIsString($json);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return list<string>
     */
    private function selectFrom(string $fixture): array
    {
        return $this->selector->select($this->fixture($fixture));
    }

    // Explicit metadata links are followed

    public function testResourceItemMetadataValueIsFollowed(): void
    {
        self::assertContains(self::API . 'items/97510', $this->selectFrom('item-97520'));
    }

    public function testPlainResourceAndItemSetMetadataValuesAreFollowed(): void
    {
        $links = $this->selectFrom('item-97520');

        self::assertContains(self::API . 'items/97521', $links);
        self::assertContains(self::API . 'item_sets/97502', $links);
    }

    public function testBackLinkIsSelectedSoTheCrawlerCanDetectTheCycle(): void
    {
        self::assertSame([self::API . 'items/97520'], $this->selectFrom('item-97521'));
    }

    // Supporting structural resources are included

    public function testMediaAndPrimaryMediaAreFollowed(): void
    {
        $links = $this->selectFrom('item-97520');

        self::assertContains(self::API . 'media/97530', $links);
        self::assertContains(self::API . 'media/97531', $links);
    }

    public function testItemSetsClassAndTemplateAreFollowed(): void
    {
        $links = $this->selectFrom('item-97520');

        self::assertContains(self::API . 'item_sets/97500', $links);
        self::assertContains(self::API . 'item_sets/97501', $links);
        self::assertContains(self::API . 'resource_classes/312', $links);
        self::assertContains(self::API . 'resource_templates/8', $links);
    }

    public function testMediaLinksToParentItem(): void
    {
        self::assertSame([self::API . 'items/97520'], $this->selectFrom('media-97530'));
    }

    public function testTemplatePropertiesAndClassAreFollowedButNotOwner(): void
    {
        $links = $this->selectFrom('resource-template-8');
        sort($links);

        self::assertSame([
            self::API . 'properties/1',
            self::API . 'properties/2',
            self::API . 'resource_classes/312',
        ], $links);
    }

    public function testPropertyLinksToVocabulary(): void
    {
        self::assertSame([self::API . 'vocabularies/6'], $this->selectFrom('property-2'));
    }

    // Site and user structures are not crawled

    public function testSitesOwnersAndThumbnailsAreNotFollowed(): void
    {
        $links = $this->selectFrom('item-97520');

        self::assertNotContains(self::API . 'sites/4', $links);
        self::assertNotContains(self::API . 'users/3', $links);
        self::assertNotContains(self::API . 'assets/5', $links);
    }

    public function testSitePagesAreNotFollowedFromSite(): void
    {
        $links = $this->selectFrom('site-4');

        self::assertSame([], $links);
    }

    public function testBlockAttachmentsOnSitePageAreNotFollowed(): void
    {
        $links = $this->selectFrom('site-page-12');

        self::assertNotContains(self::API . 'items/97599', $links);
        self::assertNotContains(self::API . 'media/97699', $links);
        self::assertSame([], $links);
    }

    // Non-resource values are not fetched

    public function testUriAndLiteralValuesAreNotFollowed(): void
    {
        $links = $this->selectFrom('item-97520');

        self::assertNotContains(self::BASE_URL . '/s/villas/page/about', $links);
        self::assertNotContains('https://example.org/villa', $links);
    }

    public function testResourceValuesOnOtherHostsAreNotFollowed(): void
    {
        self::assertNotContains('https://other-omeka.example.org/api/items/1', $this->selectFrom('item-97520'));
    }

    // Overall result

    public function testCompleteSelectionForItemIsExactAndUnique(): void
    {
        $links = $this->selectFrom('item-97520');
        sort($links);

        self::assertSame([
            self::API . 'item_sets/97500',
            self::API . 'item_sets/97501',
            self::API . 'item_sets/97502',
            self::API . 'items/97510',
            self::API . 'items/97521',
            self::API . 'media/97530',
            self::API . 'media/97531',
            self::API . 'resource_classes/312',
            self::API . 'resource_templates/8',
        ], $links);
    }

    public function testEmptyAndNullReferencesAreIgnored(): void
    {
        $links = $this->selector->select([
            '@id' => self::API . 'items/1',
            'o:primary_media' => null,
            'o:media' => [],
            'o:resource_class' => ['o:id' => 4],
            'schema:license' => [['type' => 'resource:item']],
        ]);

        self::assertSame([], $links);
    }

    public function testBaseUrlWithSubPathAndTrailingSlash(): void
    {
        $selector = new LinkSelector('http://my-lando-app.lndo.site/omeka/');

        $links = $selector->select([
            'o:media' => [
                ['@id' => 'http://my-lando-app.lndo.site/omeka/api/media/1'],
                ['@id' => 'http://my-lando-app.lndo.site/api/media/2'],
            ],
        ]);

        self::assertSame(['http://my-lando-app.lndo.site/omeka/api/media/1'], $links);
    }
}
