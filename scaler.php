<?php
/**
 * Self-contained scalability testing tool.
 * Searches all texts for a given substring and batch-connects every non-overlapping
 * occurrence as its own unique Annotation node linked to a single target entity.
 */

if (!defined('ROOT_DIR')) {
    include_once(__DIR__ . '/config/config.inc.php');
}
include_once(ROOT_DIR . '/includes/client.inc.php');
include_once(ROOT_DIR . '/includes/user.inc.php');
include_once(ROOT_DIR . '/includes/csrf.inc.php');
include_once(ROOT_DIR . '/includes/getnode.inc.php');
include_once(ROOT_DIR . '/includes/nodes_extend_cud.inc.php');
include_once(ROOT_DIR . '/includes/annotation.inc.php');

$baseUrl = defined('BASE_URL') ? BASE_URL : '';

$user = new User($client);
$userId = $user->checkSession();
if ($userId === false) {
    $loginUrl = $baseUrl . '/user/login.php?redir=' . urlencode($baseUrl . '/scaler.php');
    header("Location: $loginUrl");
    exit();
}

if ($user->hasEditRights($user->myRole) < 1) {
    http_response_code(403);
    die('Insufficient permissions to create annotations.');
}

$tokenManager = new CsrfTokenManager();
$csrfToken = $tokenManager->getToken();

/**
 * Resolve a human-readable label for a Neo4j entity node.
 */
function scalerEntityDisplayLabel(string $label, array $props): string {
    if (defined('PRIMARIES') && !empty(PRIMARIES[$label])) {
        $pk = PRIMARIES[$label];
        if (!empty($props[$pk])) {
            return (string)$props[$pk];
        }
    }
    foreach (['name', 'title', 'label', 'uid'] as $fallbackKey) {
        if (!empty($props[$fallbackKey])) {
            return (string)$props[$fallbackKey];
        }
    }
    return $label;
}

/**
 * Return configured entity node labels, excluding system node types.
 */
function scalerAllowedEntityTypes(): array {
    if (!defined('NODES') || !is_array(NODES)) {
        return [];
    }
    $excluded = [
        defined('TEXNODE') ? TEXNODE : 'Text',
        defined('ANNONODE') ? ANNONODE : 'Annotation',
        'Variant',
    ];
    return array_values(array_diff(array_keys(NODES), $excluded));
}

/**
 * Find all multibyte character offset occurrences of $needle in $haystack.
 * Returns total matches, available (non-overlapping) matches, and overlap count.
 */
function scalerFindOccurrences(
    string $haystack,
    string $needle,
    bool $matchCase,
    bool $wholeWord,
    array $occupiedRanges
): array {
    $chars = mb_str_split($haystack, 1, 'UTF-8');
    $totalChars = count($chars);
    $searchChars = mb_str_split($needle, 1, 'UTF-8');
    $searchLen = count($searchChars);
    if ($searchLen === 0 || $totalChars < $searchLen) {
        return ['total' => 0, 'available' => [], 'overlaps' => 0];
    }
    $searchLower = mb_strtolower($needle, 'UTF-8');

    $total = 0;
    $overlaps = 0;
    $available = [];

    for ($i = 0; $i <= $totalChars - $searchLen; $i++) {
        $sliceStr = implode('', array_slice($chars, $i, $searchLen));
        $matched = $matchCase
            ? ($sliceStr === $needle)
            : (mb_strtolower($sliceStr, 'UTF-8') === $searchLower);

        if (!$matched) {
            continue;
        }

        $startPos = $i;
        $endPos = $i + $searchLen - 1;

        if ($wholeWord) {
            if ($startPos > 0 && !preg_match('/[\s\p{P}]/u', $chars[$startPos - 1])) {
                continue;
            }
            if ($endPos < $totalChars - 1 && !preg_match('/[\s\p{P}]/u', $chars[$endPos + 1])) {
                continue;
            }
        }

        $total++;

        $isOverlapping = false;
        foreach ($occupiedRanges as $range) {
            if ($startPos <= $range['e'] && $endPos >= $range['s']) {
                $isOverlapping = true;
                break;
            }
        }

        if ($isOverlapping) {
            $overlaps++;
        } else {
            $snippetStart = max(0, $startPos - 25);
            $snippetEnd = min($totalChars - 1, $endPos + 25);
            $available[] = [
                'start' => $startPos,
                'stop' => $endPos,
                'matched_text' => $sliceStr,
                'before' => implode('', array_slice($chars, $snippetStart, $startPos - $snippetStart)),
                'after' => implode('', array_slice($chars, $endPos + 1, $snippetEnd - $endPos)),
            ];
        }
    }

    return [
        'total' => $total,
        'available' => $available,
        'overlaps' => $overlaps,
    ];
}

