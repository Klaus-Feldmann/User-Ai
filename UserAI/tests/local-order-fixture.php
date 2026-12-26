<?php
// Local disposable MediaWiki test fixture only, do not run on a live wiki.
if ( !defined( "MEDIAWIKI" ) || !getenv( "UAI_DISPOSABLE_FIXTURE" ) ) { throw new RuntimeException( "Disposable test fixture only" ); }
$u=\MediaWiki\User\User::newFromName('Admin');
$c=new \MediaWiki\Context\DerivativeContext(\MediaWiki\Context\RequestContext::getMain());
$c->setUser($u);
$c->setRequest(new \MediaWiki\Request\DerivativeRequest($c->getRequest(),[],true));
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);echo "PASS $msg\n";}
$e=new \AEWI\UserAI\OrderEngine($c);
$reviews=\AEWI\UserAI\ConnectionGate::reviews();
$r=$e->invoke('order-status',(object)[]);
check($r['state']==='report' && $r['results'][0]['status']==='confirmed','create confirmed and persistent');
check($e->invoke('order-run',(object)['orderId'=>$r['orderId']])['next']===1,'repeat cannot write again');
$reviews->decide($reviews->find(basename($r['approvalUrl'])),'approved','');
check($e->invoke('order-status',(object)['orderId'=>$r['orderId']])['state']==='closed','report acknowledged');
$r=$e->invoke('order-create',(object)['draft'=>'Update local fixture']);
$id=$r['orderId'];
check($e->invoke('order-create',(object)['draft'=>'Second order'])['orderId']===$id,'one open order');
check($e->invoke('order-run',(object)['orderId'=>$id])['state']==='draft','no unapproved write');
$reviews->decide($reviews->find(basename($r['approvalUrl'])),'approved','');
$e->invoke('order-checkpoint',(object)['orderId'=>$id,'data'=>(object)['offset'=>23]]);
$e=new \AEWI\UserAI\OrderEngine($c);
check($e->invoke('order-checkpoint',(object)['orderId'=>$id])['data']->offset===23,'persistent checkpoint across engine instances');
$native=new \AEWI\UserAI\NativeTools($c);
$p=$native->invoke('get-page',(object)['title'=>'UAI05-Fixture']);
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[(object)['action'=>'update','title'=>'UAI05-Fixture','source'=>'Second test','summary'=>'Fixture update','baseRevisionId'=>$p->lastrevid]]]);
check($e->invoke('order-run',(object)['orderId'=>$id])['state']==='approval','write approval required');
$reviews->decide($reviews->find(basename($r['approvalUrl'])),'approved','');
$r=$e->invoke('order-run',(object)['orderId'=>$id]);
check($r['state']==='report' && $r['results'][0]['status']==='confirmed','approved update confirmed');
foreach ([
 'get-page'=>['title'=>'UAI05-Fixture'],
 'get-page-by-id'=>['pageId'=>$p->pageid],
 'get-page-properties'=>['title'=>'UAI05-Fixture'],
 'get-template-documentation'=>['template'=>'UAI-Inspektion','documentationTitle'=>'Vorlage:UAI-Inspektion'],
 'get-namespace-info'=>[],
 'list-pages'=>['namespace'=>0,'limit'=>2],
 'search-page'=>['query'=>'UAI05'],
 'get-category-members'=>['category'=>'Category:Test'],
 'get-page-history'=>['title'=>'UAI05-Fixture'],
 'get-revision'=>['revisionId'=>$p->lastrevid],
 'compare-pages'=>['fromRevisionId'=>$p->lastrevid,'toRevisionId'=>$r['results'][0]['revisionId']],
 'check-redirects'=>['title'=>'Vorlage:UAI-Weiterleitung'],
 'list-maintenance-pages'=>['report'=>'Wantedpages'],
 'list-page-usage'=>['title'=>'Vorlage:UAI-Inspektion','kind'=>'transclusions'],
 'get-page-facts'=>['titles'=>['UAI05-Fixture']],
] as $n=>$a) {
 try {$native->invoke($n,(object)$a); echo "PASS $n\n";}catch(Throwable $x){echo "FAIL $n ".$x->getMessage()."\n";}
}
