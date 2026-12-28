<?php
// Disposable MW only. Test identity is injected into the engine; never run on production.
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) {
	throw new RuntimeException( 'Disposable test fixture only' );
}
use AEWI\UserAI\ConnectionGate;
use AEWI\UserAI\ConnectionStore;
use AEWI\UserAI\NativeTools;
use AEWI\UserAI\OrderEngine;
use AEWI\UserAI\OrderReviewStore;
use AEWI\UserAI\OrderControl;
use MediaWiki\MediaWikiServices;
$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
$lb = MediaWikiServices::getInstance()->getDBLoadBalancerFactory();
$ctx = new \MediaWiki\Context\DerivativeContext( \MediaWiki\Context\RequestContext::getMain() );
$ctx->setUser( \MediaWiki\User\User::newFromName( 'Admin' ) );
\MediaWiki\Context\RequestContext::getMain()->setUser( $ctx->getUser() );
$ctx->setRequest( new \MediaWiki\Request\DerivativeRequest( $ctx->getRequest(), [], true ) );
$actor = random_int( 1000000, 9000000 );
$owner = $actor + 1;
$store = new OrderReviewStore( $db );
$connectionStore = new ConnectionStore( $db );
$connection = $connectionStore->create( $owner, $actor, [
	'consumer' => str_repeat( 'a', 32 ), 'bearer' => str_repeat( 'b', 64 ), 'name' => 'Disposable fixture',
] );
$connectionStore->change( $connectionStore->get( $connection['id'] ), ConnectionStore::ACTIVE, time() + 3600 );
$native = new NativeTools( $ctx );
$rc = new ReflectionClass( OrderEngine::class );
$e = $rc->newInstanceWithoutConstructor();
foreach ( [
	'ctx' => $ctx, 'db' => $db, 'actor' => $actor, 'owner' => $owner, 'reviews' => $store,
	'connection' => $connectionStore->get( $connection['id'] ), 'native' => $native,
] as $name => $value ) { $rc->getProperty( $name )->setValue( $e, $value ); }
function pkgcheck( $ok, $label ) {
	if ( !$ok ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
function pkgApprove( $store, $r ) {
	pkgcheck( $store->decide( $store->find( basename( $r['approvalUrl'] ) ), 'approved', '' ), 'owner approval stored' );
}
// Actual MediaWiki content handlers, isolated wiki; no live JS execution.
function rejectPlan( $e, int $id, object $change, string $label ): void {
    try { $e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[$change]]); }
    catch (\InvalidArgumentException | \JsonException $error) { MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->rollbackPrimaryChanges(__METHOD__); pkgcheck(true,$label); return; }
    throw new RuntimeException($label . ': invalid plan accepted');
}
$tag = 'UAI-Test-' . $actor;
$specs = [
    ['MediaWiki:Gadget-'.$tag.'.js', 'javascript', '/* Fixture only */', '/* Updated fixture only */'],
    ['MediaWiki:Gadget-'.$tag.'.css', 'css', '.uai-fixture { color: red; }', '.uai-fixture { color: blue; }'],
    ['Vorlage:'.$tag.'/styles.css', 'sanitized-css', '.uai-fixture { color: red; }', '.uai-fixture { color: blue; }'],
    ['MediaWiki:'.$tag.'.json', 'json', '{"str":"Grüße \u002f","list":[1,true,null]}', '{"str":"Neu","list":[2,false,null]}'],
    ['Modul:'.$tag, 'Scribunto', 'return { value = "fixture" }', 'return { value = "updated" }'],
];
if (getenv('UAI_FIXTURE_NO_LUA')) {
    $lua=array_pop($specs);
    pkgcheck(\MediaWiki\Title\Title::newFromText($lua[0])->getContentModel()==='Scribunto','Lua model recognized');
    echo "SKIP Lua native execution: no compatible interpreter in this fixture\n";
}
$changes = [];
foreach ($specs as [$title,$model,$source,$update]) {
    $t=\MediaWiki\Title\Title::newFromText($title);
    pkgcheck($t->getContentModel()===$model, 'native default: '.$title.' '.$model);
    $changes[]=(object)['action'=>'create','title'=>$title,'source'=>$model === 'json' ? $source : $source . "\r\n",'summary'=>'Disposable model fixture','contentModel'=>$model];
}
$r=$e->invoke('order-create',(object)['draft'=>'Create isolated code and JSON pages']); $id=$r['orderId']; $lb->commitPrimaryChanges(__METHOD__);
pkgcheck($e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0])['processedInPackage']===0,'draft cannot write');
pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$bad=clone $changes[0];unset($bad->contentModel);rejectPlan($e,$id,$bad,'missing code model rejected');
$bad=clone $changes[0];$bad->contentModel='css';rejectPlan($e,$id,$bad,'wrong model rejected');
$bad=clone $changes[0];$bad->contentModel='unknown-model';rejectPlan($e,$id,$bad,'unknown model rejected');
$bad=clone $changes[3];$bad->source='{bad';rejectPlan($e,$id,$bad,'invalid JSON rejected');
$bad=clone $changes[3];$bad->source='{"a":1,"a":2}';rejectPlan($e,$id,$bad,'lossy JSON duplicate keys rejected');
$bad=clone $changes[3];$bad->source='{"a":123456789012345678901234567890}';rejectPlan($e,$id,$bad,'lossy JSON number rejected');
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>$changes]);$lb->commitPrimaryChanges(__METHOD__);
pkgcheck($e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0])['processedInPackage']===0,'concrete approval required');
pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]);echo json_encode($r,JSON_UNESCAPED_UNICODE)."\n";
pkgcheck($r['confirmedTotal']===count($specs) && $r['state']==='report','all configured model creations confirmed');
$updates=[];
foreach ($specs as $i=>[$title,$model,$source,$update]) {
    $read=$native->invoke('get-page',(object)['title'=>$title]);
    pkgcheck($read->contentmodel===$model && $read->lastrevid===$r['results'][$i]['revisionId'],'native readback '.$model);
    $updates[]=(object)['action'=>'update','title'=>$title,'source'=>$model === 'json' ? $update : $update . "\n",'summary'=>'Update model fixture','contentModel'=>$model,'baseRevisionId'=>$read->lastrevid];
}
pkgApprove($store,$r);$e->invoke('order-status',(object)['orderId'=>$id]);
$r=$e->invoke('order-create',(object)['draft'=>'Update isolated model pages']);$id=$r['orderId'];pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$bad=clone $updates[0];$bad->baseRevisionId++;rejectPlan($e,$id,$bad,'wrong base revision rejected');
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>$updates]);pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]);echo json_encode($r,JSON_UNESCAPED_UNICODE)."\n";
pkgcheck($r['confirmedTotal']===count($specs) && $r['state']==='report','all configured model updates confirmed');
foreach ($specs as $i=>[$title,$model,$source,$update]) {
    $read=$native->invoke('get-page',(object)['title'=>$title]);
    $actual=$read->revisions[0]->slots->main->{'*'} ?? $read->revisions[0]->slots->main->content;
    pkgcheck($read->contentmodel===$model && $read->lastrevid===$r['results'][$i]['revisionId'] &&
        ($model==='json'?json_decode($actual)==json_decode($update):$actual===$update),'updated contents '.$model);
}
pkgApprove($store,$r);$e->invoke('order-status',(object)['orderId'=>$id]);