// Self-contained AJAX endpoint for live entity search.
if (isset($_GET['ajax']) && $_GET['ajax'] === 'search_entities') {
    header('Content-Type: application/json; charset=utf-8');
    $term = trim((string)($_GET['term'] ?? ''));
    $entityLabels = scalerAllowedEntityTypes();
    if ($term === '' || empty($entityLabels)) {
        echo json_encode(['entities' => []]);
        exit();
    }

    try {
        $isNumeric = ctype_digit($term);
        $query = 'MATCH (e)
                  WHERE any(lbl IN labels(e) WHERE lbl IN $allowedLabels)
                    AND (
                        ($isNumeric AND id(e) = $exactId)
                        OR any(k IN keys(e) WHERE toLower(toString(e[k])) CONTAINS toLower($term))
                    )
                  RETURN id(e) AS neoid, labels(e)[0] AS label, properties(e) AS props
                  ORDER BY id(e) ASC
                  LIMIT 30';
        $res = $client->run($query, [
            'allowedLabels' => $entityLabels,
            'isNumeric' => $isNumeric,
            'exactId' => $isNumeric ? (int)$term : -1,
            'term' => $term,
        ]);

        $entities = [];
        foreach ($res as $rec) {
            $neoid = (int)$rec->get('neoid');
            $label = (string)$rec->get('label');
            $rawProps = $rec->get('props');
            $props = is_array($rawProps) ? $rawProps : (method_exists($rawProps, 'toArray') ? $rawProps->toArray() : []);
            $entities[] = [
                'neoid' => $neoid,
                'label' => $label,
                'display' => scalerEntityDisplayLabel($label, $props),
                'uid' => (string)($props['uid'] ?? ''),
            ];
        }

        echo json_encode(['entities' => $entities]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// Self-contained AJAX endpoint to check whether a Wikidata Q-ID already exists in Neo4j.
if (isset($_GET['ajax']) && $_GET['ajax'] === 'check_qid') {
    header('Content-Type: application/json; charset=utf-8');
    $qid = strtoupper(trim((string)($_GET['qid'] ?? '')));
    if (!preg_match('/^Q[0-9]+$/', $qid)) {
        echo json_encode(['valid' => false, 'exists' => false]);
        exit();
    }
    try {
        $nodeHelper = new CUDNode($client);
        $matches = $nodeHelper->fetchWikidataFromAnyPossibleEt($qid);
        if (!empty($matches)) {
            $eid = (int)$matches[0];
            $etRes = $client->run(
                'MATCH (e) WHERE id(e) = $eid RETURN id(e) AS neoid, labels(e)[0] AS label, properties(e) AS props LIMIT 1',
                ['eid' => $eid]
            );
            if ($etRes->count() > 0) {
                $rec = $etRes->first();
                $lbl = (string)$rec->get('label');
                $rawProps = $rec->get('props');
                $props = is_array($rawProps) ? $rawProps : (method_exists($rawProps, 'toArray') ? $rawProps->toArray() : []);
                echo json_encode([
                    'valid' => true,
                    'exists' => true,
                    'entity' => [
                        'neoid' => (int)$rec->get('neoid'),
                        'label' => $lbl,
                        'display' => scalerEntityDisplayLabel($lbl, $props),
                        'uid' => (string)($props['uid'] ?? ''),
                    ],
                ]);
                exit();
            }
        }
        echo json_encode(['valid' => true, 'exists' => false]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// Self-contained AJAX endpoint to create a new entity node when a Q-ID does not yet exist.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === 'create_entity') {
    header('Content-Type: application/json; charset=utf-8');
    $submittedToken = $_POST['token'] ?? '';
    if (!$tokenManager->checkToken($submittedToken)) {
        http_response_code(403);
        echo json_encode(['error' => 'Invalid or expired CSRF token. Please reload the page.']);
        exit();
    }

    $nodelabel = trim((string)($_POST['nodetype'] ?? ''));
    $qid = strtoupper(trim((string)($_POST['wikidata_qid'] ?? '')));
    $rawProps = $_POST['properties'] ?? [];
    if (!is_array($rawProps)) {
        $rawProps = [];
    }

    $allowedNodes = scalerAllowedEntityTypes();
    $nodeModels = defined('NODEMODEL') && is_array(NODEMODEL) ? NODEMODEL : [];
    if ($nodelabel === '' || !in_array($nodelabel, $allowedNodes, true) || !isset($nodeModels[$nodelabel])) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid entity type selected.']);
        exit();
    }

    if ($qid === '' || !preg_match('/^Q[0-9]+$/', $qid)) {
        http_response_code(400);
        echo json_encode(['error' => 'Valid Wikidata Q-ID is required (e.g. Q42).']);
        exit();
    }

    $node = new CUDNode($client);
    try {
        // Double-check whether an entity with this Q-ID already exists.
        $existingMatches = $node->fetchWikidataFromAnyPossibleEt($qid);
        if (!empty($existingMatches)) {
            $existingId = (int)$existingMatches[0];
            $etRes = $client->run(
                'MATCH (e) WHERE id(e) = $eid RETURN id(e) AS neoid, labels(e)[0] AS label, properties(e) AS props LIMIT 1',
                ['eid' => $existingId]
            );
            $rec = $etRes->first();
            $lbl = (string)$rec->get('label');
            $rawP = $rec->get('props');
            $pArr = is_array($rawP) ? $rawP : (method_exists($rawP, 'toArray') ? $rawP->toArray() : []);
            echo json_encode([
                'success' => true,
                'reused' => true,
                'entity' => [
                    'neoid' => (int)$rec->get('neoid'),
                    'label' => $lbl,
                    'display' => scalerEntityDisplayLabel($lbl, $pArr),
                    'uid' => (string)($pArr['uid'] ?? ''),
                ],
            ]);
            exit();
        }

        $model = $nodeModels[$nodelabel];
        $properties = [];
        $hasSchemaWikidataProp = false;
        foreach ($model as $propKey => $propMeta) {
            $pType = strtolower($propMeta[1] ?? '');
            $val = isset($rawProps[$propKey]) ? trim((string)$rawProps[$propKey]) : '';
            if ($pType === 'wikidata') {
                $hasSchemaWikidataProp = true;
                if ($val === '') {
                    $val = $qid;
                }
                if (!preg_match('/^Q[0-9]+$/', strtoupper($val))) {
                    http_response_code(400);
                    echo json_encode(['error' => 'Invalid Wikidata ID format. Must start with Q followed by digits.']);
                    exit();
                }
                $properties[$propKey] = strtoupper($val);
            } elseif ($val !== '') {
                $properties[$propKey] = $val;
            }
        }

        $node->startTransaction();
        $foundKey = array_search(true, array_column($model, 2), true);
        if ($foundKey !== false) {
            $keys = array_keys($model);
            $primaryKeyName = $keys[$foundKey];
            $primaryKeyType = strtolower($model[$primaryKeyName][1] ?? '');
            if ($primaryKeyType === 'int') {
                if (empty($properties[$primaryKeyName])) {
                    $properties[$primaryKeyName] = $node->generateUniqueKey($nodelabel, $primaryKeyName);
                } else {
                    $node->checkKeyUniqueness($nodelabel, $primaryKeyName, $properties[$primaryKeyName]);
                }
            } elseif (isset($properties[$primaryKeyName]) && $properties[$primaryKeyName] !== '') {
                $node->checkKeyUniqueness($nodelabel, $primaryKeyName, $properties[$primaryKeyName]);
            }
        }

        $createdEntityId = $node->createNewNode($nodelabel, $properties, true);
        if (!$hasSchemaWikidataProp) {
            $node->gettsx()->run(
                'MATCH (e) WHERE id(e) = $eid SET e.wikidata_id = $qid',
                ['eid' => (int)$createdEntityId, 'qid' => $qid]
            );
        }
        $node->connectNodes((int)$user->neoId, (int)$createdEntityId, 'priv_created');
        $node->commitTransaction();

        $etRes = $client->run(
            'MATCH (e) WHERE id(e) = $eid RETURN id(e) AS neoid, labels(e)[0] AS label, properties(e) AS props LIMIT 1',
            ['eid' => (int)$createdEntityId]
        );
        $rec = $etRes->first();
        $lbl = (string)$rec->get('label');
        $rawP = $rec->get('props');
        $pArr = is_array($rawP) ? $rawP : (method_exists($rawP, 'toArray') ? $rawP->toArray() : []);

        echo json_encode([
            'success' => true,
            'reused' => false,
            'entity' => [
                'neoid' => (int)$rec->get('neoid'),
                'label' => $lbl,
                'display' => scalerEntityDisplayLabel($lbl, $pArr),
                'uid' => (string)($pArr['uid'] ?? ''),
            ],
        ]);
    } catch (\Throwable $e) {
        if ($node->gettsx()) {
            $node->rollbackTransaction();
        }
        http_response_code(400);
        echo json_encode(['error' => 'Failed to create entity: ' . $e->getMessage()]);
    }
    exit();
}

$textProp = defined('TEXNODETEXT') ? TEXNODETEXT : 'text';
$textLabel = defined('TEXNODE') ? TEXNODE : 'Text';
$startProp = defined('ANNOSTART') ? ANNOSTART : 'starts';
$stopProp = defined('ANNOSTOP') ? ANNOSTOP : 'stops';

$searchQuery = trim((string)($_REQUEST['q'] ?? ''));
$matchCase = isset($_REQUEST['match_case']) ? ((string)$_REQUEST['match_case'] === '1') : false;
$wholeWord = isset($_REQUEST['whole_word']) ? ((string)$_REQUEST['whole_word'] === '1') : false;
$targetEntityId = isset($_REQUEST['entity_id']) ? (int)$_REQUEST['entity_id'] : 0;
$action = (string)($_POST['action'] ?? '');

$errorMsg = '';
$linkReport = null;
$searchResults = null;
$searchDurationMs = null;
$selectedEntityInfo = null;

// Load selected entity details if provided.
if ($targetEntityId > 0) {
    try {
        $etRes = $client->run(
            'MATCH (e) WHERE id(e) = $eid RETURN id(e) AS neoid, labels(e)[0] AS label, properties(e) AS props LIMIT 1',
            ['eid' => $targetEntityId]
        );
        if ($etRes->count() > 0) {
            $rec = $etRes->first();
            $lbl = (string)$rec->get('label');
            $rawProps = $rec->get('props');
            $props = is_array($rawProps) ? $rawProps : (method_exists($rawProps, 'toArray') ? $rawProps->toArray() : []);
            $selectedEntityInfo = [
                'neoid' => (int)$rec->get('neoid'),
                'label' => $lbl,
                'display' => scalerEntityDisplayLabel($lbl, $props),
                'uid' => (string)($props['uid'] ?? ''),
            ];
        }
    } catch (\Throwable $e) {
        $errorMsg = 'Failed to load target entity: ' . $e->getMessage();
    }
}

// Handle batch linking POST request.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'connect_all') {
    $submittedToken = $_POST['token'] ?? '';
    if (!$tokenManager->checkToken($submittedToken)) {
        $errorMsg = 'Invalid or expired CSRF token. Please reload the page and try again.';
    } elseif ($searchQuery === '') {
        $errorMsg = 'Substring cannot be empty.';
    } elseif ($targetEntityId <= 0 || $selectedEntityInfo === null) {
        $errorMsg = 'Please select a valid target entity before connecting mentions.';
    } else {
        // Refresh CSRF token for subsequent operations on the same page.
        $csrfToken = $tokenManager->getToken();
        $tStart = microtime(true);

        try {
            $textsRes = $client->run(
                'MATCH (t:`' . $textLabel . '`)
                 OPTIONAL MATCH (t)-[:contains]->(a)
                 WHERE a:Annotation OR a:Annotation_rejected
                 RETURN id(t) AS texid,
                        t.uid AS uid,
                        t.title AS title,
                        t.`' . $textProp . '` AS textContent,
                        collect({s: a.`' . $startProp . '`, e: a.`' . $stopProp . '`}) AS occupied
                 ORDER BY id(t) ASC'
            );

            $node = new CUDNode($client);
            $userNeoId = (int)$user->neoId;
            $createdTotal = 0;
            $skippedOverlaps = 0;
            $autoRemovedTotal = 0;
            $textsModified = 0;
            $perTextSummary = [];

            foreach ($textsRes as $rec) {
                $texId = (int)$rec->get('texid');
                $textContent = (string)($rec->get('textContent') ?? '');
                if ($textContent === '') {
                    continue;
                }

                $occupiedRaw = $rec->get('occupied');
                $occupiedList = [];
                if ($occupiedRaw !== null) {
                    $iter = is_array($occupiedRaw) ? $occupiedRaw : $occupiedRaw->toArray();
                    foreach ($iter as $rng) {
                        $rngArr = is_array($rng) ? $rng : (method_exists($rng, 'toArray') ? $rng->toArray() : []);
                        if (isset($rngArr['s'], $rngArr['e']) && $rngArr['s'] !== null && $rngArr['e'] !== null) {
                            $occupiedList[] = ['s' => (int)$rngArr['s'], 'e' => (int)$rngArr['e']];
                        }
                    }
                }

                $found = scalerFindOccurrences($textContent, $searchQuery, $matchCase, $wholeWord, $occupiedList);
                $skippedOverlaps += $found['overlaps'];

                if (empty($found['available'])) {
                    continue;
                }

                // Commit one transaction per text so large batches scale cleanly.
                $node->startTransaction();
                $createdSpans = [];
                $exactSpanSet = [];
                try {
                    $annotation = new Annotation(false, $node->gettsx());
                    $createdHere = 0;

                    foreach ($found['available'] as $cand) {
                        $cStart = (int)$cand['start'];
                        $cStop = (int)$cand['stop'];
                        $annoData = [
                            $startProp => $cStart,
                            $stopProp => $cStop,
                        ];
                        $createAnnotation = $node->createNewNode(ANNONODE, $annoData, true);
                        $node->connectNodes($userNeoId, $createAnnotation, 'priv_created');
                        $node->connectNodes($createAnnotation, $targetEntityId, 'references');
                        $node->connectNodes($texId, $createAnnotation, 'contains');
                        $createdSpans[] = ['start' => $cStart, 'stop' => $cStop];
                        $exactSpanSet[$cStart . ':' . $cStop] = true;
                        $createdHere++;
                    }

                    $node->commitTransaction();
                    $createdTotal += $createdHere;
                    $textsModified++;

                    // Remove exact-matching LATTE automatic suggestions (JSON property and legacy Annotation_auto nodes).
                    $autoRemovedHere = 0;
                    try {
                        $sugRes = $client->run(
                            'MATCH (t:`' . $textLabel . '`) WHERE id(t) = $texid RETURN t.latte_suggestions AS suggestions LIMIT 1',
                            ['texid' => $texId]
                        );
                        if ($sugRes->count() > 0) {
                            $rawSug = $sugRes->first()->get('suggestions');
                            $suggestions = is_string($rawSug) ? json_decode($rawSug, true) : (is_array($rawSug) ? $rawSug : []);
                            if (is_array($suggestions) && !empty($suggestions)) {
                                $remaining = [];
                                $removedFromJson = 0;
                                foreach ($suggestions as $s) {
                                    $sStart = (int)($s['start'] ?? ($s['startPos'] ?? -1));
                                    $sStop = (int)($s['stop'] ?? ($s['endPos'] ?? -1));
                                    if (isset($exactSpanSet[$sStart . ':' . $sStop])) {
                                        $removedFromJson++;
                                    } else {
                                        $remaining[] = $s;
                                    }
                                }
                                if ($removedFromJson > 0) {
                                    $client->run(
                                        'MATCH (t:`' . $textLabel . '`) WHERE id(t) = $texid SET t.latte_suggestions = $json',
                                        ['texid' => $texId, 'json' => json_encode(array_values($remaining), JSON_UNESCAPED_UNICODE)]
                                    );
                                    $autoRemovedHere += $removedFromJson;
                                }
                            }
                        }
                    } catch (\Throwable $ignored) {}

                    try {
                        $delAutoRes = $client->run(
                            'UNWIND $spans AS sp
                             MATCH (t:`' . $textLabel . '`)-[:contains]->(aa:Annotation_auto)
                             WHERE id(t) = $texid AND aa.`' . $startProp . '` = sp.start AND aa.`' . $stopProp . '` = sp.stop
                             WITH aa
                             DETACH DELETE aa
                             RETURN count(aa) AS removed',
                            ['texid' => $texId, 'spans' => $createdSpans]
                        );
                        if ($delAutoRes->count() > 0) {
                            $autoRemovedHere += (int)$delAutoRes->first()->get('removed');
                        }
                    } catch (\Throwable $ignored) {}

                    $autoRemovedTotal += $autoRemovedHere;
                    $perTextSummary[] = [
                        'texid' => $texId,
                        'title' => (string)($rec->get('title') ?? ('Text #' . $texId)),
                        'created' => $createdHere,
                        'overlaps' => $found['overlaps'],
                        'auto_removed' => $autoRemovedHere,
                    ];
                } catch (\Throwable $txErr) {
                    if ($node->gettsx()) {
                        $node->rollbackTransaction();
                    }
                    throw $txErr;
                }
            }

            if ($createdTotal > 0) {
                try {
                    $node->startTransaction();
                    $node->createVariantRelation($searchQuery, $targetEntityId);
                    $node->commitTransaction();
                } catch (\Throwable $ignored) {
                    if ($node->gettsx()) {
                        $node->rollbackTransaction();
                    }
                }
            }

            $elapsedMs = round((microtime(true) - $tStart) * 1000, 2);
            $linkReport = [
                'created_total' => $createdTotal,
                'skipped_overlaps' => $skippedOverlaps,
                'auto_removed_total' => $autoRemovedTotal,
                'texts_modified' => $textsModified,
                'elapsed_ms' => $elapsedMs,
                'per_text' => $perTextSummary,
            ];
        } catch (\Throwable $e) {
            $errorMsg = 'Batch linking failed: ' . $e->getMessage();
        }
    }
}

// Run substring search across all texts whenever a query is present.
if ($searchQuery !== '' && $errorMsg === '') {
    $tSearchStart = microtime(true);
    try {
        $textsRes = $client->run(
            'MATCH (t:`' . $textLabel . '`)
             OPTIONAL MATCH (t)-[:contains]->(a)
             WHERE a:Annotation OR a:Annotation_rejected
             RETURN id(t) AS texid,
                    t.uid AS uid,
                    t.title AS title,
                    t.`' . $textProp . '` AS textContent,
                    collect({s: a.`' . $startProp . '`, e: a.`' . $stopProp . '`}) AS occupied
             ORDER BY id(t) ASC'
        );

        $totalTextsScanned = 0;
        $totalMatches = 0;
        $totalAvailable = 0;
        $totalOverlaps = 0;
        $matchingTexts = [];

        foreach ($textsRes as $rec) {
            $totalTextsScanned++;
            $texId = (int)$rec->get('texid');
            $textContent = (string)($rec->get('textContent') ?? '');
            if ($textContent === '') {
                continue;
            }

            $occupiedRaw = $rec->get('occupied');
            $occupiedList = [];
            if ($occupiedRaw !== null) {
                $iter = is_array($occupiedRaw) ? $occupiedRaw : $occupiedRaw->toArray();
                foreach ($iter as $rng) {
                    $rngArr = is_array($rng) ? $rng : (method_exists($rng, 'toArray') ? $rng->toArray() : []);
                    if (isset($rngArr['s'], $rngArr['e']) && $rngArr['s'] !== null && $rngArr['e'] !== null) {
                        $occupiedList[] = ['s' => (int)$rngArr['s'], 'e' => (int)$rngArr['e']];
                    }
                }
            }

            $found = scalerFindOccurrences($textContent, $searchQuery, $matchCase, $wholeWord, $occupiedList);
            if ($found['total'] > 0) {
                $totalMatches += $found['total'];
                $totalAvailable += count($found['available']);
                $totalOverlaps += $found['overlaps'];
                $matchingTexts[] = [
                    'texid' => $texId,
                    'uid' => (string)($rec->get('uid') ?? ''),
                    'title' => (string)($rec->get('title') ?? ('Text #' . $texId)),
                    'total' => $found['total'],
                    'available' => $found['available'],
                    'overlaps' => $found['overlaps'],
                ];
            }
        }

        $searchDurationMs = round((microtime(true) - $tSearchStart) * 1000, 2);
        $searchResults = [
            'texts_scanned' => $totalTextsScanned,
            'matching_texts' => $matchingTexts,
            'total_matches' => $totalMatches,
            'total_available' => $totalAvailable,
            'total_overlaps' => $totalOverlaps,
        ];
    } catch (\Throwable $e) {
        $errorMsg = 'Search failed: ' . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scalability tester - <?php echo htmlspecialchars(PROJECTNAME, ENT_QUOTES, 'UTF-8'); ?></title>
    <?php if (class_exists('ConfigModelManager')) { echo ConfigModelManager::renderSiteIconLink($baseUrl); } ?>
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/CSS/stylePublic.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
</head>
<body class="bg-slate-100 text-slate-800 antialiased min-h-screen">
<div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4 border-b border-slate-200 pb-4">
        <div>
            <div class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-amber-100 text-amber-800 border border-amber-200 mb-1.5">
                Temporary scalability test page
            </div>
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">Substring scan &amp; batch entity linker</h1>
            <p class="text-xs text-slate-500 mt-1">
                Search all texts for a substring and connect every unannotated occurrence as its own unique <code>Annotation</code> node to a single entity.
            </p>
        </div>
        <a href="<?php echo htmlspecialchars($baseUrl ?: '/', ENT_QUOTES, 'UTF-8'); ?>"
           class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-50">
            <i class="fas fa-arrow-left"></i>
            <span>Back to app</span>
        </a>
    </div>

    <?php if ($errorMsg !== ''): ?>
        <div class="p-4 rounded-xl border border-rose-200 bg-rose-50 text-rose-800 text-xs font-medium flex items-center gap-2">
            <i class="fas fa-exclamation-circle"></i>
            <span><?php echo htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
    <?php endif; ?>

    <?php if ($linkReport !== null): ?>
        <div class="p-4 rounded-xl border border-emerald-200 bg-emerald-50 text-emerald-900 text-xs space-y-2">
            <div class="font-bold flex items-center gap-2 text-sm">
                <i class="fas fa-check-circle text-emerald-600"></i>
                <span>Batch linking complete in <?php echo htmlspecialchars((string)$linkReport['elapsed_ms'], ENT_QUOTES, 'UTF-8'); ?> ms</span>
            </div>
            <p>
                Created <strong><?php echo (int)$linkReport['created_total']; ?></strong> unique annotations across
                <strong><?php echo (int)$linkReport['texts_modified']; ?></strong> texts
                (skipped <strong><?php echo (int)$linkReport['skipped_overlaps']; ?></strong> overlapping occurrences,
                removed <strong><?php echo (int)$linkReport['auto_removed_total']; ?></strong> exact-matching LATTE suggestions).
                <?php if ($linkReport['created_total'] > 0): ?>
                    Average: <strong><?php echo round($linkReport['elapsed_ms'] / $linkReport['created_total'], 2); ?> ms</strong> per annotation.
                <?php endif; ?>
            </p>
        </div>
    <?php endif; ?>

    <!-- Search form -->
    <form method="get" action="scaler.php" class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 space-y-4">
        <div class="grid grid-cols-1 sm:grid-cols-4 gap-4 items-end">
            <div class="sm:col-span-3">
                <label class="block text-xs font-semibold text-slate-700 mb-1" for="q">Substring to search across all texts</label>
                <input type="text" id="q" name="q" value="<?php echo htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8'); ?>"
                       placeholder="e.g. Erasmus" required
                       class="w-full px-3 py-2 text-xs rounded-lg border border-slate-300 focus:outline-hidden focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
            </div>
            <div>
                <button type="submit"
                        class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 text-xs font-semibold rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 transition-colors">
                    <i class="fas fa-search"></i>
                    <span>Scan all texts</span>
                </button>
            </div>
        </div>
        <div class="flex flex-wrap gap-5 text-xs text-slate-700">
            <label class="inline-flex items-center gap-2">
                <input type="checkbox" name="match_case" value="1" <?php echo $matchCase ? 'checked' : ''; ?>
                       class="rounded text-indigo-600 focus:ring-indigo-500 h-4 w-4 border-slate-300">
                <span>Match case</span>
            </label>
            <label class="inline-flex items-center gap-2">
                <input type="checkbox" name="whole_word" value="1" <?php echo $wholeWord ? 'checked' : ''; ?>
                       class="rounded text-indigo-600 focus:ring-indigo-500 h-4 w-4 border-slate-300">
                <span>Whole word only</span>
            </label>
        </div>
    </form>

    <?php if ($searchResults !== null): ?>
        <!-- Search metrics & batch connect panel -->
        <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 space-y-4">
            <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 text-center">
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200/80">
                    <div class="text-[11px] text-slate-500">Texts scanned</div>
                    <div class="text-lg font-bold text-slate-900"><?php echo (int)$searchResults['texts_scanned']; ?></div>
                </div>
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200/80">
                    <div class="text-[11px] text-slate-500">Total matches</div>
                    <div class="text-lg font-bold text-slate-900"><?php echo (int)$searchResults['total_matches']; ?></div>
                </div>
                <div class="p-3 rounded-xl bg-indigo-50 border border-indigo-200/80">
                    <div class="text-[11px] text-indigo-700">Available to link</div>
                    <div class="text-lg font-bold text-indigo-700"><?php echo (int)$searchResults['total_available']; ?></div>
                </div>
                <div class="p-3 rounded-xl bg-amber-50 border border-amber-200/80">
                    <div class="text-[11px] text-amber-700">Already annotated</div>
                    <div class="text-lg font-bold text-amber-700"><?php echo (int)$searchResults['total_overlaps']; ?></div>
                </div>
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200/80">
                    <div class="text-[11px] text-slate-500">Scan time</div>
                    <div class="text-lg font-bold text-slate-900"><?php echo htmlspecialchars((string)$searchDurationMs, ENT_QUOTES, 'UTF-8'); ?> ms</div>
                </div>
            </div>

            <?php if ($searchResults['total_available'] > 0): ?>
                <form method="post" action="scaler.php" class="pt-4 border-t border-slate-200 space-y-3">
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="connect_all">
                    <input type="hidden" name="q" value="<?php echo htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="match_case" value="<?php echo $matchCase ? '1' : '0'; ?>">
                    <input type="hidden" name="whole_word" value="<?php echo $wholeWord ? '1' : '0'; ?>">
                    <input type="hidden" id="entity_id" name="entity_id" value="<?php echo $targetEntityId > 0 ? (int)$targetEntityId : ''; ?>">

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
                        <div class="sm:col-span-2 relative">
                            <label class="block text-xs font-semibold text-slate-700 mb-1" for="entitySearchInput">
                                Target entity (search by name, QID, UID, or Neo4j ID)
                            </label>
                            <input type="text"
                                   id="entitySearchInput"
                                   autocomplete="off"
                                   value="<?php echo $selectedEntityInfo ? htmlspecialchars($selectedEntityInfo['display'] . ' (' . $selectedEntityInfo['label'] . ' #' . $selectedEntityInfo['neoid'] . ')', ENT_QUOTES, 'UTF-8') : ''; ?>"
                                   placeholder="Type to search entities..."
                                   class="w-full px-3 py-2 text-xs rounded-lg border border-slate-300 focus:outline-hidden focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
                            <div id="entityDropdown" class="hidden absolute left-0 right-0 mt-1 max-h-60 overflow-y-auto bg-white border border-slate-200 rounded-xl shadow-lg z-20 divide-y divide-slate-100"></div>
                        </div>
                        <div>
                            <button type="submit"
                                    id="connectAllBtn"
                                    <?php echo $selectedEntityInfo ? '' : 'disabled'; ?>
                                    class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 text-xs font-semibold rounded-lg bg-emerald-600 text-white hover:bg-emerald-700 disabled:opacity-40 disabled:cursor-not-allowed transition-colors">
                                <i class="fas fa-link"></i>
                                <span>Connect all (<?php echo (int)$searchResults['total_available']; ?>)</span>
                            </button>
                        </div>
                    </div>
                    <p id="selectedEntityHint" class="text-[11px] text-slate-500">
                        <?php if ($selectedEntityInfo): ?>
                            Selected: <strong><?php echo htmlspecialchars($selectedEntityInfo['display'], ENT_QUOTES, 'UTF-8'); ?></strong>
                            (<?php echo htmlspecialchars($selectedEntityInfo['label'], ENT_QUOTES, 'UTF-8'); ?>, Neo4j ID #<?php echo (int)$selectedEntityInfo['neoid']; ?>)
                        <?php else: ?>
                            Select an entity from the dropdown to enable batch linking, or create a new entity for a Q-ID.
                        <?php endif; ?>
                    </p>

                    <div class="pt-2">
                        <button type="button" id="toggleCreateEntityBtn"
                                class="inline-flex items-center gap-1.5 text-xs font-semibold text-indigo-600 hover:text-indigo-800">
                            <i class="fas fa-plus-circle"></i>
                            <span>Create new entity for a Wikidata Q-ID</span>
                        </button>
                    </div>

                    <!-- Inline entity creator panel -->
                    <div id="createEntityPanel" class="hidden p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
                        <div class="flex items-center justify-between">
                            <h3 class="text-xs font-bold text-slate-800">Create new entity</h3>
                            <button type="button" id="closeCreateEntityBtn" class="text-xs text-slate-500 hover:text-slate-700">Close</button>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-semibold text-slate-700 mb-1" for="newEntityQid">Wikidata Q-ID</label>
                                <div class="flex gap-2">
                                    <input type="text" id="newEntityQid" placeholder="e.g. Q42"
                                           class="w-full px-3 py-1.5 text-xs font-mono rounded-lg border border-slate-300 bg-white focus:outline-hidden focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
                                    <button type="button" id="checkQidBtn"
                                            class="px-3 py-1.5 text-xs font-semibold rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-100 shrink-0">
                                        Check
                                    </button>
                                </div>
                                <div id="qidCheckStatus" class="hidden mt-1 text-[11px]"></div>
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-slate-700 mb-1" for="newEntityType">Entity type</label>
                                <select id="newEntityType"
                                        class="w-full px-3 py-1.5 text-xs rounded-lg border border-slate-300 bg-white focus:outline-hidden focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
                                    <?php foreach (scalerAllowedEntityTypes() as $nType): ?>
                                        <option value="<?php echo htmlspecialchars($nType, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($nType, ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div id="newEntityFields" class="grid grid-cols-1 sm:grid-cols-2 gap-3"></div>

                        <div id="createEntityStatus" class="hidden text-xs font-medium"></div>

                        <div class="flex justify-end">
                            <button type="button" id="submitCreateEntityBtn"
                                    class="inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs font-semibold rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50">
                                <i class="fas fa-plus"></i>
                                <span>Create &amp; select entity</span>
                            </button>
                        </div>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <!-- Matching texts table -->
        <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
            <div class="px-5 py-3 border-b border-slate-200 flex items-center justify-between">
                <h2 class="text-sm font-bold text-slate-900">
                    Matching texts (<?php echo count($searchResults['matching_texts']); ?>)
                </h2>
            </div>
            <?php if (empty($searchResults['matching_texts'])): ?>
                <div class="p-6 text-center text-xs text-slate-500">No occurrences found for this substring.</div>
            <?php else: ?>
                <div class="divide-y divide-slate-100">
                    <?php foreach ($searchResults['matching_texts'] as $row): ?>
                        <div class="p-4 space-y-2">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <a href="<?php echo htmlspecialchars($baseUrl . '/text/' . $row['texid'], ENT_QUOTES, 'UTF-8'); ?>"
                                   target="_blank"
                                   class="text-xs font-bold text-indigo-700 hover:underline">
                                    #<?php echo (int)$row['texid']; ?> — <?php echo htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8'); ?>
                                </a>
                                <div class="flex items-center gap-2 text-[11px]">
                                    <span class="px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 font-semibold">
                                        <?php echo count($row['available']); ?> available
                                    </span>
                                    <?php if ($row['overlaps'] > 0): ?>
                                        <span class="px-2 py-0.5 rounded-full bg-amber-50 text-amber-700 font-semibold">
                                            <?php echo (int)$row['overlaps']; ?> overlapping
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if (!empty($row['available'])): ?>
                                <div class="space-y-1 pl-3 border-l-2 border-slate-200">
                                    <?php foreach (array_slice($row['available'], 0, 5) as $occ): ?>
                                        <div class="text-[11px] text-slate-600 font-mono">
                                            <span class="text-slate-400">[<?php echo (int)$occ['start']; ?>..<?php echo (int)$occ['stop']; ?>]</span>
                                            …<?php echo htmlspecialchars($occ['before'], ENT_QUOTES, 'UTF-8'); ?><mark class="bg-indigo-100 text-indigo-900 px-0.5 rounded"><?php echo htmlspecialchars($occ['matched_text'], ENT_QUOTES, 'UTF-8'); ?></mark><?php echo htmlspecialchars($occ['after'], ENT_QUOTES, 'UTF-8'); ?>…
                                        </div>
                                    <?php endforeach; ?>
                                    <?php if (count($row['available']) > 5): ?>
                                        <div class="text-[11px] text-slate-400 italic">
                                            +<?php echo count($row['available']) - 5; ?> more occurrences in this text
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<script>
    (function initEntitySearch() {
        const input = document.getElementById('entitySearchInput');
        const hiddenId = document.getElementById('entity_id');
        const dropdown = document.getElementById('entityDropdown');
        const connectBtn = document.getElementById('connectAllBtn');
        const hintEl = document.getElementById('selectedEntityHint');
        if (!input || !hiddenId || !dropdown || !connectBtn) return;

        let debounceTimer = null;

        function clearSelection() {
            hiddenId.value = '';
            connectBtn.disabled = true;
            hintEl.textContent = 'Select an entity from the dropdown to enable batch linking.';
        }

        function selectEntity(ent) {
            hiddenId.value = String(ent.neoid);
            input.value = `${ent.display} (${ent.label} #${ent.neoid})`;
            connectBtn.disabled = false;
            hintEl.textContent = `Selected: ${ent.display} (${ent.label}, Neo4j ID #${ent.neoid})`;
            dropdown.classList.add('hidden');
        }

        function renderResults(entities, term) {
            dropdown.innerHTML = '';
            if (!entities.length) {
                const empty = document.createElement('div');
                empty.className = 'px-3 py-2 text-xs text-slate-500';
                empty.textContent = 'No matching entities found.';
                dropdown.appendChild(empty);

                if (/^Q[0-9]+$/i.test(term)) {
                    const createOpt = document.createElement('button');
                    createOpt.type = 'button';
                    createOpt.className = 'w-full text-left px-3 py-2 text-xs font-semibold text-indigo-700 bg-indigo-50/70 hover:bg-indigo-100 flex items-center gap-2';
                    createOpt.textContent = `+ Create new entity for ${term.toUpperCase()}`;
                    createOpt.addEventListener('click', () => {
                        dropdown.classList.add('hidden');
                        if (typeof window.openScalerEntityCreator === 'function') {
                            window.openScalerEntityCreator(term.toUpperCase());
                        }
                    });
                    dropdown.appendChild(createOpt);
                }

                dropdown.classList.remove('hidden');
                return;
            }

            entities.forEach((ent) => {
                const item = document.createElement('button');
                item.type = 'button';
                item.className = 'w-full text-left px-3 py-2 text-xs hover:bg-indigo-50 flex items-center justify-between gap-2';

                const left = document.createElement('span');
                left.className = 'font-medium text-slate-800 truncate';
                left.textContent = ent.display;

                const right = document.createElement('span');
                right.className = 'text-[11px] text-slate-500 shrink-0';
                right.textContent = `${ent.label} #${ent.neoid}`;

                item.appendChild(left);
                item.appendChild(right);
                item.addEventListener('click', () => selectEntity(ent));
                dropdown.appendChild(item);
            });

            dropdown.classList.remove('hidden');
        }

        input.addEventListener('input', () => {
            clearSelection();
            const term = input.value.trim();
            clearTimeout(debounceTimer);
            if (term.length < 1) {
                dropdown.classList.add('hidden');
                return;
            }
            debounceTimer = setTimeout(async () => {
                try {
                    const resp = await fetch(`scaler.php?ajax=search_entities&term=${encodeURIComponent(term)}`);
                    const data = await resp.json();
                    if (resp.ok && Array.isArray(data.entities)) {
                        renderResults(data.entities, term);
                    }
                } catch (err) {
                    dropdown.classList.add('hidden');
                }
            }, 200);
        });

        document.addEventListener('click', (e) => {
            if (!dropdown.contains(e.target) && e.target !== input) {
                dropdown.classList.add('hidden');
            }
        });

        window.scalerSelectEntity = selectEntity;
    })();

    (function initEntityCreator() {
        const NODE_MODEL = <?php echo json_encode(defined('NODEMODEL') ? NODEMODEL : [], JSON_UNESCAPED_UNICODE); ?>;
        const DEFAULT_SEARCH_TEXT = <?php echo json_encode($searchQuery, JSON_UNESCAPED_UNICODE); ?>;
        const CSRF_TOKEN = <?php echo json_encode($csrfToken); ?>;

        const toggleBtn = document.getElementById('toggleCreateEntityBtn');
        const closeBtn = document.getElementById('closeCreateEntityBtn');
        const panel = document.getElementById('createEntityPanel');
        const qidInput = document.getElementById('newEntityQid');
        const checkQidBtn = document.getElementById('checkQidBtn');
        const qidStatus = document.getElementById('qidCheckStatus');
        const typeSelect = document.getElementById('newEntityType');
        const fieldsBox = document.getElementById('newEntityFields');
        const submitBtn = document.getElementById('submitCreateEntityBtn');
        const createStatus = document.getElementById('createEntityStatus');

        if (!panel || !qidInput || !typeSelect || !fieldsBox || !submitBtn) return;

        function renderSchemaFields() {
            const selectedType = typeSelect.value;
            const schema = NODE_MODEL[selectedType] || {};
            const qidVal = qidInput.value.trim().toUpperCase();
            fieldsBox.innerHTML = '';

            let filledFirstString = false;
            Object.entries(schema).forEach(([propKey, meta]) => {
                const displayName = Array.isArray(meta) && meta[0] ? meta[0] : propKey;
                const propType = Array.isArray(meta) && meta[1] ? String(meta[1]).toLowerCase() : 'string';
                const isPrimary = Array.isArray(meta) ? Boolean(meta[2]) : false;

                const wrapper = document.createElement('div');
                const label = document.createElement('label');
                label.className = 'block text-[11px] font-semibold text-slate-700 mb-1';
                label.textContent = displayName + (isPrimary ? ' (primary)' : '');

                const input = document.createElement('input');
                input.type = 'text';
                input.name = `prop_${propKey}`;
                input.dataset.propKey = propKey;
                input.dataset.propType = propType;
                input.className = 'w-full px-3 py-1.5 text-xs rounded-lg border border-slate-300 bg-white focus:outline-hidden focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500';

                if (propType === 'wikidata') {
                    input.value = qidVal;
                    input.placeholder = 'Q...';
                } else if (propType === 'int' && isPrimary) {
                    input.placeholder = 'Auto-generated if left blank';
                } else if (!filledFirstString && (propType === 'string' || propType === 'text')) {
                    input.value = DEFAULT_SEARCH_TEXT;
                    filledFirstString = true;
                }

                wrapper.appendChild(label);
                wrapper.appendChild(input);
                fieldsBox.appendChild(wrapper);
            });
        }

        async function checkQidAvailability() {
            const qid = qidInput.value.trim().toUpperCase();
            qidInput.value = qid;
            qidStatus.classList.add('hidden');
            qidStatus.innerHTML = '';

            if (!/^Q[0-9]+$/.test(qid)) {
                qidStatus.className = 'mt-1 text-[11px] text-rose-700';
                qidStatus.textContent = 'Enter a valid Q-ID (e.g. Q42).';
                return;
            }

            try {
                const resp = await fetch(`scaler.php?ajax=check_qid&qid=${encodeURIComponent(qid)}`);
                const data = await resp.json();
                if (!resp.ok || !data.valid) {
                    qidStatus.className = 'mt-1 text-[11px] text-rose-700';
                    qidStatus.textContent = data.error || 'Could not validate Q-ID.';
                    return;
                }
                if (data.exists && data.entity) {
                    qidStatus.className = 'mt-1 text-[11px] text-amber-700 flex items-center gap-2 flex-wrap';
                    const msg = document.createElement('span');
                    msg.textContent = `Already exists: ${data.entity.display} (${data.entity.label} #${data.entity.neoid}).`;
                    const useBtn = document.createElement('button');
                    useBtn.type = 'button';
                    useBtn.className = 'underline font-semibold text-indigo-700';
                    useBtn.textContent = 'Use existing';
                    useBtn.addEventListener('click', () => {
                        if (typeof window.scalerSelectEntity === 'function') {
                            window.scalerSelectEntity(data.entity);
                        }
                        panel.classList.add('hidden');
                    });
                    qidStatus.appendChild(msg);
                    qidStatus.appendChild(useBtn);
                } else {
                    qidStatus.className = 'mt-1 text-[11px] text-emerald-700';
                    qidStatus.textContent = `${qid} is not in the database yet — ready to create.`;
                }
            } catch (err) {
                qidStatus.className = 'mt-1 text-[11px] text-rose-700';
                qidStatus.textContent = 'Error checking Q-ID.';
            }
        }

        window.openScalerEntityCreator = function (prefillQid = '') {
            panel.classList.remove('hidden');
            if (prefillQid) {
                qidInput.value = prefillQid.toUpperCase();
                checkQidAvailability();
            }
            renderSchemaFields();
        };

        if (toggleBtn) {
            toggleBtn.addEventListener('click', () => {
                const isHidden = panel.classList.contains('hidden');
                if (isHidden) {
                    window.openScalerEntityCreator(qidInput.value.trim());
                } else {
                    panel.classList.add('hidden');
                }
            });
        }
        if (closeBtn) {
            closeBtn.addEventListener('click', () => panel.classList.add('hidden'));
        }
        typeSelect.addEventListener('change', renderSchemaFields);
        if (checkQidBtn) {
            checkQidBtn.addEventListener('click', checkQidAvailability);
        }
        qidInput.addEventListener('input', () => {
            const qid = qidInput.value.trim().toUpperCase();
            fieldsBox.querySelectorAll('input[data-prop-type="wikidata"]').forEach((el) => {
                el.value = qid;
            });
        });

        submitBtn.addEventListener('click', async () => {
            const qid = qidInput.value.trim().toUpperCase();
            createStatus.classList.add('hidden');

            if (!/^Q[0-9]+$/.test(qid)) {
                createStatus.className = 'text-xs font-medium text-rose-700';
                createStatus.textContent = 'Please enter a valid Wikidata Q-ID (e.g. Q42).';
                return;
            }

            submitBtn.disabled = true;
            const origHtml = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i><span>Creating...</span>';

            const formData = new FormData();
            formData.append('ajax', 'create_entity');
            formData.append('token', CSRF_TOKEN);
            formData.append('nodetype', typeSelect.value);
            formData.append('wikidata_qid', qid);

            fieldsBox.querySelectorAll('input[data-prop-key]').forEach((el) => {
                formData.append(`properties[${el.dataset.propKey}]`, el.value.trim());
            });

            try {
                const resp = await fetch('scaler.php', { method: 'POST', body: formData });
                const data = await resp.json();
                if (resp.ok && data.success && data.entity) {
                    if (typeof window.scalerSelectEntity === 'function') {
                        window.scalerSelectEntity(data.entity);
                    }
                    panel.classList.add('hidden');
                } else {
                    createStatus.className = 'text-xs font-medium text-rose-700';
                    createStatus.textContent = data.error || 'Failed to create entity.';
                }
            } catch (err) {
                createStatus.className = 'text-xs font-medium text-rose-700';
                createStatus.textContent = 'Server error while creating entity.';
            } finally {
                submitBtn.disabled = false;
                submitBtn.innerHTML = origHtml;
            }
        });

        renderSchemaFields();
    })();
</script>
</body>
</html>
