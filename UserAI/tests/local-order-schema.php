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
// This fixture uses real SWS 1.0.0, its registry and SchemaContentHandler, not a mock.
$next = (int)$db->newSelectQueryBuilder()->select('MAX(swsi_number)')->from('sws_identity')
    ->where(['swsi_kind'=>'schema'])->caller(__METHOD__)->fetchField() + 1;
function schemaSource( string $id, string $label ): string {
    return json_encode((object)[ 'formatVersion'=>2, 'id'=>$id, 'identityLanguage'=>'de',
        'labels'=>(object)['de'=>$label], 'descriptions'=>(object)['de'=>'Testlokal'],
        'propertyDefinitions'=>(object)['FQ1'=>(object)['type'=>'text','labels'=>(object)['de'=>'Quelle']]] ],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
function changeSchema( string $id, string $source, ?int $rev = null ): object {
    $title = \MediaWiki\Title\Title::makeTitle( \AEWI\SWS\SWSExtension::NS_SCHEMA, $id )->getPrefixedText();
    return (object)(['action'=>$rev===null?'create':'update','title'=>$title,'source'=>$source,'summary'=>'Disposable schema fixture','contentModel'=>'SWSSchema'] + ($rev===null?[]:['baseRevisionId'=>$rev]));
}
function rejectPlan( $e, int $id, object $change, string $label ): void {
    try { $e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[$change]]); }
    catch (\InvalidArgumentException | \JsonException $error) { MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->rollbackPrimaryChanges(__METHOD__); pkgcheck(true,$label); return; }
    throw new RuntimeException($label . ': invalid plan accepted');
}
$sid = 'S'.$next;
$src = schemaSource($sid,'Kategorie');
$change = changeSchema($sid,$src);
$r=$e->invoke('order-create',(object)['draft'=>'Create test schema through approved order']); $id=$r['orderId'];
$lb->commitPrimaryChanges(__METHOD__);
$before=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]);
pkgcheck($before['processedInPackage']===0,'draft cannot reserve or create schema');
pkgApprove($store,$r); $lb->commitPrimaryChanges(__METHOD__);
$bad=clone $change; unset($bad->contentModel); rejectPlan($e,$id,$bad,'schema cannot be written as wikitext');
$bad=clone $change; $bad->source='not JSON'; rejectPlan($e,$id,$bad,'invalid schema JSON rejected before approval');
$bad=clone $change; $bad->source=schemaSource('S9999999','Wrong identity'); rejectPlan($e,$id,$bad,'schema title and id must match');
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[$change]]); $lb->commitPrimaryChanges(__METHOD__);
$before=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]);
pkgcheck($before['processedInPackage']===0,'schema plan requires concrete approval');
pkgApprove($store,$r); $lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]); echo json_encode($r,JSON_UNESCAPED_UNICODE)."\n";
pkgcheck($r['confirmedTotal']===1 && $r['state']==='report','real schema created and JSON-model readback confirmed');
$rev=$r['results'][0]['revisionId'];
$read=$native->invoke('get-page',(object)['title'=>$change->title]);
pkgcheck($read->contentmodel==='SWSSchema' && $read->lastrevid===$rev,'model and real revision');
$schema=\AEWI\SWS\SWSExtension::getInstance()->getSchemaLookupFor($ctx->getAuthority())->getSchema(new \AEWI\SWS\Domain\Schema\SchemaName($sid));
pkgcheck($schema!==null && $schema->getIdentity()->label('de')==='Kategorie','SWS schema lookup sees the created resource');
pkgApprove($store,$r); $e->invoke('order-status',(object)['orderId'=>$id]);
$r=$e->invoke('order-create',(object)['draft'=>'Update existing schema and create second schema']);$id=$r['orderId'];pkgApprove($store,$r);
$update=changeSchema($sid,schemaSource($sid,'Kategorie geändert'),$rev);
$second='S'.($next+1); $create=changeSchema($second,schemaSource($second,'Einordnung'));
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[$update,$create]]);pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]); echo json_encode($r,JSON_UNESCAPED_UNICODE)."\n";
pkgcheck($r['confirmedTotal']===2 && $r['state']==='report','revision-bound update and creation in one approved package');
$read=$native->invoke('get-page',(object)['title'=>$update->title]);
$actual=json_decode($read->revisions[0]->slots->main->{'*'} ?? $read->revisions[0]->slots->main->content);
pkgcheck($actual->labels->de==='Kategorie geändert' && $actual->id===$sid,'updated schema readback preserves identity');
pkgApprove($store,$r);$e->invoke('order-status',(object)['orderId'=>$id]);
$r=$e->invoke('order-create',(object)['draft'=>'Verify no-change schema update']);$id=$r['orderId'];pkgApprove($store,$r);
$unchanged=changeSchema($sid,$update->source,$read->lastrevid);
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[$unchanged]]);pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]);
pkgcheck($r['confirmedTotal']===1 && $r['results'][0]['revisionId']===$read->lastrevid,'no-change update confirmed at approved base revision');
pkgApprove($store,$r);$e->invoke('order-status',(object)['orderId'=>$id]);
$r=$e->invoke('order-create',(object)['draft'=>'Test mismatch of approved schema ID and SWS reservation']);$id=$r['orderId'];pkgApprove($store,$r);
$wrong='S'.($next+5);$change=changeSchema($wrong,schemaSource($wrong,'Never written'));
$r=$e->invoke('order-submit',(object)['orderId'=>$id,'changes'=>[$change]]);pkgApprove($store,$r);$lb->commitPrimaryChanges(__METHOD__);
$r=$e->invoke('order-run-package',(object)['orderId'=>$id,'expectedNext'=>0]); echo json_encode($r,JSON_UNESCAPED_UNICODE)."\n";
pkgcheck($r['confirmedTotal']===0 && $r['results'][0]['allocatedSchemaId']==='S'.($next+2),'different registry ID is not substituted for approved target');
pkgcheck(!\MediaWiki\Title\Title::newFromText($change->title)->exists() && !\MediaWiki\Title\Title::makeTitle(\AEWI\SWS\SWSExtension::NS_SCHEMA,'S'.($next+2))->exists(),'neither unauthorized nor mismatched schema page created');
