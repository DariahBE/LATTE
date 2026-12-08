<?php
/**
 * Relink a confirmed annotation to another Wikidata QID entity (or demote it back to a suggestion)
 * without mutating the original shared entity node.
 */

header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', 0);
error_reporting(E_ALL);

if (!defined('ROOT_DIR')) {
    include_once(dirname(__DIR__) . '/config/config.inc.php');
}
include_once(ROOT_DIR . '/includes/client.inc.php');
include_once(ROOT_DIR . '/includes/user.inc.php');
include_once(ROOT_DIR . '/includes/csrf.inc.php');
include_once(ROOT_DIR . '/includes/getnode.inc.php');
include_once(ROOT_DIR . '/includes/nodes_extend_cud.inc.php');
include_once(ROOT_DIR . '/includes/gptel_importer.inc.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit();
}

$user = new User($client);
$userId = $user->checkSession();
if ($userId === false) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Authentication required.']);
    exit();
}

$tokenManager = new CsrfTokenManager();
$submittedToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!$tokenManager->checkToken($submittedToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid or expired session token.']);
    exit();
}

$annoNeoId = isset($_POST['annotation_neoid']) ? (int)$_POST['annotation_neoid'] : 0;
$action = trim((string)($_POST['action'] ?? 'switch_qid'));

if ($annoNeoId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid annotation ID.']);
    exit();
}

$cud = new CUDNode($client);
if (!$cud->determineRightsSet(2, $annoNeoId)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Insufficient permissions to modify this annotation.']);
    exit();
}

$textLabel = preg_replace('/[^a-zA-Z0-9_]/', '', defined('TEXNODE') ? TEXNODE : 'Text');
$textProp = preg_replace('/[^a-zA-Z0-9_]/', '', defined('TEXNODETEXT') ? TEXNODETEXT : 'text');
$annoLabel = preg_replace('/[^a-zA-Z0-9_]/', '', defined('ANNONODE') ? ANNONODE : 'Annotation');
$startProp = preg_replace('/[^a-zA-Z0-9_]/', '', defined('ANNOSTART') ? ANNOSTART : 'starts');
$stopProp = preg_replace('/[^a-zA-Z0-9_]/', '', defined('ANNOSTOP') ? ANNOSTOP : 'stops');

$fetchQuery = "
    MATCH (t:{$textLabel})-[:contains]->(a:{$annoLabel})-[:references]->(e)
    WHERE id(a) = \$aid
    RETURN id(t) AS tid, t.{$textProp} AS full_text, t.latte_suggestions AS suggestions,
           a, id(e) AS old_eid, labels(e)[0] AS old_elabel
    LIMIT 1
";
$fetchRes = $client->run($fetchQuery, ['aid' => $annoNeoId]);
if ($fetchRes->count() === 0) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Annotation or connected text/entity not found.']);
    exit();
}

$row = $fetchRes->first();
$textNeoId = (int)$row->get('tid');
$fullText = (string)($row->get('full_text') ?? '');
$rawSuggestions = $row->get('suggestions');
$annoNode = $row->get('a');
$annoProps = $annoNode['properties']->toArray();
$oldEntityId = (int)$row->get('old_eid');
$oldEntityLabel = (string)$row->get('old_elabel');

$starts = (int)($annoProps[$startProp] ?? 0);
$stops = (int)($annoProps[$stopProp] ?? 0);
$surfaceText = ($fullText !== '' && $stops >= $starts)
    ? mb_substr($fullText, $starts, $stops - $starts + 1, 'UTF-8')
    : '';

$tsx = $client->beginTransaction();

