<?php
use AEWI\UserAI\NativeTools;
use MediaWiki\MediaWikiServices;
use MediaWiki\Context\RequestContext;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\QueryPage;
use MediaWiki\Title\Title;

// Requires a disposable initialized UAI fixture with Admin assigned as an assistant,
// UAI05-Fixture and the previously deleted test title. No production use.
if (!defined('MEDIAWIKI') || !getenv('UAI_DISPOSABLE_FIXTURE')) throw new RuntimeException('Disposable test fixture only');
$svc=MediaWikiServices::getInstance();
$hooks=$svc->getHookContainer();
$denyHook=$hooks->scopedRegister('getUserPermissionsErrors', static function ($title, $user, $action, &$result) {
 if ($action === 'read' && getenv('UAI_TEST_DENY_READ') === '1' && in_array($title->getDBkey(), ['UAI05-Fixture','UAI-Never-Existed-Alpha11'],true)) {
  $result = 'badaccess-group0'; return false;
 }
 return true;
});
$errorHook=$hooks->scopedRegister('ApiCheckCanExecute', static function ($module, $user, &$message) {
 if ($module instanceof \MediaWiki\Api\ApiQuery && getenv('UAI_TEST_NATIVE_ERROR') === '1') {
  $message = \MediaWiki\Api\ApiMessage::create(['apierror-unknownerror','native read fixture'], 'uai-fixture-native-error'); return false;
 }
 return true;
});
$admin=MediaWiki\User\User::newFromName('Admin');
RequestContext::getMain()->setUser($admin);
function checkAlpha11($ok,$msg){if(!$ok)throw new RuntimeException($msg);echo "PASS $msg\n";}
function apiAlpha11($params){
 $c=new DerivativeContext(RequestContext::getMain());
 $c->setRequest(new DerivativeRequest($c->getRequest(),$params,false));
 $a=new ApiMain($c,false,true);
 try{$a->execute();}catch(ApiUsageException $e){
  $messages=$a->getErrorFormatter()->arrayFromStatus($e->getStatusValue(),'error','plaintext');
  return ['errors'=>$messages];
 }
 return json_decode(json_encode($a->getResult()->getResultData(null,['Types'=>['AssocAsObject'=>true],'Strip'=>'all'])),true);
}
function nativeAlpha11($name,$args) {
 $r=apiAlpha11(['action'=>'userai','operation'=>'native-tool','toolname'=>$name,'toolargs'=>json_encode($args),'errorformat'=>'plaintext']);
 if(isset($r['errors'])) return $r;
 if(!isset($r['userai']['data']))throw new RuntimeException(json_encode($r));
 return json_decode($r['userai']['data'],true,512,JSON_THROW_ON_ERROR);
}
$cat=apiAlpha11(['action'=>'userai','operation'=>'catalog']);
$tools=json_decode($cat['userai']['data'],true)['tools'];
$tool=array_values(array_filter($tools,fn($t)=>$t['name']==='list-maintenance-pages'))[0];
$names=$tool['inputSchema']['properties']['report']['enum'];
$defined=array_values(array_filter(NativeTools::definitions(),fn($t)=>$t->name==='list-maintenance-pages'))[0]->inputSchema->properties->report->enum;
$expected=array_values(array_unique(array_intersect(array_diff(array_column(QueryPage::getPages(),1),$svc->getMainConfig()->get('APIUselessQueryPages')),$svc->getSpecialPageFactory()->getNames())));sort($expected,SORT_STRING);
checkAlpha11($names===$expected&&$defined===$expected,'dynamic catalog and runtime validation match native API names; exclusions honored');
$hasClass=ExtensionRegistry::getInstance()->isLoaded('Class');
checkAlpha11(in_array('Wantedclasses',$names,true)===$hasClass,'Class addition/removal reflected in catalog');
foreach(['Wantedcategories','Wantedclasses','Unusedclasses'] as $name){
 if(!in_array($name,$names,true))continue;
 $r=nativeAlpha11('list-maintenance-pages',['report'=>$name,'limit'=>1]);checkAlpha11(($r['data']['querypage']['name']??'')===$name,'execute '.$name);
 if($r['nextCursor']){ $r2=nativeAlpha11('list-maintenance-pages',['report'=>$name,'limit'=>1,'continueFrom'=>$r['nextCursor']]);checkAlpha11(($r2['data']['querypage']['name']??'')===$name,'nextCursor '.$name); }
}
$r=nativeAlpha11('list-maintenance-pages',['report'=>'UserAIOrderLog']);checkAlpha11(($r['errors'][0]['code']??'')==='badparams','unregistered special page rejected');
if(!in_array('Unusedclasses',$names,true)){
 $r=nativeAlpha11('list-maintenance-pages',['report'=>'Unusedclasses']);checkAlpha11(($r['errors'][0]['code']??'')==='badparams','unavailable or excluded Class report rejected');
}
$r=nativeAlpha11('get-page',['title'=>'UAI05-Fixture']);checkAlpha11($r['status']==='ok'&&$r['pageid']>0&&isset($r['revisions'][0]['slots']['main']),'existing page retains native data');
$r=nativeAlpha11('get-page',['title'=>'UAI05-Fixture','metadataOnly'=>true]);checkAlpha11($r['status']==='ok'&&isset($r['lastrevid'])&&!isset($r['revisions'][0]['slots']['main']['*'])&&!isset($r['revisions'][0]['slots']['main']['content']),'metadata-only read');
foreach(['UAI-Never-Existed-Alpha11','Etymology Speicherprobe 2d014e9d verschoben'] as $title){
 checkAlpha11(!Title::newFromText($title)->exists(),'fixture title absent '.$title);
 $r=nativeAlpha11('get-page',['title'=>$title,'metadataOnly'=>true]);checkAlpha11($r['status']==='missing'&&$r['missing']===true&&!isset($r['pageid']),'explicit authorized missing result '.$title);
}
putenv('UAI_TEST_DENY_READ=1');
foreach(['UAI05-Fixture','UAI-Never-Existed-Alpha11'] as $title){
 $r=nativeAlpha11('get-page',['title'=>$title]);checkAlpha11($r===['status'=>'not-readable'],'no existence disclosure on denied title '.$title);
}
putenv('UAI_TEST_DENY_READ');
$r=nativeAlpha11('get-page',['title'=>'A|B']);checkAlpha11(($r['errors'][0]['code']??'')==='badparams','invalid title is an argument error');
putenv('UAI_TEST_NATIVE_ERROR=1');
$r=nativeAlpha11('get-page',['title'=>'UAI05-Fixture']);
checkAlpha11(($r['errors'][0]['code']??'')==='userai-native-error'&&str_contains(json_encode($r),'uai-fixture-native-error'),'native failure remains a technical error with diagnostics');
$r=nativeAlpha11('list-maintenance-pages',['report'=>'Wantedcategories']);checkAlpha11(($r['errors'][0]['code']??'')==='userai-native-error'&&str_contains(json_encode($r),'uai-fixture-native-error'),'maintenance native failure retains diagnostics');
putenv('UAI_TEST_NATIVE_ERROR');