// The actual CategoryAboveAll.css is sanitized-css in MediaWiki namespace,
// even though a new .css title in that namespace defaults to ordinary CSS.
// Seed that existing model via the native edit API in this disposable wiki.
$gadgetTitle='MediaWiki:Gadget-'.$tag.'-sanitized.css';
$seed=$native->api(['action'=>'edit','title'=>$gadgetTitle,'text'=>'.uai-fixture { color: red; }',
    'contentmodel'=>'sanitized-css','summary'=>'Seed existing sanitized gadget fixture',
    'token'=>$ctx->getRequest()->getSession()->getToken()->toString(),'createonly'=>1],true);
pkgcheck(($seed->edit->result??'')==='Success','seed sanitized gadget uses native handler');
$read=$native->invoke('get-page',(object)['title'=>$gadgetTitle]);
pkgcheck($read->contentmodel==='sanitized-css','existing gadget native model is sanitized-css');
$update=(object)['action'=>'update','title'=>$gadgetTitle,'source'=>'.uai-fixture { color: blue; }',
    'summary'=>'Update existing sanitized gadget','contentModel'=>'sanitized-css','baseRevisionId'=>$read->lastrevid];
$r=$e->invoke('order-create',(object)['draft'=>'Update existing sanitized gadget']);$id=$r['orderId'];pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$bad=clone $update;$bad->contentModel='css';rejectPlan($e,$id,$bad,'cannot convert sanitized gadget to css');
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[$update]]);pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]);echo json_encode($r,JSON_UNESCAPED_UNICODE)."\n";
pkgcheck($r['confirmedTotal']===1 && $r['results'][0]['contentModel']==='sanitized-css','existing sanitized gadget update confirmed');
pkgApprove($store,$r);$e->invoke('order-status',(object)['orderId'=>$id]);
// Native TemplateStyles sanitizer must still reject unsupported declarations.
$read=$native->invoke('get-page',(object)['title'=>$gadgetTitle]);
$invalid=clone $update;
$invalid->baseRevisionId=$read->lastrevid;
$invalid->source='.uai-fixture { not-a-css-property: invalid; }';
$r=$e->invoke('order-create',(object)['draft'=>'Verify native sanitized CSS rejection']);$id=$r['orderId'];pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[$invalid]]);pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]);echo json_encode($r,JSON_UNESCAPED_UNICODE)."\n";
$after=$native->invoke('get-page',(object)['title'=>$gadgetTitle]);
pkgcheck($r['confirmedTotal']===0 && $after->lastrevid===$read->lastrevid,'native sanitizer rejects invalid CSS without a revision');
pkgcheck(($r['results'][0]['stage']??'')==='edit' && !empty($r['results'][0]['mediaWikiDiagnostics'][0]['code']) &&
    !empty($r['results'][0]['mediaWikiDiagnostics'][0]['text']), 'native sanitizer code and message preserved');
