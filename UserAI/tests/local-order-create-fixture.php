<?php
// Local disposable MediaWiki test fixture only, do not run on a live wiki.
if ( !defined( "MEDIAWIKI" ) || !getenv( "UAI_DISPOSABLE_FIXTURE" ) ) { throw new RuntimeException( "Disposable test fixture only" ); }
$u = \MediaWiki\User\User::newFromName('Admin');
$c = new \MediaWiki\Context\DerivativeContext(\MediaWiki\Context\RequestContext::getMain());
$c->setUser($u);
$c->setRequest(new \MediaWiki\Request\DerivativeRequest($c->getRequest(), [], true));
$engine = new \AEWI\UserAI\OrderEngine($c);
$r = $engine->invoke('order-create', (object)['draft'=>'Create local UAI fixture page']);
print json_encode($r)."\n";
$id = $r['orderId'];
$reviews=\AEWI\UserAI\ConnectionGate::reviews();
$rr=$reviews->find(basename($r['approvalUrl']));
var_dump($rr ? $reviews->decide($rr,'approved','') : null);
$r=$engine->invoke('order-status',(object)['orderId'=>$id]);
print json_encode($r)."\n";
$r=$engine->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[(object)['action'=>'create','title'=>'UAI05-Fixture','source'=>'Testing UAI 0.5','summary'=>'Local fixture']]]);
print json_encode($r)."\n";
$rr=$reviews->find(basename($r['approvalUrl']));
var_dump($rr ? $reviews->decide($rr,'approved','') : null);
$r=$engine->invoke('order-run',(object)['orderId'=>$id]);
print json_encode($r)."\n";
