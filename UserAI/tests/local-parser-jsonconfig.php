<?php
// Run only on a disposable wiki with the actual Chart and JsonConfig extensions.
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) { throw new RuntimeException( 'fixture only' ); }
use AEWI\UserAI\NativeTools;
use MediaWiki\Context\{RequestContext,DerivativeContext};
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\User\User;
function parsercheck( $condition, string $label ): void {
	if ( !$condition ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
$ctx = new DerivativeContext( RequestContext::getMain() );
$ctx->setUser( User::newFromName('Admin') );
RequestContext::getMain()->setUser( $ctx->getUser() );
$ctx->setRequest( new DerivativeRequest( $ctx->getRequest(), [], true ) );
$native = new NativeTools( $ctx );
$tag = 'UAI Chart ' . random_int(100000,999999);
$save = static function ( string $name, string $text ) use ($ctx,$native): int {
	try { $r = $native->api( ['action'=>'edit','title'=>$name,'text'=>$text,'summary'=>'Disposable parser diagnostic test',
		'token'=>$ctx->getRequest()->getSession()->getToken()->toString(),'createonly'=>1] + (str_ends_with($name,'.chart') ? ['contentmodel'=>'Chart.JsonConfig'] : (str_ends_with($name,'.tab') ? ['contentmodel'=>'Tabular.JsonConfig'] : [])), true ); } catch (\AEWI\UserAI\NativeApiFailure $e) { echo json_encode($e->diagnostics,JSON_UNESCAPED_UNICODE)."\n"; throw $e; }
	return $r->edit->newrevid;
};
$rev = $save( $tag, '{{#chart:' . $tag . ' missing.chart}}' );
$r = $native->invoke('get-page-parser-errors', (object)['title'=>$tag]);
echo json_encode($r,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
parsercheck($r['revisionId']===$rev && $r['visibleErrorBoxCount']===1 && $r['complete'], 'actual Chart missing-definition error box recovered');
parsercheck(in_array('chart-error-category',array_column($r['trackingCategories'],'messageKey'),true), 'actual Chart tracking category recovered');
$clean = $tag . ' clean';
$rev = $save($clean, 'No chart.');
$r = $native->invoke('get-page-parser-errors',(object)['title'=>$clean]);
parsercheck($r['revisionId']===$rev && $r['visibleErrorBoxCount']===0 && $r['complete'], 'clean page');
$r = $native->invoke('get-jsonconfig-status',(object)['title'=>'Data:'.$tag.' missing.chart','probe'=>true]);
echo json_encode($r,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
parsercheck($r['matchedModel']['model']==='Chart.JsonConfig' && $r['matchedModel']['storedHere'] && !$r['matchedModel']['remoteConfigured'] && $r['localPageStatus']==='missing' && $r['resolution']==='local-page-missing','effective local chart model and missing page');
$r = $native->invoke('get-jsonconfig-status',(object)['title'=>'Data:'.$tag.' other.txt']);
parsercheck($r['resolution']==='no-matching-model','unknown model distinguished');
$save('Data:'.$tag.'.tab', '{"license":"CC0-1.0","schema":{"fields":[{"name":"x","type":"number"},{"name":"y","type":"number"}]},"data":[[1,2],[3,4]]}');
$save('Data:'.$tag.'.chart', json_encode(['license'=>'CC0-1.0','version'=>1,'type'=>'bar','source'=>$tag.'.tab']));
$r=$native->invoke('get-jsonconfig-status',(object)['title'=>'Data:'.$tag.'.chart','probe'=>true]);
echo json_encode($r,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
parsercheck($r['resolution']==='resolved' && $r['resolvedModel']==='Chart.JsonConfig','native local chart content resolves');
try { $native->invoke('get-jsonconfig-status',(object)['url'=>'https://example.org']); throw new LogicException('arbitrary URL accepted'); }
catch (InvalidArgumentException $expected) { parsercheck(true,'arbitrary URL rejected'); }
