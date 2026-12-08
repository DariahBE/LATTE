<?php

session_start(); 
header('Content-Type: application/json; charset=utf-8');
if (!defined('ROOT_DIR')) {
  include_once(dirname(__DIR__).'/config/config.inc.php');
}
include_once(ROOT_DIR."/includes/client.inc.php");
include_once(ROOT_DIR.'/includes/getnode.inc.php');
include_once(ROOT_DIR.'/includes/nodes_extend_cud.inc.php');
include_once(ROOT_DIR.'/includes/user.inc.php');
include_once(ROOT_DIR.'/includes/csrf.inc.php');

$postdata = $_POST;
$token = $postdata['csrf_token'] ?? ''; 
$tokenManager = new CsrfTokenManager(); 
$node = new CUDNode($client);
if(!($tokenManager->checkToken($token))){
    header("HTTP/1.0 403 Forbidden");
    die(json_encode(array('status' => 'error', 'message' => 'Invalid session token'))); 
}
//1 check if extra parameters are present in the psotdata request. 
//otherwise kill it!
if(!array_key_exists('app_logic_db_label', $postdata)){
    die(); 
}
if(!array_key_exists('app_logic_db_neoid', $postdata)){
    die(); 
}
//else: if both app_logic_db_* elements exist: read and use them. 
$neo_id_constraint = (int)$postdata['app_logic_db_neoid']; 
// Force capitalization of node names (e.g. Text); and force lowercasing of node properties)
$neo_label_constraint = ucfirst(preg_replace('/\s+/', '', (string)$postdata['app_logic_db_label'])); 

// Check authentication and edit permissions for this node:
$user = new User($client);
if ($user->checkSession() === false) {
    header("HTTP/1.0 401 Unauthorized");
    die(json_encode(array('status' => 'error', 'message' => 'Not authenticated')));
}
$rights = $node->determineRightsSet($user, $neo_id_constraint);
if (empty($rights['edit'])) {
    header("HTTP/1.0 403 Forbidden");
    die(json_encode(array('status' => 'error', 'message' => 'Insufficient permissions to update this node')));
}

//2 get NODESMODEL to know which key value pairs shoulc be retained and which are tampered with. 
//check if app_logic_db_label is a defined label in the nodemodel. The definitions are needed to validate the POST request. 
if(!(array_key_exists($neo_label_constraint, NODEMODEL))){
    die();
}
$modelslice = NODEMODEL[$neo_label_constraint];

// Guard against modifying an existing entity's Wikidata QID when annotations already reference it,
// or assigning a QID that already exists on another entity node.
if (!in_array($neo_label_constraint, [TEXNODE, ANNONODE, 'Variant', 'See_Also'], true)) {
    $annoLabelSafe = preg_replace('/[^a-zA-Z0-9_]/', '', (string)ANNONODE);
    $stateRes = $client->run(
        "MATCH (n) WHERE id(n) = \$eid
         OPTIONAL MATCH (n)<-[:references]-(a:{$annoLabelSafe})
         RETURN n, count(a) AS anno_cnt LIMIT 1",
        ['eid' => $neo_id_constraint]
    );
    if ($stateRes->count() > 0) {
        $stateRow = $stateRes->first();
        $curProps = $stateRow->get('n')['properties']->toArray();
        $annoCnt = (int)$stateRow->get('anno_cnt');

        foreach ($modelslice as $propKey => $propMeta) {
            if (strtolower((string)($propMeta[1] ?? '')) !== 'wikidata') {
                continue;
            }
            $oldQid = strtoupper(trim((string)($curProps[$propKey] ?? '')));
            $newQid = array_key_exists($propKey, $postdata) ? strtoupper(trim((string)$postdata[$propKey])) : $oldQid;

            if ($newQid !== '' && !preg_match('/^Q\d+$/', $newQid)) {
                http_response_code(400);
                die(json_encode(['success' => false, 'status' => 'error', 'message' => 'Invalid Wikidata ID format. Must match Q followed by digits (e.g. Q1048).']));
            }
            if ($annoCnt > 0 && $oldQid !== '' && $newQid !== $oldQid) {
                http_response_code(409);
                die(json_encode([
                    'success' => false,
                    'status' => 'error',
                    'message' => "Cannot change Wikidata QID on an entity referenced by {$annoCnt} annotation(s). Relink individual annotations in the text viewer instead."
                ]));
            }
            if ($newQid !== '' && $newQid !== $oldQid) {
                $existingQidHits = $node->fetchWikidataFromAnyPossibleEt($newQid);
                $otherHits = array_filter($existingQidHits, function ($hitId) use ($neo_id_constraint) {
                    return (int)$hitId !== $neo_id_constraint;
                });
                if (!empty($otherHits)) {
                    http_response_code(409);
                    die(json_encode([
                        'success' => false,
                        'status' => 'error',
                        'message' => "Wikidata QID {$newQid} is already assigned to another entity. Use Merge entities instead."
                    ]));
                }
            }
            if (array_key_exists($propKey, $postdata)) {
                $postdata[$propKey] = $newQid;
            }
        }
    }
} 

$node->startTransaction(); 

//token accepted: 
//3 iterate over POSTDATA and compare to NODESMODEL

$datadir = array(); 
$retain = array_intersect_key($postdata, $modelslice);
//4 do a query constraint: Updata node with ID == <read from post> and label == <read from post>
// we can have datafields which are empty: this means you want to UNSET the values for those fields
// (i.e. the property gets removed from the NODE together with the stored value!)
// non-empty fields should be updated (i.e. the property gets assigned a new value)
// ===> https://neo4j.com/docs/cypher-manual/current/clauses/remove/ 
$all_bools = array_filter($modelslice, function($key): bool{
    return $key[1] === 'bool'; 
}); 
// if the array_key_exists in $all_bools but not in $retain, then it means the property has to be unset!
$filteredKeys = array_filter(array_keys($all_bools), function($key) use ($retain) {
    return !in_array($key, $retain); // Return true if key is not in $retain
});
//everything in $filteredKeys has to be unset (remove) from the given node!
foreach ($retain as $key => $value) {
    $type = $modelslice[$key][1]; 
    if($type === 'int'){
        if($retain[$key]==''){
            $filteredKeys[] = $key;
            unset($retain[$key]); 
        }else{
            $retain[$key] = (int)$retain[$key]; 
        }
    } else if ($type === 'bool'){
        $retain[$key] = (bool)$retain[$key]; 
    } else if ($type === 'float'){
        $retain[$key] = floatval($retain[$key]); 
    }
}
//casting of $retain data should be done there!
try {
    $node->updateNode((int)$neo_id_constraint, $retain, $filteredKeys); 
    $node->commitTransaction();
} catch (\Throwable $th) {
    //throw $th;
    $node->rollbackTransaction(); 
}



//5 kill the token: 
$tokenManager->revokeToken(); 
?>