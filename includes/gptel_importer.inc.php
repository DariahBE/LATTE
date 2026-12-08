<?php
/**
 * Core GPT-EL JSON parser and Neo4j importer service.
 * Supports V7 (MCP cluster-based) and Base/UI JSON schemas, UTF-8 offset normalization,
 * three import modes (all_suggestions, custom, auto), QID deduplication, Variant creation,
 * duplicate text detection, optional Collection assignment, and reasoning/candidate storage.
 */

if (!defined('ROOT_DIR')) {
    define('ROOT_DIR', dirname(__DIR__));
}

class GptElImporter {
    private $client;
    private int $adminNeoId;
    private int $adminSqlId;

    /** @var array<string, array{neo_id: int, label: string}> */
    private array $qidCache = [];

    /** @var array<string, int> */
    private array $variantNodeCache = [];

    /** @var array<int, array<string, bool>> */
    private array $entityVariantEdges = [];

    /** @var array<string, int> */
    private array $intPkCounters = [];

    private bool $cachesLoaded = false;

    public function __construct($client, int $adminNeoId, int $adminSqlId = 0) {
        $this->client = $client;
        $this->adminNeoId = $adminNeoId;
        $this->adminSqlId = $adminSqlId;
    }

    /**
     * Return valid entity node labels from CORENODES/NODEMODEL excluding system labels.
     *
     * @return string[]
     */
    public static function getAvailableEntityLabels(): array {
        $excluded = [
            defined('TEXNODE') ? TEXNODE : 'Text',
            defined('ANNONODE') ? ANNONODE : 'Annotation',
            'Variant',
            'See_Also',
            'Collection',
        ];
        $core = defined('CORENODES') && is_array(CORENODES) ? array_keys(CORENODES) : [];
        $model = defined('NODEMODEL') && is_array(NODEMODEL) ? array_keys(NODEMODEL) : [];
        $all = array_values(array_unique(array_merge($core, $model)));

        $labels = [];
        foreach ($all as $lbl) {
            if (!in_array($lbl, $excluded, true) && isset(NODEMODEL[$lbl])) {
                $labels[] = $lbl;
            }
        }
        return $labels;
    }

    /**
     * Strip <SELECTED_ID>...</SELECTED_ID> tags for clean UI display while keeping raw prose.
     */
    public static function cleanReasoning(string $raw): string {
        $cleaned = preg_replace('/\s*<SELECTED_ID>\s*(?:Q\d+|NIL)\s*<\/SELECTED_ID>\s*/i', ' ', $raw);
        return trim((string)$cleaned);
    }