$failure=$r['results'][0];
$reviewId=basename($r['approvalUrl']);
$note='Keine Änderung erfolgt – bitte prüfen.';
pkgcheck($store->decide($store->find($reviewId),'approved',$note),'report acknowledged with note');
$r=$e->invoke('order-status',(object)['orderId'=>$id]);
pkgcheck($r['state']==='closed' && $r['review']['feedback']===$note && $r['results'][0]===$failure,
    'closed report retains note and native diagnostics');
$report=json_decode($store->find($reviewId,true)->uaior_text,true);
pkgcheck($report[0]===$failure,'native diagnostics persisted in report');
$log=(new \AEWI\UserAI\OrderLogReader($db))->page( 0,50,'all');
$entry=array_values(array_filter($log['orders'],fn($entry)=>$entry['engineOrderId']===$id))[0];
$reportReview=array_values(array_filter($entry['reviews'],fn($review)=>$review->uaior_phase==='report'))[0];
pkgcheck($entry['failures']===[ $failure ] && $reportReview->uaior_feedback===$note,'logbook retains diagnostics and completion note');
$lb->commitPrimaryChanges(__METHOD__);

// Same native API path, a real unprivileged user in this isolated installation.
$unprivileged=\MediaWiki\User\User::newFromName('UAI permission fixture '.$actor);
$unprivileged->addToDatabase();
MediaWikiServices::getInstance()->getUserGroupManager()->addUserToGroup( $unprivileged, 'uai-editor' );
$ctx->setUser($unprivileged);
\MediaWiki\Context\RequestContext::getMain()->setUser($unprivileged);
pkgcheck(!$ctx->getAuthority()->isAllowed('editsitejs'),'fixture user has no editsitejs right');
$js=clone $updates[0];
$js->baseRevisionId=$native->invoke('get-page',(object)['title'=>$js->title])->lastrevid;
$js->source='/* Must not be saved */';
$r=$e->invoke('order-create',(object)['draft'=>'Native JS denial fixture']);$id=$r['orderId'];pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[$js]]);pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]);echo json_encode($r,JSON_UNESCAPED_UNICODE)."\n";
$after=$native->invoke('get-page',(object)['title'=>$js->title]);
pkgcheck($r['confirmedTotal']===0 && $after->lastrevid===$js->baseRevisionId &&
    ($r['results'][0]['stage']??'')==='edit' && !empty($r['results'][0]['mediaWikiDiagnostics'][0]['code']) &&
    !empty($r['results'][0]['mediaWikiDiagnostics'][0]['text']),'native JS permission denial logged; no revision created');
pkgcheck($e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0])['processedInPackage']===0,'failed write not retried');
$reviewId=basename($r['approvalUrl']);
pkgcheck($store->decide($store->find($reviewId),'stopped','Zurückgestellt – nicht geändert.'),'deferred report accepts note');
$r=$e->invoke('order-status',(object)['orderId'=>$id]);
pkgcheck($r['state']==='stopped' && $r['review']['decision']==='stopped' &&
    $r['review']['feedback']==='Zurückgestellt – nicht geändert.','defer decision and note persist separately');
// A failure before the last approved change must also be visible in the logbook.
$other=(object)['action'=>'create','title'=>'UAI unattempted '.$actor,'source'=>'Must not be written','summary'=>'Fixture'];
$r=$e->invoke('order-create',(object)['draft'=>'Halted package fixture']);$id=$r['orderId'];pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[$js,$other]]);pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]);$failure=$r['results'][0];
pkgcheck($r['state']==='report' && $r['processedInPackage']===2 && \MediaWiki\Title\Title::newFromText($other->title)->exists(),'native page-specific denial does not halt remaining edit');
$log=(new \AEWI\UserAI\OrderLogReader($db))->page( 0,50,'all');
$entry=array_values(array_filter($log['orders'],fn($entry)=>$entry['engineOrderId']===$id))[0];
pkgcheck($entry['failures']===[ $failure ] && $entry['state']==='report','native diagnostics in logbook and final report');
$e->invoke('order-stop',(object)['orderId'=>$id]);
