<?php

  header('Content-Type: application/json; charset=utf-8');
  include_once(dirname(__DIR__) . '/config/config.inc.php');
  include_once(ROOT_DIR . '/includes/getnode.inc.php');
  include_once(ROOT_DIR . '/includes/user.inc.php');
  $node = new Node($client);

  $user = new User($client);

  $user_id = $user->checkSession();

  // Support batch 1-hop expansion via POST JSON { values: [...] } or form POST values[].
  $batchIds = null;
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawBody = file_get_contents('php://input');
    $decoded = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
    if (is_array($decoded) && isset($decoded['values']) && is_array($decoded['values'])) {
      $batchIds = $decoded['values'];
    } elseif (isset($_POST['values']) && is_array($_POST['values'])) {
      $batchIds = $_POST['values'];
    } else {
      $batchIds = [];
    }
  }

  if ($batchIds !== null) {
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $batchIds), function($id) {
      return $id >= 0;
    })));
    if (empty($cleanIds)) {
      echo json_encode(['nodes' => [], 'edges' => []]);
      exit();
    }
    $data = $node->getNeighboursBatch($cleanIds);
  } else {
    $value = isset($_GET['value']) ? $_GET['value'] : '';    // DO NOT typecast, can be alphanumerical!
    //to identify a node use:
    if(isset($_GET['property'])){
      $keyname = $_GET['property'];
      //$value = 0;
      $subresult = $node->matchSingleNode(false, $keyname, $value);
      $value = isset($subresult['data'][0][0]) ? $subresult['data'][0][0]->get('ID') : 0;
    }
    //code required to extend beyond the EGO node in the network
    $data = $node->getNeighbours((int)$value);
  }
  $edges = array(); 
  $nodes = array(); 
  function addAsNode($nodeCypherMap){
    $nodeId = (int)$nodeCypherMap['id'];
    // the 'label' key in the output array is used by the vis.js tool to display in the node. 
    // if the config file has a setting to override the node's label by a value rather than the type
    // it should be done here. 
    // HOWEVER, the color of the node depends on the node type, so both values should be present in the output.
    //var_dump($nodeCypherMap); 
    //$labels = 'Text'; 
    //CATCH cases where labels are missing!
    if(count($nodeCypherMap['labels']) === 0) {
      return Null;  
    }
    $labels = $nodeCypherMap['labels'][0];
    //var_dump($labels); 
    $excludeNodesOfType = array('priv_user');

    if(!in_array($labels, $excludeNodesOfType)){
      $valueForLabel = $labels; 
      if($labels === 'Annotation_auto'){
        $nodeKeyName = 'Annotation_auto';
        $valueForLabel = 'Unlinked Entity'; 
        $props = $nodeCypherMap['properties'];
        //var_dump($props); 
        $propSettings = array('uid'=>['uid'], ANNOSTOP=>['stops'], ANNOSTART=>['starts']); 
      }else{
        $found_key = array_search(true, array_column(NODEMODEL[$labels], 3), true);
        //array_search can return 0, but that's the index; don't use falsy statements!!
        if ($found_key !== false){
          $nodeKeyName  = array_keys(NODEMODEL[$labels])[$found_key];
          $valueForLabel = $nodeCypherMap['properties'][$nodeKeyName];
        }
        //get all node properties that have a translation in the config file and 
        //add them here in the graph on the nodelevel.
        $props = $nodeCypherMap['properties'];
        $propSettings = NODEMODEL[$labels]; 
      }
      $showProperty= [];
      foreach($props as $key => $value){
        //var_dump($key, $propSettings[$key][0]);
        if (array_key_exists($key, $propSettings)){
          $showProperty[$propSettings[$key][0]][] = $value;
        }
      }
      //var_dump($valueForLabel);
      return ['id'=>$nodeId, 'label'=>strval($valueForLabel), 'nodetype'=>$labels, 'properties'=>$showProperty];
    }

  }

  foreach($data as $key => $row){
    $leftNode = $row['n'];
    $edge = $row['r']; 
    $rightNode = $row['t'];
    if($rightNode !== null){
      $r = addAsNode($rightNode);
      if(boolval($r)){
        $nodes[$r['id']] = $r;
      }
    }
    if($leftNode !== null){
      $l = addAsNode($leftNode);
      if(boolval($l)){
        $nodes[$l['id']] = $l;
      }
    }
    if($edge === null){
      continue;
    }
    //if there's a filter on the nodes, then don't return edges which connected to nodes that are missing from the graph.
    $startEdge = $edge['startNodeId'];
    $stopEdge = $edge['endNodeId'];
    $edgeKey = $startEdge . '_' . $stopEdge;
    if(isset($nodes[$startEdge], $nodes[$stopEdge]) && !isset($edges[$edgeKey])){
      $edges[$edgeKey] = ['from'=>$startEdge, 'to'=>$stopEdge];
    }
  }

echo json_encode(array(
    'nodes' => array_values($nodes), 
    'edges' => array_values($edges)
  )
); 
?>