    /**
     * Parse and normalize a single GPT-EL JSON document string without touching Neo4j.
     * Converts half-open [start_char, end_char) offsets to LATTE 0-based inclusive [starts, stops]
     * UTF-8 code-point offsets and strips <START>...<END> tags when self_detect=False.
     *
     * @throws \InvalidArgumentException When JSON is malformed or missing required fields.
     */
    public static function parseDocument(string $rawJson, string $filename = 'document.json'): array {
        // Remove UTF-8 BOM if present.
        if (str_starts_with($rawJson, "\xEF\xBB\xBF")) {
            $rawJson = substr($rawJson, 3);
        }

        try {
            $doc = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Invalid JSON syntax: ' . $e->getMessage());
        }

        if (!is_array($doc)) {
            throw new \InvalidArgumentException('Root JSON value must be an object.');
        }

        foreach (['original_text', 'embedded_text', 'entity_ids', 'total_entities', 'entities'] as $requiredKey) {
            if (!array_key_exists($requiredKey, $doc)) {
                throw new \InvalidArgumentException("Missing required GPT-EL field '{$requiredKey}'.");
            }
        }

        if (!is_string($doc['original_text']) || !is_array($doc['entities']) || !is_array($doc['entity_ids'])) {
            throw new \InvalidArgumentException('Invalid field types for original_text, entities, or entity_ids.');
        }

        $originalText = $doc['original_text'];
        $rawEntities = $doc['entities'];
        $schemaVariant = (array_key_exists('clusters', $doc) || array_key_exists('detected_language', $doc)) ? 'v7' : 'base';

        $sourceFile = '';
        if (!empty($doc['source_file']) && is_string($doc['source_file'])) {
            $sourceFile = trim($doc['source_file']);
        }
        if ($sourceFile === '') {
            $sourceFile = pathinfo($filename, PATHINFO_FILENAME);
        }

        $detectedLanguage = '';
        if (!empty($doc['detected_language']) && is_string($doc['detected_language'])) {
            $detectedLanguage = trim($doc['detected_language']);
        }

        // Index clusters by cluster_id when present (V7).
        $clusterMap = [];
        if (!empty($doc['clusters']) && is_array($doc['clusters'])) {
            foreach ($doc['clusters'] as $cl) {
                if (is_array($cl) && isset($cl['cluster_id'])) {
                    $clusterMap[(int)$cl['cluster_id']] = $cl;
                }
            }
        }

        // Normalize text and character offsets (handling self_detect=False <START>...<END> delimiters).
        $normalized = self::normalizeTextAndOffsets($originalText, $rawEntities);
        $cleanText = $normalized['text'];
        $cleanLen = $normalized['length'];
        $mappedSpans = $normalized['spans'];

        $annotations = [];
        foreach ($rawEntities as $idx => $ent) {
            if (!is_array($ent)) {
                continue;
            }
            $span = $mappedSpans[$idx] ?? null;
            if ($span === null) {
                continue;
            }
            $starts = $span['starts'];
            $stops = $span['stops'];
            if ($starts < 0 || $stops < $starts || $stops >= $cleanLen) {
                continue;
            }

            $mention = (string)($ent['mention'] ?? '');
            if ($mention === '') {
                $mention = mb_substr($cleanText, $starts, $stops - $starts + 1, 'UTF-8');
            }
            if (trim($mention) === '') {
                continue;
            }

            $rawEid = strtoupper(trim((string)($ent['entity_id'] ?? 'NIL')));
            $entityId = (preg_match('/^Q\d+$/', $rawEid) === 1) ? $rawEid : 'NIL';

            $clusterId = isset($ent['cluster_id']) ? (int)$ent['cluster_id'] : null;
            $cluster = ($clusterId !== null && isset($clusterMap[$clusterId])) ? $clusterMap[$clusterId] : null;

            $rawType = $ent['type'] ?? ($cluster['entity_type'] ?? null);
            $normType = ($rawType !== null && trim((string)$rawType) !== '')
                ? strtoupper(trim((string)$rawType))
                : 'UNK';

            $rawReasoning = (string)($ent['reasoning'] ?? ($cluster['reasoning'] ?? ''));
            $cleanReasoning = self::cleanReasoning($rawReasoning);
            $canonicalName = trim((string)($ent['canonical_name'] ?? ($cluster['canonical_name'] ?? '')));

            $candidates = self::normalizeCandidates($ent['candidate_details'] ?? []);
            $displayName = self::chooseDisplayName($canonicalName, $entityId, $candidates, $mention);

            $annotations[] = [
                'mention' => $mention,
                'starts' => $starts,
                'stops' => $stops,
                'type' => $normType,
                'entity_id' => $entityId,
                'cluster_id' => $clusterId,
                'canonical_name' => $canonicalName,
                'display_name' => $displayName,
                'reasoning' => $cleanReasoning,
                'reasoning_raw' => $rawReasoning,
                'candidates' => $candidates,
            ];
        }

        return [
            'source_file' => $sourceFile,
            'filename' => $filename,
            'schema_variant' => $schemaVariant,
            'detected_language' => $detectedLanguage,
            'text' => $cleanText,
            'text_hash' => hash('sha256', $cleanText),
            'char_count' => $cleanLen,
            'annotations' => $annotations,
        ];
    }

    /**
     * Normalize <START>...<END> delimiter tags (if self_detect=False) and convert
     * 0-based half-open [start_char, end_char) offsets to 0-based inclusive [starts, stops].
     */
    private static function normalizeTextAndOffsets(string $originalText, array $rawEntities): array {
        if ($originalText === '') {
            return ['text' => '', 'length' => 0, 'spans' => []];
        }

        $chars = mb_str_split($originalText, 1, 'UTF-8');
        $totalChars = count($chars);

        // Detect whether entity spans in original_text wrap <START>...<END> tags (self_detect=False).
        $hasDelimiterTags = false;
        if (strpos($originalText, '<START>') !== false && strpos($originalText, '<END>') !== false) {
            foreach ($rawEntities as $ent) {
                if (!is_array($ent) || !isset($ent['start_char'], $ent['end_char'])) {
                    continue;
                }
                $s = (int)$ent['start_char'];
                $e = (int)$ent['end_char'];
                if ($s >= 0 && $e > $s && $e <= $totalChars) {
                    $slice = implode('', array_slice($chars, $s, $e - $s));
                    if (str_starts_with($slice, '<START>') && str_ends_with($slice, '<END>')) {
                        $hasDelimiterTags = true;
                        break;
                    }
                }
            }
        }

        $spans = [];

        if (!$hasDelimiterTags) {
            foreach ($rawEntities as $idx => $ent) {
                if (!is_array($ent) || !isset($ent['start_char'], $ent['end_char'])) {
                    continue;
                }
                $s = max(0, (int)$ent['start_char']);
                $e = min($totalChars, (int)$ent['end_char']) - 1;
                if ($e < $s) {
                    continue;
                }
                $mention = (string)($ent['mention'] ?? '');
                $trimmedSpan = self::alignSpanToMention($chars, $s, $e, $mention);
                $spans[$idx] = $trimmedSpan;
            }
            return [
                'text' => $originalText,
                'length' => $totalChars,
                'spans' => $spans,
            ];
        }

        // Strip <START> and <END> tags in one pass while tracking original->clean code-point indices.
        $cleanChars = [];
        $oldToNew = array_fill(0, $totalChars, -1);
        $i = 0;
        $newIdx = 0;

        while ($i < $totalChars) {
            if ($chars[$i] === '<') {
                if ($i + 7 <= $totalChars && implode('', array_slice($chars, $i, 7)) === '<START>') {
                    $i += 7;
                    continue;
                }
                if ($i + 5 <= $totalChars && implode('', array_slice($chars, $i, 5)) === '<END>') {
                    $i += 5;
                    continue;
                }
            }
            $oldToNew[$i] = $newIdx;
            $cleanChars[] = $chars[$i];
            $newIdx++;
            $i++;
        }

        $cleanLen = count($cleanChars);
        foreach ($rawEntities as $idx => $ent) {
            if (!is_array($ent) || !isset($ent['start_char'], $ent['end_char'])) {
                continue;
            }
            $s = max(0, (int)$ent['start_char']);
            $eExclusive = min($totalChars, (int)$ent['end_char']);

            $cleanStart = -1;
            $cleanStop = -1;
            for ($p = $s; $p < $eExclusive; $p++) {
                if ($oldToNew[$p] !== -1) {
                    if ($cleanStart === -1) {
                        $cleanStart = $oldToNew[$p];
                    }
                    $cleanStop = $oldToNew[$p];
                }
            }
            if ($cleanStart === -1 || $cleanStop < $cleanStart) {
                continue;
            }
            $mention = (string)($ent['mention'] ?? '');
            $spans[$idx] = self::alignSpanToMention($cleanChars, $cleanStart, $cleanStop, $mention);
        }

        return [
            'text' => implode('', $cleanChars),
            'length' => $cleanLen,
            'spans' => $spans,
        ];
    }

