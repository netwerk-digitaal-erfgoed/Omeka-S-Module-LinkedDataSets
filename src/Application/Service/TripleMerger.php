<?php

declare(strict_types=1);

namespace LinkedDataSets\Application\Service;

use EasyRdf\Graph;

/**
 * Combines the per-resource N-Triples files of a crawl into one graph.
 *
 * Every file is parsed with its own parse call. EasyRdf gives the blank nodes
 * of each parse call fresh identifiers, so equal labels in different files
 * (each file numbers its blank nodes from _:genid1) stay distinct nodes.
 * Concatenating the files and parsing them once would merge them.
 */
final class TripleMerger
{
    public function merge(string $folder): Graph
    {
        $graph = new Graph();

        foreach (glob($folder . '/*.nt') ?: [] as $file) {
            $triples = file_get_contents($file);
            if ($triples === false) {
                throw new \RuntimeException("Could not read $file");
            }
            $graph->parse($triples, 'ntriples', 'file://' . $file);
        }

        return $graph;
    }
}