try {
    if ($action === 'demote_to_suggestion') {
        $suggestions = is_string($rawSuggestions) ? json_decode($rawSuggestions, true) : (is_array($rawSuggestions) ? $rawSuggestions : []);
        if (!is_array($suggestions)) {
            $suggestions = [];
        }

        $sugId = 'latte_sug_gptel_' . bin2hex(random_bytes(6));
        $decodedCands = [];
        if (!empty($annoProps['gptel_candidates']) && is_string($annoProps['gptel_candidates'])) {
            $tmp = json_decode($annoProps['gptel_candidates'], true);
            if (is_array($tmp)) {
                $decodedCands = $tmp;
            }
        }

        $newSug = [
            'id' => $sugId,
            'annotation' => $sugId,
            'start' => $starts,
            'stop' => $stops,
            'startPos' => $starts,
            'endPos' => $stops,
            'label' => $oldEntityLabel ?: 'Entity',
            'labelTex' => $oldEntityLabel ?: 'Entity',
            'text' => $surfaceText,
            'created_at' => date('Y-m-d H:i:s'),
            'source' => (string)($annoProps['LATTE_SOURCE'] ?? 'GPTEL_ingest'),
            'gptel_chosen_qid' => (string)($annoProps['gptel_chosen_qid'] ?? 'NIL'),
            'gptel_canonical_name' => (string)($annoProps['gptel_canonical_name'] ?? ''),
            'gptel_cluster_id' => isset($annoProps['gptel_cluster_id']) ? (int)$annoProps['gptel_cluster_id'] : null,
            'gptel_reasoning' => (string)($annoProps['gptel_reasoning'] ?? ''),
            'gptel_reasoning_raw' => (string)($annoProps['gptel_reasoning_raw'] ?? ''),
            'gptel_candidates' => $decodedCands,
        ];

        $suggestions[] = $newSug;
        $tsx->run(
            "MATCH (t:{$textLabel}) WHERE id(t) = \$tid SET t.latte_suggestions = \$json, t.latte_entity_count = \$cnt",
            [
                'tid' => $textNeoId,
                'json' => json_encode($suggestions, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'cnt' => count($suggestions),
            ]
        );
        $tsx->run("MATCH (a:{$annoLabel}) WHERE id(a) = \$aid DETACH DELETE a", ['aid' => $annoNeoId]);

        $tsx->commit();
        echo json_encode([
            'success' => true,
            'action' => 'demote_to_suggestion',
            'removed_annotation_uuid' => (string)($annoProps['uid'] ?? ''),
            'suggestion' => $newSug,
        ]);
        exit();
    }

    // Default action: switch_qid (re-point [:references] without mutating the old entity).
    $targetQid = strtoupper(trim((string)($_POST['target_qid'] ?? '')));
    if (!preg_match('/^Q\d+$/', $targetQid)) {
        throw new \InvalidArgumentException('A valid Wikidata QID (e.g. Q1048) is required.');
    }
    $targetDisplayLabel = trim((string)($_POST['target_label'] ?? ''));
    $propagateCluster = !empty($_POST['propagate_cluster']) && filter_var($_POST['propagate_cluster'], FILTER_VALIDATE_BOOLEAN);

    // Find existing entity carrying $targetQid across schema wikidata fields and fallback wikidata_id.
    $nodeHelper = new Node($client);
    $matchingIds = $nodeHelper->fetchWikidataFromAnyPossibleEt($targetQid);
    $targetEntityId = !empty($matchingIds) ? (int)$matchingIds[0] : null;
    $targetEntityType = $oldEntityLabel;

    if ($targetEntityId !== null) {
        $lblRes = $tsx->run('MATCH (e) WHERE id(e) = $eid RETURN labels(e)[0] AS lbl LIMIT 1', ['eid' => $targetEntityId]);
        if ($lblRes->count() > 0 && $lblRes->first()->get('lbl')) {
            $targetEntityType = (string)$lblRes->first()->get('lbl');
        }
    } else {
        $available = GptElImporter::getAvailableEntityLabels();
        if (!in_array($targetEntityType, $available, true)) {
            $targetEntityType = $available[0] ?? 'Person';
        }
        $safeType = preg_replace('/[^a-zA-Z0-9_]/', '', $targetEntityType);
        $model = NODEMODEL[$targetEntityType] ?? [];
        $setParts = ['e.uid = apoc.create.uuid()', "e.LATTE_SOURCE = 'GPTEL_ingest'"];
        $params = ['adminNeoId' => (int)$user->neoId];
        $hasWdProp = false;
        $nameSet = false;

        foreach ($model as $propKey => $meta) {
            $safeProp = preg_replace('/[^a-zA-Z0-9_]/', '', $propKey);
            $dtype = strtolower((string)($meta[1] ?? 'string'));
            $isUnique = !empty($meta[2]);
            if ($dtype === 'wikidata') {
                $setParts[] = "e.{$safeProp} = \$qidVal";
                $params['qidVal'] = $targetQid;
                $hasWdProp = true;
            } elseif ($dtype === 'int' && $isUnique) {
                $maxRes = $tsx->run("MATCH (n:{$safeType}) RETURN COALESCE(MAX(n.{$safeProp}), 0) AS m");
                $nextPk = ($maxRes->count() > 0 ? (int)$maxRes->first()->get('m') : 0) + 1;
                $setParts[] = "e.{$safeProp} = \$pkVal";
                $params['pkVal'] = $nextPk;
            } elseif ($dtype === 'string' && !$nameSet) {
                $setParts[] = "e.{$safeProp} = \$dispName";
                $params['dispName'] = $targetDisplayLabel !== '' ? $targetDisplayLabel : ($surfaceText !== '' ? $surfaceText : $targetQid);
                $nameSet = true;
            }
        }
        if (!$hasWdProp) {
            $setParts[] = 'e.wikidata_id = $qidVal';
            $params['qidVal'] = $targetQid;
        }

        $createEtRes = $tsx->run(
            "CREATE (e:{$safeType})
             SET " . implode(', ', $setParts) . "
             WITH e
             OPTIONAL MATCH (u:priv_user) WHERE id(u) = \$adminNeoId
             FOREACH (_ IN CASE WHEN u IS NOT NULL THEN [1] ELSE [] END | CREATE (u)-[:priv_created]->(e))
             RETURN id(e) AS eid",
            $params
        );
        $targetEntityId = (int)$createEtRes->first()->get('eid');
    }

    // Collect annotations to relink: primary annotation + optional same-cluster annotations in this text.
    $annotationsToRelink = [[
        'aid' => $annoNeoId,
        'uuid' => (string)($annoProps['uid'] ?? ''),
        'starts' => $starts,
        'stops' => $stops,
        'surface' => $surfaceText,
    ]];

    if ($propagateCluster && isset($annoProps['gptel_cluster_id'])) {
        $clusterId = (int)$annoProps['gptel_cluster_id'];
        $clusterRes = $tsx->run(
            "MATCH (t:{$textLabel})-[:contains]->(a:{$annoLabel})
             WHERE id(t) = \$tid AND id(a) <> \$aid AND a.gptel_cluster_id = \$cid
             RETURN id(a) AS aid, a.uid AS uid, a.{$startProp} AS s, a.{$stopProp} AS e",
            ['tid' => $textNeoId, 'aid' => $annoNeoId, 'cid' => $clusterId]
        );
        foreach ($clusterRes as $cRow) {
            $cs = (int)$cRow->get('s');
            $ce = (int)$cRow->get('e');
            $cSurface = ($fullText !== '' && $ce >= $cs)
                ? mb_substr($fullText, $cs, $ce - $cs + 1, 'UTF-8')
                : '';
            $annotationsToRelink[] = [
                'aid' => (int)$cRow->get('aid'),
                'uuid' => (string)($cRow->get('uid') ?? ''),
                'starts' => $cs,
                'stops' => $ce,
                'surface' => $cSurface,
            ];
        }
    }

    foreach ($annotationsToRelink as $item) {
        // Attach surface spelling as Variant to target entity.
        if (trim($item['surface']) !== '') {
            $surf = trim($item['surface']);
            $vRes = $tsx->run('MATCH (v:Variant {variant: $s}) RETURN id(v) AS vid LIMIT 1', ['s' => $surf]);
            if ($vRes->count() > 0) {
                $vid = (int)$vRes->first()->get('vid');
            } else {
                $vCreate = $tsx->run('CREATE (v:Variant {variant: $s, uid: apoc.create.uuid()}) RETURN id(v) AS vid', ['s' => $surf]);
                $vid = (int)$vCreate->first()->get('vid');
            }
            $edgeCntRes = $tsx->run(
                'MATCH (v:Variant)-[r:same_as]-(e) WHERE id(v) = $vid AND id(e) = $eid RETURN count(r) AS cnt',
                ['vid' => $vid, 'eid' => $targetEntityId]
            );
            if ((int)$edgeCntRes->first()->get('cnt') === 0) {
                $tsx->run(
                    'MATCH (v:Variant), (e) WHERE id(v) = $vid AND id(e) = $eid CREATE (v)-[:same_as]->(e)',
                    ['vid' => $vid, 'eid' => $targetEntityId]
                );
            }
        }

        // Rewire [:references] on this annotation without touching the old entity node.
        $tsx->run(
            "MATCH (a:{$annoLabel})-[r:references]->()
             WHERE id(a) = \$aid
             DELETE r",
            ['aid' => $item['aid']]
        );
        $tsx->run(
            "MATCH (a:{$annoLabel}), (e)
             WHERE id(a) = \$aid AND id(e) = \$eid
             CREATE (a)-[:references]->(e)
             SET a.gptel_chosen_qid = \$qid",
            [
                'aid' => $item['aid'],
                'eid' => $targetEntityId,
                'qid' => $targetQid,
            ]
        );
    }

    $tsx->commit();
    echo json_encode([
        'success' => true,
        'action' => 'switch_qid',
        'target_qid' => $targetQid,
        'target_entity_neoid' => $targetEntityId,
        'target_entity_type' => $targetEntityType,
        'updated_annotations' => $annotationsToRelink,
    ]);
    exit();
} catch (\Throwable $e) {
    try {
        $tsx->rollback();
    } catch (\Throwable $ignored) {
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    exit();
}