    /**
     * Adjust inclusive bounds if GPT-EL's mention string trimmed leading/trailing whitespace.
     *
     * @param string[] $chars
     * @return array{starts: int, stops: int}
     */
    private static function alignSpanToMention(array $chars, int $starts, int $stops, string $mention): array {
        if ($mention === '' || $stops < $starts) {
            return ['starts' => $starts, 'stops' => $stops];
        }
        $slice = implode('', array_slice($chars, $starts, $stops - $starts + 1));
        if ($slice === $mention) {
            return ['starts' => $starts, 'stops' => $stops];
        }
        // Shrink outer whitespace only when the trimmed slice matches the mention.
        $s = $starts;
        $e = $stops;
        while ($s < $e && preg_match('/^\s$/u', $chars[$s])) {
            $s++;
        }
        while ($e > $s && preg_match('/^\s$/u', $chars[$e])) {
            $e--;
        }
        $shrunk = implode('', array_slice($chars, $s, $e - $s + 1));
        if ($shrunk === trim($mention)) {
            return ['starts' => $s, 'stops' => $e];
        }
        return ['starts' => $starts, 'stops' => $stops];
    }

    /**
     * Normalize candidate_details across V7 and Base/UI formats.
     */
    private static function normalizeCandidates($rawCandidates): array {
        if (!is_array($rawCandidates)) {
            return [];
        }
        $out = [];
        foreach ($rawCandidates as $cand) {
            if (!is_array($cand)) {
                continue;
            }
            $qid = strtoupper(trim((string)($cand['entity_id'] ?? '')));
            if (!preg_match('/^Q\d+$/', $qid)) {
                continue;
            }
            $item = [
                'entity_id' => $qid,
                'label' => trim((string)($cand['label'] ?? '')),
                'desc' => trim((string)($cand['desc'] ?? '')),
                'match_score' => isset($cand['match_score']) ? (float)$cand['match_score'] : 0.0,
                'sparql_relations' => is_array($cand['sparql_relations'] ?? null) ? array_values($cand['sparql_relations']) : [],
            ];
            if (isset($cand['aliases']) && is_array($cand['aliases'])) {
                $item['aliases'] = array_values($cand['aliases']);
            }
            if (isset($cand['freq'])) {
                $item['freq'] = (int)$cand['freq'];
            }
            if (!empty($cand['summary_snippet'])) {
                $item['summary_snippet'] = (string)$cand['summary_snippet'];
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * Pick the cleanest display name when creating a new Entity node for a QID.
     */
    private static function chooseDisplayName(string $canonicalName, string $qid, array $candidates, string $mention): string {
        if ($canonicalName !== '') {
            return $canonicalName;
        }
        foreach ($candidates as $cand) {
            if (($cand['entity_id'] ?? '') === $qid && !empty($cand['label']) && $cand['label'] !== $qid) {
                return $cand['label'];
            }
        }
        return trim($mention);
    }

    /**
     * Resolve a GPT-EL type string (PER, LOC, GRP, UNK) to a LATTE CORENODES label
     * according to the selected import mode. Returns null when the mention must be
     * staged as a latte_suggestion.
     */
    public static function resolveTargetEntityLabel(
        string $gptelType,
        string $importMode,
        array $customMap = [],
        ?array $availableLabels = null
    ): ?string {
        if ($importMode === 'all_suggestions') {
            return null;
        }

        $available = $availableLabels ?? self::getAvailableEntityLabels();
        $availableLookup = [];
        foreach ($available as $lbl) {
            $availableLookup[strtolower($lbl)] = $lbl;
        }

        $normType = strtoupper(trim($gptelType));
        if ($normType === '' || $normType === 'NULL') {
            $normType = 'UNK';
        }

        if ($importMode === 'custom') {
            $mapped = trim((string)($customMap[$normType] ?? ''));
            if ($mapped === '' || $mapped === '__SUGGESTION__') {
                return null;
            }
            return $availableLookup[strtolower($mapped)] ?? null;
        }

        // Auto mode: match standard GPT-EL tags against configured CORENODES labels.
        $synonymCandidates = [
            'PER' => ['person', 'people', 'pers', 'per'],
            'PERSON' => ['person', 'people', 'pers', 'per'],
            'LOC' => ['place', 'location', 'places', 'locations', 'gpe', 'loc'],
            'LOCATION' => ['place', 'location', 'places', 'locations', 'gpe', 'loc'],
            'GPE' => ['place', 'location', 'gpe', 'loc'],
            'GRP' => ['organization', 'organisation', 'group', 'org', 'grp'],
            'ORG' => ['organization', 'organisation', 'group', 'org', 'grp'],
            'ORGANIZATION' => ['organization', 'organisation', 'group', 'org'],
        ];

        if (isset($synonymCandidates[$normType])) {
            foreach ($synonymCandidates[$normType] as $cand) {
                if (isset($availableLookup[$cand])) {
                    return $availableLookup[$cand];
                }
            }
        }

        if ($normType !== 'UNK' && isset($availableLookup[strtolower($normType)])) {
            return $availableLookup[strtolower($normType)];
        }

        return null;
    }

    /**
     * Preload existing QID->Entity mappings and integer PK max values once per batch job.
     */
    public function preloadCaches(): void {
        if ($this->cachesLoaded) {
            return;
        }

        $available = self::getAvailableEntityLabels();
        $wikidataPropsByLabel = [];

        foreach ($available as $label) {
            $model = NODEMODEL[$label] ?? [];
            foreach ($model as $prop => $meta) {
                if (strtolower((string)($meta[1] ?? '')) === 'wikidata') {
                    $wikidataPropsByLabel[$label] = $prop;
                    break;
                }
            }
        }

        foreach ($wikidataPropsByLabel as $label => $prop) {
            $safeLabel = preg_replace('/[^a-zA-Z0-9_]/', '', $label);
            $safeProp = preg_replace('/[^a-zA-Z0-9_]/', '', $prop);
            $res = $this->client->run(
                "MATCH (n:{$safeLabel}) WHERE n.{$safeProp} IS NOT NULL RETURN id(n) AS nid, n.{$safeProp} AS qid"
            );
            foreach ($res as $row) {
                $qid = strtoupper(trim((string)($row->get('qid') ?? '')));
                if (preg_match('/^Q\d+$/', $qid) && !isset($this->qidCache[$qid])) {
                    $this->qidCache[$qid] = [
                        'neo_id' => (int)$row->get('nid'),
                        'label' => $label,
                    ];
                }
            }
        }

        // Also scan fallback wikidata_id on entity types without a schema wikidata field.
        if (!empty($available)) {
            $fbRes = $this->client->run(
                'MATCH (n) WHERE any(lbl IN labels(n) WHERE lbl IN $labels) AND n.wikidata_id IS NOT NULL
                 RETURN id(n) AS nid, labels(n)[0] AS lbl, n.wikidata_id AS qid',
                ['labels' => $available]
            );
            foreach ($fbRes as $row) {
                $qid = strtoupper(trim((string)($row->get('qid') ?? '')));
                if (preg_match('/^Q\d+$/', $qid) && !isset($this->qidCache[$qid])) {
                    $this->qidCache[$qid] = [
                        'neo_id' => (int)$row->get('nid'),
                        'label' => (string)$row->get('lbl'),
                    ];
                }
            }
        }

        $this->cachesLoaded = true;
    }

    /**
     * Check whether a document with the same source_file or text content hash already exists.
     */
    public function findDuplicateText(string $sourceFile, string $textHash): ?array {
        $textLabel = preg_replace('/[^a-zA-Z0-9_]/', '', defined('TEXNODE') ? TEXNODE : 'Text');
        $pkProp = $this->resolveTextIntPrimaryKey() ?? 'uid';
        $safePk = preg_replace('/[^a-zA-Z0-9_]/', '', $pkProp);

        $query = "
            MATCH (t:{$textLabel})
            WHERE (\$sourceFile <> '' AND t.gptel_source_file = \$sourceFile)
               OR (\$textHash <> '' AND t.gptel_text_hash = \$textHash)
            RETURN id(t) AS neo_id, t.{$safePk} AS prop_id, t.gptel_source_file AS matched_sf, t.gptel_text_hash AS matched_hash
            LIMIT 1
        ";
        $res = $this->client->run($query, [
            'sourceFile' => $sourceFile,
            'textHash' => $textHash,
        ]);

        if ($res->count() === 0) {
            return null;
        }

        $row = $res->first();
        $reason = ((string)($row->get('matched_sf') ?? '') === $sourceFile && $sourceFile !== '')
            ? "Duplicate source_file '{$sourceFile}'"
            : 'Identical document text hash';

        return [
            'neo_id' => (int)$row->get('neo_id'),
            'prop_id' => $row->get('prop_id') !== null ? (int)$row->get('prop_id') : (int)$row->get('neo_id'),
            'reason' => $reason,
        ];
    }

    /**
     * Import one parsed GPT-EL document inside a single Neo4j transaction.
     */
    public function importDocument(array $parsed, array $options = []): array {
        $this->preloadCaches();

        $dup = $this->findDuplicateText($parsed['source_file'], $parsed['text_hash']);
        if ($dup !== null) {
            return [
                'status' => 'duplicate_skipped',
                'duplicate_of_text_id' => $dup['prop_id'],
                'duplicate_reason' => $dup['reason'],
                'annotations_count' => 0,
                'entities_created_count' => 0,
                'variants_created_count' => 0,
                'suggestions_count' => 0,
            ];
        }

        $importMode = (string)($options['import_mode'] ?? 'auto');
        if (!in_array($importMode, ['all_suggestions', 'custom', 'auto'], true)) {
            $importMode = 'auto';
        }
        $customMap = is_array($options['type_map'] ?? null) ? $options['type_map'] : [];
        $collectionId = isset($options['collection_id']) && is_numeric($options['collection_id'])
            ? (int)$options['collection_id']
            : 0;

        $availableLabels = self::getAvailableEntityLabels();
        $tsx = $this->client->beginTransaction();

        // Buffer cache additions and promote them only after commit succeeds.
        $pendingQids = [];
        $pendingVariantNodes = [];
        $pendingVariantEdges = [];
        $pendingIntPks = [];

        try {
            [$textNeoId, $textPropId] = $this->createTextNode($tsx, $parsed, $pendingIntPks);

            if ($collectionId > 0) {
                $this->attachTextToCollection($tsx, $textNeoId, $collectionId);
            }

            $entitiesCreated = 0;
            $variantsCreated = 0;
            $annotationsCreated = 0;
            $suggestions = [];
            $seenAnnotations = [];
            $seenSuggestions = [];

            foreach ($parsed['annotations'] as $anno) {
                $qid = $anno['entity_id'];
                $starts = (int)$anno['starts'];
                $stops = (int)$anno['stops'];
                $mention = trim((string)$anno['mention']);

                $targetEntity = null;
                $targetLabelForNew = null;

                if ($importMode !== 'all_suggestions' && $qid !== 'NIL') {
                    if ($importMode === 'custom') {
                        $mappedLabel = self::resolveTargetEntityLabel($anno['type'], 'custom', $customMap, $availableLabels);
                        if ($mappedLabel !== null) {
                            $targetEntity = $pendingQids[$qid] ?? ($this->qidCache[$qid] ?? null);
                            $targetLabelForNew = $mappedLabel;
                        }
                    } else {
                        // Auto mode: reuse pre-existing QID entity if present, otherwise resolve type from CORENODES.
                        $existing = $pendingQids[$qid] ?? ($this->qidCache[$qid] ?? null);
                        if ($existing !== null) {
                            $targetEntity = $existing;
                        } else {
                            $targetLabelForNew = self::resolveTargetEntityLabel($anno['type'], 'auto', [], $availableLabels);
                        }
                    }
                }

                $shouldLink = ($targetEntity !== null || $targetLabelForNew !== null);

                if ($shouldLink) {
                    if ($targetEntity === null) {
                        $createdId = $this->createEntityNode(
                            $tsx,
                            $targetLabelForNew,
                            $qid,
                            $anno['display_name'],
                            $pendingIntPks
                        );
                        $targetEntity = [
                            'neo_id' => $createdId,
                            'label' => $targetLabelForNew,
                        ];
                        $pendingQids[$qid] = $targetEntity;
                        $entitiesCreated++;
                    }

                    $entityNeoId = (int)$targetEntity['neo_id'];
                    if ($mention !== '' && $this->ensureVariantEdge($tsx, $mention, $entityNeoId, $pendingVariantNodes, $pendingVariantEdges)) {
                        $variantsCreated++;
                    }

                    $dedupKey = $starts . ':' . $stops . ':' . $entityNeoId;
                    if (!isset($seenAnnotations[$dedupKey])) {
                        $seenAnnotations[$dedupKey] = true;
                        $this->createConfirmedAnnotation($tsx, $textNeoId, $entityNeoId, $anno);
                        $annotationsCreated++;
                    }
                } else {
                    $sugDedupKey = $starts . ':' . $stops . ':' . $mention;
                    if (!isset($seenSuggestions[$sugDedupKey])) {
                        $seenSuggestions[$sugDedupKey] = true;
                        $suggestions[] = $this->buildSuggestionPayload($anno, $availableLabels);
                    }
                }
            }

            $this->saveSuggestionsToText($tsx, $textNeoId, $suggestions);
            $tsx->commit();

            // Commit succeeded: merge staged caches into long-lived job caches.
            foreach ($pendingQids as $q => $info) {
                $this->qidCache[$q] = $info;
            }
            foreach ($pendingVariantNodes as $vLabel => $vId) {
                $this->variantNodeCache[$vLabel] = $vId;
            }
            foreach ($pendingVariantEdges as $eId => $map) {
                foreach ($map as $vLabel => $flag) {
                    $this->entityVariantEdges[$eId][$vLabel] = true;
                }
            }
            foreach ($pendingIntPks as $pkKey => $maxVal) {
                $this->intPkCounters[$pkKey] = $maxVal;
            }

            return [
                'status' => 'imported',
                'text_neo_id' => $textNeoId,
                'text_prop_id' => $textPropId,
                'annotations_count' => $annotationsCreated,
                'entities_created_count' => $entitiesCreated,
                'variants_created_count' => $variantsCreated,
                'suggestions_count' => count($suggestions),
            ];
        } catch (\Throwable $e) {
            try {
                $tsx->rollback();
            } catch (\Throwable $ignored) {
            }
            return [
                'status' => 'failed',
                'error' => $e->getMessage(),
                'annotations_count' => 0,
                'entities_created_count' => 0,
                'variants_created_count' => 0,
                'suggestions_count' => 0,
            ];
        }
    }

    /**
     * Resolve integer primary key property name for Text if configured in NODEMODEL.
     */
    private function resolveTextIntPrimaryKey(): ?string {
        $textLabel = defined('TEXNODE') ? TEXNODE : 'Text';
        $model = NODEMODEL[$textLabel] ?? [];
        if (defined('PRIMARIES') && !empty(PRIMARIES[$textLabel])) {
            $pk = PRIMARIES[$textLabel];
            if (isset($model[$pk]) && strtolower((string)($model[$pk][1] ?? '')) === 'int') {
                return $pk;
            }
        }
        return null;
    }

    /**
     * Reserve the next integer primary key for a given label and property inside a transaction.
     */
    private function nextIntPrimaryKey($tsx, string $label, string $prop, array &$pendingIntPks): int {
        $cacheKey = $label . '.' . $prop;
        if (isset($pendingIntPks[$cacheKey])) {
            $pendingIntPks[$cacheKey]++;
            return $pendingIntPks[$cacheKey];
        }
        if (isset($this->intPkCounters[$cacheKey])) {
            $next = $this->intPkCounters[$cacheKey] + 1;
            $pendingIntPks[$cacheKey] = $next;
            return $next;
        }

        $safeLabel = preg_replace('/[^a-zA-Z0-9_]/', '', $label);
        $safeProp = preg_replace('/[^a-zA-Z0-9_]/', '', $prop);
        $res = $tsx->run("MATCH (n:{$safeLabel}) RETURN COALESCE(MAX(n.{$safeProp}), 0) AS max_id");
        $maxVal = ($res->count() > 0) ? (int)$res->first()->get('max_id') : 0;
        $next = $maxVal + 1;
        $pendingIntPks[$cacheKey] = $next;
        return $next;
    }

    /**
     * Create the :Text node with LATTE_SOURCE, language, hash, and creator edge.
     *
     * @return array{0: int, 1: int|null}
     */
    private function createTextNode($tsx, array $parsed, array &$pendingIntPks): array {
        $textLabel = preg_replace('/[^a-zA-Z0-9_]/', '', defined('TEXNODE') ? TEXNODE : 'Text');
        $textProp = preg_replace('/[^a-zA-Z0-9_]/', '', defined('TEXNODETEXT') ? TEXNODETEXT : 'text');
        $model = NODEMODEL[$textLabel] ?? [];

        $setParts = [
            "t.{$textProp} = \$textBody",
            't.uid = apoc.create.uuid()',
            "t.LATTE_SOURCE = 'GPTEL_ingest'",
            't.latte_parsed_at = datetime()',
            't.gptel_source_file = $sourceFile',
            't.gptel_text_hash = $textHash',
            't.gptel_schema_variant = $schemaVariant',
        ];
        $params = [
            'textBody' => $parsed['text'],
            'sourceFile' => $parsed['source_file'],
            'textHash' => $parsed['text_hash'],
            'schemaVariant' => $parsed['schema_variant'],
            'adminNeoId' => $this->adminNeoId,
        ];

        $pkName = $this->resolveTextIntPrimaryKey();
        $propId = null;
        if ($pkName !== null) {
            $safePk = preg_replace('/[^a-zA-Z0-9_]/', '', $pkName);
            $propId = $this->nextIntPrimaryKey($tsx, $textLabel, $safePk, $pendingIntPks);
            $setParts[] = "t.{$safePk} = \$textPropId";
            $params['textPropId'] = $propId;
        }

        // Populate title/publication if present in the configured Text model.
        foreach (['title', 'publication'] as $titleField) {
            if (isset($model[$titleField]) && strtolower((string)($model[$titleField][1] ?? '')) === 'string') {
                $setParts[] = "t.{$titleField} = \$docTitle";
                $params['docTitle'] = $parsed['source_file'];
                break;
            }
        }

        if ($parsed['detected_language'] !== '') {
            $setParts[] = 't.latte_language = $detectedLang';
            $params['detectedLang'] = $parsed['detected_language'];
        }

        $query = "
            CREATE (t:{$textLabel})
            SET " . implode(', ', $setParts) . "
            WITH t
            OPTIONAL MATCH (u:priv_user) WHERE id(u) = \$adminNeoId
            FOREACH (_ IN CASE WHEN u IS NOT NULL THEN [1] ELSE [] END |
                CREATE (u)-[:priv_created]->(t)
            )
            RETURN id(t) AS neo_id
        ";

        $res = $tsx->run($query, $params);
        $neoId = (int)$res->first()->get('neo_id');
        return [$neoId, $propId ?? $neoId];
    }

    /**
     * Link a newly created Text node to an existing Collection.
     */
    private function attachTextToCollection($tsx, int $textNeoId, int $collectionId): void {
        $textLabel = preg_replace('/[^a-zA-Z0-9_]/', '', defined('TEXNODE') ? TEXNODE : 'Text');
        $tsx->run(
            "MATCH (t:{$textLabel}), (c:Collection)
             WHERE id(t) = \$tid AND c.collection_id = \$cid
             MERGE (t)-[r:IN_COLLECTION]->(c)
             ON CREATE SET r.added_at = \$now, r.added_by = \$uid",
            [
                'tid' => $textNeoId,
                'cid' => $collectionId,
                'now' => gmdate('c'),
                'uid' => $this->adminSqlId,
            ]
        );
    }

    /**
     * Create a single Entity node for a newly encountered QID respecting NODEMODEL.
     */
    private function createEntityNode($tsx, string $label, string $qid, string $displayName, array &$pendingIntPks): int {
        $safeLabel = preg_replace('/[^a-zA-Z0-9_]/', '', $label);
        $model = NODEMODEL[$label] ?? [];

        $setParts = [
            'e.uid = apoc.create.uuid()',
            "e.LATTE_SOURCE = 'GPTEL_ingest'",
        ];
        $params = [
            'adminNeoId' => $this->adminNeoId,
        ];

        $hasWikidataProp = false;
        $displayPropSet = false;

        foreach ($model as $propKey => $meta) {
            $safeProp = preg_replace('/[^a-zA-Z0-9_]/', '', $propKey);
            $type = strtolower((string)($meta[1] ?? 'string'));
            $isUnique = !empty($meta[2]);

            if ($type === 'wikidata') {
                $setParts[] = "e.{$safeProp} = \$qidVal";
                $params['qidVal'] = $qid;
                $hasWikidataProp = true;
            } elseif ($type === 'int' && $isUnique) {
                $pkVal = $this->nextIntPrimaryKey($tsx, $label, $safeProp, $pendingIntPks);
                $setParts[] = "e.{$safeProp} = \$pkVal";
                $params['pkVal'] = $pkVal;
            } elseif ($type === 'string' && !$displayPropSet) {
                $setParts[] = "e.{$safeProp} = \$displayName";
                $params['displayName'] = $displayName;
                $displayPropSet = true;
            }
        }

        if (!$hasWikidataProp) {
            $setParts[] = 'e.wikidata_id = $qidVal';
            $params['qidVal'] = $qid;
        }

        $query = "
            CREATE (e:{$safeLabel})
            SET " . implode(', ', $setParts) . "
            WITH e
            OPTIONAL MATCH (u:priv_user) WHERE id(u) = \$adminNeoId
            FOREACH (_ IN CASE WHEN u IS NOT NULL THEN [1] ELSE [] END |
                CREATE (u)-[:priv_created]->(e)
            )
            RETURN id(e) AS neo_id
        ";

        $res = $tsx->run($query, $params);
        return (int)$res->first()->get('neo_id');
    }

    /**
     * Ensure a Variant node for $spelling exists and is linked via same_as to $entityNeoId.
     * Returns true if a new same_as edge was created for this entity.
     */
    private function ensureVariantEdge(
        $tsx,
        string $spelling,
        int $entityNeoId,
        array &$pendingVariantNodes,
        array &$pendingVariantEdges
    ): bool {
        if (isset($this->entityVariantEdges[$entityNeoId][$spelling]) || isset($pendingVariantEdges[$entityNeoId][$spelling])) {
            return false;
        }

        $variantNeoId = $pendingVariantNodes[$spelling] ?? ($this->variantNodeCache[$spelling] ?? null);
        if ($variantNeoId === null) {
            $findRes = $tsx->run(
                'MATCH (v:Variant {variant: $spelling}) RETURN id(v) AS vid LIMIT 1',
                ['spelling' => $spelling]
            );
            if ($findRes->count() > 0) {
                $variantNeoId = (int)$findRes->first()->get('vid');
            } else {
                $createRes = $tsx->run(
                    'CREATE (v:Variant {variant: $spelling, uid: apoc.create.uuid()}) RETURN id(v) AS vid',
                    ['spelling' => $spelling]
                );
                $variantNeoId = (int)$createRes->first()->get('vid');
            }
            $pendingVariantNodes[$spelling] = $variantNeoId;
        }

        $edgeCheck = $tsx->run(
            'MATCH (v:Variant)-[r:same_as]-(e) WHERE id(v) = $vid AND id(e) = $eid RETURN count(r) AS cnt',
            ['vid' => $variantNeoId, 'eid' => $entityNeoId]
        );
        $cnt = ($edgeCheck->count() > 0) ? (int)$edgeCheck->first()->get('cnt') : 0;

        $pendingVariantEdges[$entityNeoId][$spelling] = true;
        if ($cnt === 0) {
            $tsx->run(
                'MATCH (v:Variant), (e) WHERE id(v) = $vid AND id(e) = $eid CREATE (v)-[:same_as]->(e)',
                ['vid' => $variantNeoId, 'eid' => $entityNeoId]
            );
            return true;
        }

        return false;
    }

    /**
     * Create a confirmed :Annotation node connected to Text, Entity, and creator,
     * storing GPT-EL reasoning and candidate list as provenance properties.
     */
    private function createConfirmedAnnotation($tsx, int $textNeoId, int $entityNeoId, array $anno): int {
        $textLabel = preg_replace('/[^a-zA-Z0-9_]/', '', defined('TEXNODE') ? TEXNODE : 'Text');
        $annoLabel = preg_replace('/[^a-zA-Z0-9_]/', '', defined('ANNONODE') ? ANNONODE : 'Annotation');
        $startProp = preg_replace('/[^a-zA-Z0-9_]/', '', defined('ANNOSTART') ? ANNOSTART : 'starts');
        $stopProp = preg_replace('/[^a-zA-Z0-9_]/', '', defined('ANNOSTOP') ? ANNOSTOP : 'stops');

        $candidatesJson = json_encode($anno['candidates'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        $query = "
            MATCH (t:{$textLabel}), (e)
            WHERE id(t) = \$tid AND id(e) = \$eid
            CREATE (a:{$annoLabel} {
                {$startProp}: \$starts,
                {$stopProp}: \$stops,
                uid: apoc.create.uuid(),
                LATTE_SOURCE: 'GPTEL_ingest',
                gptel_chosen_qid: \$chosenQid,
                gptel_canonical_name: \$canonicalName,
                gptel_cluster_id: \$clusterId,
                gptel_reasoning: \$reasoning,
                gptel_reasoning_raw: \$reasoningRaw,
                gptel_candidates: \$candidatesJson
            }),
            (t)-[:contains]->(a),
            (a)-[:references]->(e)
            WITH a
            OPTIONAL MATCH (u:priv_user) WHERE id(u) = \$adminNeoId
            FOREACH (_ IN CASE WHEN u IS NOT NULL THEN [1] ELSE [] END |
                CREATE (u)-[:priv_created]->(a)
            )
            RETURN id(a) AS neo_id
        ";

        $res = $tsx->run($query, [
            'tid' => $textNeoId,
            'eid' => $entityNeoId,
            'starts' => (int)$anno['starts'],
            'stops' => (int)$anno['stops'],
            'chosenQid' => $anno['entity_id'],
            'canonicalName' => $anno['canonical_name'],
            'clusterId' => $anno['cluster_id'],
            'reasoning' => $anno['reasoning'],
            'reasoningRaw' => $anno['reasoning_raw'],
            'candidatesJson' => $candidatesJson,
            'adminNeoId' => $this->adminNeoId,
        ]);

        return (int)$res->first()->get('neo_id');
    }

    /**
     * Build a latte_suggestions item carrying GPT-EL reasoning and candidate details.
     */
    private function buildSuggestionPayload(array $anno, array $availableLabels): array {
        $sugId = 'latte_sug_gptel_' . bin2hex(random_bytes(6));
        $guessedLabel = self::resolveTargetEntityLabel($anno['type'], 'auto', [], $availableLabels);
        $label = $guessedLabel ?? ($anno['type'] !== '' ? $anno['type'] : 'Entity');

        return [
            'id' => $sugId,
            'annotation' => $sugId,
            'start' => (int)$anno['starts'],
            'stop' => (int)$anno['stops'],
            'startPos' => (int)$anno['starts'],
            'endPos' => (int)$anno['stops'],
            'label' => $label,
            'labelTex' => $label,
            'text' => $anno['mention'],
            'created_at' => date('Y-m-d H:i:s'),
            'source' => 'GPTEL_ingest',
            'gptel_type' => $anno['type'],
            'gptel_chosen_qid' => $anno['entity_id'],
            'gptel_canonical_name' => $anno['canonical_name'],
            'gptel_cluster_id' => $anno['cluster_id'],
            'gptel_reasoning' => $anno['reasoning'],
            'gptel_reasoning_raw' => $anno['reasoning_raw'],
            'gptel_candidates' => $anno['candidates'],
        ];
    }

    /**
     * Persist staged suggestion array onto the Text node.
     */
    private function saveSuggestionsToText($tsx, int $textNeoId, array $suggestions): void {
        $textLabel = preg_replace('/[^a-zA-Z0-9_]/', '', defined('TEXNODE') ? TEXNODE : 'Text');
        $json = json_encode($suggestions, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        $tsx->run(
            "MATCH (t:{$textLabel})
             WHERE id(t) = \$tid
             SET t.latte_suggestions = \$json,
                 t.latte_entity_count = \$cnt",
            [
                'tid' => $textNeoId,
                'json' => $json,
                'cnt' => count($suggestions),
            ]
        );
    }
}
