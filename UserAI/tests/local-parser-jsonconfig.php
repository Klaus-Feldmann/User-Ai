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

$r=$native->invoke('get-jsonconfig-status',(object)['title'=>'Data:'.$tag.'.tab','probe'=>true,'includeData'=>true]);
parsercheck($r['dataStatus']==='ok' && $r['contentValid'] && $r['dataLanguage']==='_','native tabular payload returned');
$r=json_decode(json_encode($r,JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR);
parsercheck(array_column($r['rawData']['schema']['fields'],'name')===['x','y'] && $r['data']['data']===[[1,2],[3,4]],'column order and numeric values preserved');
$typed = ['license'=>'CC0-1.0','schema'=>['fields'=>[
	['name'=>'name','type'=>'string'],['name'=>'required','type'=>'boolean'],['name'=>'label','type'=>'localized']
]],'data'=>[['1',true,['en'=>'Example','de'=>'Beispiel']],['2',false,['en'=>'Second','de'=>'Zweiter']],['3',null,['en'=>'Third']]]];
$save('Data:'.$tag.' typed.tab',json_encode($typed));
$r=$native->invoke('get-jsonconfig-status',(object)['title'=>'Data:'.$tag.' typed.tab','probe'=>true,'includeData'=>true]);
$r=json_decode(json_encode($r,JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR);
parsercheck($r['dataStatus']==='ok' && $r['data']['data'][0][0]==='1' && $r['data']['data'][0][1]===true && $r['data']['data'][1][1]===false && $r['data']['data'][2][1]===null,'string, boolean, null preserved');
parsercheck($r['data']['data'][0][2]['de']==='Beispiel' && $r['rawData']['data'][0][2]['en']==='Example','all original languages preserved');
$r=$native->invoke('get-jsonconfig-status',(object)['title'=>'Data:'.$tag.' typed.tab','probe'=>true]);
parsercheck(!array_key_exists('rawData',$r) && !array_key_exists('data',$r),'legacy status-only call contains no payload');
try { $native->invoke('get-jsonconfig-status',(object)['title'=>'Data:'.$tag.'.tab','includeData'=>true]); throw new LogicException('implicit probe accepted'); }
catch (InvalidArgumentException $expected) { parsercheck(true,'data read needs explicit probe'); }
$r=$native->invoke('get-jsonconfig-status',(object)['title'=>'Data:'.$tag.' absent.tab','probe'=>true,'includeData'=>true]);
parsercheck($r['dataStatus']==='local-page-missing' && !array_key_exists('data',$r),'missing data not mistaken for an empty dataset');
$large = $typed;
$large['data'] = array_fill(0,4000,['1',true,['en'=>str_repeat('a',64)]]);
$save('Data:'.$tag.' large.tab',json_encode($large));
$r=$native->invoke('get-jsonconfig-status',(object)['title'=>'Data:'.$tag.' large.tab','probe'=>true,'includeData'=>true]);
parsercheck($r['dataStatus']==='too-large' && $r['dataBytes']>200000 && !array_key_exists('data',$r) && !array_key_exists('rawData',$r),'oversize refused without partial content');

// A stale request-local JsonConfig cache must not disclose a prior revision.
$jc=\MediaWiki\Extension\JsonConfig\JCSingleton::class;
$jct=$jc::parseTitle(\MediaWiki\Title\Title::newFromText('Data:'.$tag.' typed.tab'));
$original=$jc::getContent($jct);
$stale=$typed;
$stale['data'][0][0]='stale marker';
$staleContent=new \MediaWiki\Extension\JsonConfig\JCTabularContent(json_encode($stale),'Tabular.JsonConfig',false);
$jc::$mapCacheLru[NS_DATA]->set($jct->getDBkey(),$staleContent);
$r=$native->invoke('get-jsonconfig-status',(object)['title'=>'Data:'.$tag.' typed.tab','probe'=>true,'includeData'=>true]);
parsercheck($r['dataStatus']==='local-revision-unconfirmed' && !array_key_exists('rawData',$r) && !array_key_exists('data',$r),'stale local cache content withheld');
$jc::$mapCacheLru[NS_DATA]->set($jct->getDBkey(),$original);
