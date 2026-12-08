<?php

declare(strict_types=1);

namespace LinkedDataSets\Application\Service;

use EasyRdf\Graph;
use EasyRdf\RdfNamespace;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Http\Client;
use Laminas\Http\Response;
use Omeka\Entity\Item;
use Psr\Container\ContainerInterface;

final class ItemSetCrawler
{
    protected $serviceLocator;
    private const PER_PAGE = 100;
    private const SORT_BY = 'id';
    private const SORT_ORDER = 'asc';

    private $resourcesProcessed = [];
    private $resourcesToProcess = [];
    private $itemSetId;
    private $folder;
    private $serverUrl;
    private $baseUrl;
    private SharedEventManagerInterface $sharedEventManager;
    private LinkSelector $linkSelector;

    public function __construct(ContainerInterface $serviceLocator)
    {
        $this->serviceLocator = $serviceLocator;
        $this->baseUrl = $this->serviceLocator->get('LDS\UriHelper')->constructUri();
        $this->sharedEventManager = $this->serviceLocator->get('SharedEventManager');
        $this->linkSelector = new LinkSelector($this->baseUrl);
    }
    public function crawl($itemSetId, $folder): void
    {

        $this->detachEventListeners(); // make sure this isn't called twice

        $this->itemSetId = $itemSetId;
        $this->folder = $folder;

        $startpage = 1;

        if (!file_exists($this->folder)) {
            throw new \Exception('The temporary folder does not exists');
        }

        $urlToCrawl = $this->baseUrl . '/api/items?item_set_id=' . $this->itemSetId .
            '&per_page=' . self::PER_PAGE . '&sort_by=' . self::SORT_BY . '&sort_order=' .
            self::SORT_ORDER . '&page=' . $startpage;

        while (!empty($urlToCrawl)) {
            $urlToCrawl = $this->getContentAndNextUri($urlToCrawl);
        }

        // The item set itself belongs in the dump, even when it has no items.
        $this->resourcesToProcess[] = $this->baseUrl . '/api/item_sets/' . $this->itemSetId;

        while (!empty($this->resourcesToProcess)) {
            $resource = array_shift($this->resourcesToProcess);
            if (!isset($this->resourcesProcessed[$resource])) {
                $this->getContent($resource);
                $this->resourcesProcessed[$resource] = 1;
            }
        }
    }

    private function getContent($url): void
    {
        $response = $this->readUrl($url);

        if ($response->getStatusCode() === 200) {
            $this->processContentBody($response->getBody());
            return;
        }

        if ($response->getStatusCode() === 500) {
            error_log("ERROR: 500 on $url");
            exit;
        }

        if ($response->getStatusCode() !== 200) {
            error_log("ERROR: {$response->getStatusCode()} on $url");
        }
    }

    private function processContentBody($omekaItemAsJsonLD)
    {
        $omekaItem = json_decode($omekaItemAsJsonLD, true);
        $this->processOmekaItem($omekaItem);
    }

    private function getContentAndNextUri($url)
    {
        $response = $this->readUrl($url);

        if ($response->getStatusCode() === 200) {
            $this->extractOmekaItems($response->getBody());
            return $this->getNextUri($response->getHeaders()->toString());
        }

        if ($response->getStatusCode() === 500) {
            error_log("ERROR: {$response->getStatusCode()} on $url");
            exit;
        }

        if ($response->getStatusCode() !== 200) {
            error_log("ERROR: {$response->getStatusCode()} on $url");
        }
    }

    private function extractOmekaItems($jsonld_string): void
    {
        $omekaItems = json_decode($jsonld_string, true);
        foreach ($omekaItems as $omekaItem) {
            $this->processOmekaItem($omekaItem);
        }
    }

    public function processOmekaItem($omekaItem): void
    {
        if (isset($omekaItem["@id"])) {
            $id = $omekaItem["@id"];
            $this->registerResource($omekaItem);

            $jsonld_string = json_encode(
                $omekaItem,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK
            );

            $this->saveToDisk($id, $jsonld_string);
        }
    }

    /**
     * Marks the resource as processed and queues the linked resources that
     * belong in the dump and have not been processed yet.
     *
     * @param array<mixed> $omekaItem decoded JSON-LD of one Omeka resource
     */
    private function registerResource(array $omekaItem): void
    {
        $this->resourcesProcessed[$omekaItem["@id"]] = 1;

        foreach ($this->linkSelector->select($omekaItem) as $linkedUri) {
            if (!isset($this->resourcesProcessed[$linkedUri])) {
                $this->resourcesToProcess[] = $linkedUri;
            }
        }
    }

    private function saveToDisk($uri, $jsonld_string): void
    {
        $hashedUri = md5($uri);
        file_put_contents("$this->folder/$hashedUri.nt", $this->convertJsonldToNtriples($uri, $jsonld_string));
    }

    private function convertJsonldToNtriples($uri, $jsonLdString)
    {
        $graph = new Graph($uri);
        RdfNamespace::set('o', 'http://omeka.org/s/vocabs/o#');
        $graph->parse($jsonLdString, "jsonld", $uri);

        return $graph->serialise("nt");
    }

    private function getNextUri($headers)
    {
        # link: <https://www.goudatijdmachine.nl/data/api/items?item_set_id=13004&sort_by=id&sort_order=asc&page=1>; rel="first", <https://www.goudatijdmachine.nl/data/api/items?item_set_id=13004&sort_by=id&sort_order=asc&page=2>; rel="next", <https://www.goudatijdmachine.nl/data/api/items?item_set_id=13004&sort_by=id&sort_order=asc&page=238>; rel="last"

        if (preg_match("/\<([^\>\;]+)\>\; rel\=\"next\"/", $headers, $matches)) {
            return $matches[1];
        }

        return '';
    }

    private function readUrl($url): Response
    {
        try {
            $response =  (new Client($url))->send(); // replace by symfony PSR-7 http client?
        } catch (\Exception $e) {
            $catched = true;
        }

        return $response;
    }

    private function detachEventListeners()
    {
        $this->sharedEventManager->clearListeners(Item::class);
    }
}
