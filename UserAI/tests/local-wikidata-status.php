<?php
declare(strict_types=1);
// Only on a disposable MediaWiki 1.47 with WikiBaseBridge 1.0, installed tables and UAI.
if (!defined('MEDIAWIKI') || !getenv('UAI_DISPOSABLE_FIXTURE')) { throw new RuntimeException('fixture only'); }
use AEWI\UserAI\{NativeTools,ToolCatalog,OrderAccess};
use MediaWiki\MediaWikiServices;
use MediaWiki\Context\{RequestContext,DerivativeContext};
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Api\{ApiMain,ApiUsageException};
use MediaWiki\User\User;
use MediaWiki\Title\Title;
use MediaWiki\Content\ContentHandler;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Deferred\DeferredUpdates;
use WikiBaseBridge\{WikidataStore,WikidataLookupException};
function wdcheck(bool $ok,string $label):void{if(!$ok){throw new RuntimeException($label);}echo "PASS $label\n";}
$s=MediaWikiServices::getInstance();$cfg=$s->getMainConfig();
if($cfg->get('DBtype')!=='sqlite'||!str_contains($cfg->get('SQLiteDataDir'),'/uai-alpha8.')){throw new RuntimeException('fixture only');}
$ctx=RequestContext::getMain();$admin=User::newFromName('Admin');$manager=$s->getUserGroupManager();$manager->removeUserFromGroup($admin,'uai-editor');$ctx->setUser(User::newFromId($admin->getId()));
$db=$s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection();$raw=new WikidataStore($db);
$now=(int)(microtime(true)*1000000);$raw->sourceFailed($now,0,$now+3600*1000000,new WikidataLookupException('api-error','private fixture title','maxlag',503));
$tag='UAI WD '.bin2hex(random_bytes(5));$q='Q'.random_int(500000000,599000000);$l='L'.substr($q,1);$unknown='Q'.(1+(int)substr($q,1));
$record=['id'=>$q,'type'=>'item','lastrevid'=>77,'claims'=>['P348'=>[['rank'=>'normal','mainsnak'=>['property'=>'P348','snaktype'=>'value','datatype'=>'string','datavalue'=>['type'=>'string','value'=>'8.1.0']]]]],'sitelinks'=>['dewiki'=>['title'=>$tag,'site'=>'dewiki','badges'=>[]]]];
$raw->observe([$q],$now,$now,$q,$record);$raw->observe(['dewiki',$tag],$now,$now,$q);
$raw->observe([$l],$now,$now,$l,['id'=>$l,'type'=>'lexeme','lastrevid'=>2,'claims'=>[],'forms'=>[['id'=>$l.'-F1','representations'=>['de'=>['value'=>'Wort']],'claims'=>[]]],'senses'=>[]]);
$title=Title::newFromText($tag);$up=$s->getWikiPageFactory()->newFromTitle($title)->newPageUpdater($admin);
$up->setContent('main',ContentHandler::makeContent('{{#property:P348}}',$title));$rev=$up->saveRevision(CommentStoreComment::newUnsavedComment('Isolated UAI test'),0);if(!$rev&&!$up->wasSuccessful()){throw new RuntimeException('save failed');}DeferredUpdates::doUpdates();$title=Title::newFromText($tag);
$api=function(array $params)use($ctx):array{
 $c=new DerivativeContext($ctx);$c->setRequest(new DerivativeRequest($ctx->getRequest(),$params+['action'=>'userai','errorformat'=>'plaintext'],false));
 $a=new ApiMain($c,false,true);try{$a->execute();}catch(ApiUsageException $e){return ['errors'=>$a->getErrorFormatter()->arrayFromStatus($e->getStatusValue(),'error','plaintext')];}
 return json_decode(json_encode($a->getResult()->getResultData(null,['Types'=>['AssocAsObject'=>true],'Strip'=>'all'])),true);
};
$call=fn($args)=>$api(['operation'=>'native-tool','toolname'=>'wbb-get-wikidata-status','toolargs'=>json_encode((object)$args)]);
$get=fn($args)=>json_decode($call($args)['userai']['data']??'null',true);
$cat=fn()=>array_column(json_decode($api(['operation'=>'catalog'])['userai']['data'],true)['tools'],null,'name');
wdcheck(!OrderAccess::allowed($ctx->getAuthority())&&isset($cat()['wbb-get-wikidata-status'])&&!isset($cat()['order-create']),'catalog offers diagnostic to reader without editor');
$before=[$raw->sourceRow(),$raw->read([$q]),$raw->read([$unknown]),$title->getLatestRevID()];
$r=$get([]);echo 'SOURCE '.json_encode($r)."\n";wdcheck($r['observedOnly']===true&&$r['source']['status']==='cooldown'&&$r['source']['lastRecordedFailure']['apiCode']==='maxlag'&&$r['source']['lastRecordedFailure']['httpStatus']===503,'empty arguments return stored source state and original codes');
wdcheck(!str_contains(json_encode($r),'private fixture title'),'private remote text excluded');
$r=$get(['title'=>$tag,'property'=>'P348']);wdcheck($r['lookup']['entityId']===$q&&$r['lookup']['property']['statements'][0]['mainsnak']['datavalue']['value']==='8.1.0'&&in_array([$q],$r['lookup']['parserEvidence']['lookups'],true),'UAI native page and exact P-ID with parser evidence');
$r=$get(['pageId'=>$title->getArticleID(),'includeEntity'=>true]);wdcheck($r['lookup']['entity']['id']===$q,'pageId and on-demand full object');
$r=$get(['id'=>$l.'-F1','includeEntity'=>true]);wdcheck($r['lookup']['entity']['id']===$l.'-F1','lexeme form returned');
$r=$get(['id'=>$unknown]);wdcheck($r['lookup']['status']==='not-requested','unknown distinguished from missing');
$r=$get(['includeEntity'=>false]);wdcheck(isset($r['source'])&&!isset($r['lookup']),'false optional flag valid for source-only');
foreach([['id'=>$q,'pageId'=>$title->getArticleID()],['property'=>'P348'],['includeEntity'=>true],['id'=>$q,'property'=>'P348','includeEntity'=>true],['id'=>'E123'],['action'=>'edit'],['id'=>$q,'property'=>'P0']] as $a){
 $r=$call($a);wdcheck(($r['errors'][0]['code']??'')==='badparams','invalid parameters refused: '.json_encode($a));
}
$r=$get(['id'=>$q,'property'=>'P348','includeEntity'=>false]);wdcheck(isset($r['lookup']['property']['statements']),'explicit false property flag allowed');
$r=$call(['title'=>$tag.' unavailable']);echo 'MISSING '.json_encode($r)."\n";wdcheck(($r['errors'][0]['code']??null)==='userai-native-error'&&str_contains(json_encode($r),'unavailable'),'native missing-page error retains MediaWiki code');
$hook=$s->getHookContainer()->scopedRegister('getUserPermissionsErrors',static function($t,$user,$action,&$result)use($tag){if($action==='read'&&$t->getPrefixedText()===$tag){$result='badaccess-group0';return false;}return true;});
$r=$call(['title'=>$tag]);wdcheck(($r['errors'][0]['code']??null)==='userai-native-error'&&!str_contains(json_encode($r),$q),'unreadable local title denied without revealing its linked ID');
unset($hook);
wdcheck($before===[$raw->sourceRow(),$raw->read([$q]),$raw->read([$unknown]),$title->getLatestRevID()],'diagnostics leave source and page revision unchanged');
$r=$api(['operation'=>'context','toolcatalog'=>1]);$all=array_column(json_decode($r['userai']['toolCatalog'],true)['tools'],null,'name');
wdcheck($all['wbb-get-wikidata-status']['active']&&$all['wbb-get-wikidata-status']['requiredGroup']===null,'overview agrees on active reader tool');
$sp=new AEWI\UserAI\SpecialUserAITools();$sp->setContext($ctx);$sp->execute(null);wdcheck(str_contains($ctx->getOutput()->getHTML(),'wbb-get-wikidata-status'),'native special page displays tool');
$bigQ='Q'.random_int(400000000,499000000);$claims=[];
for($i=0;$i<246;$i++){$claims[]=['rank'=>'normal','id'=>$bigQ.'$'.$i,'mainsnak'=>['property'=>'P348','snaktype'=>'value','datatype'=>'string','datavalue'=>['type'=>'string','value'=>'version-'.$i]],'references'=>[['hash'=>str_repeat('ä',800)]]];}
$big=['id'=>$bigQ,'type'=>'item','lastrevid'=>100,'claims'=>['P348'=>$claims]];
$t=(int)(microtime(true)*1000000);wdcheck($raw->observe([$bigQ],$t,$t,$bigQ,$big),'seed 246 large stored statements');
$before=$raw->read([$bigQ]);$all=[];$offset=0;$snapshot=null;$pages=0;
do{
 $a=['id'=>$bigQ,'property'=>'P348','offset'=>$offset,'limit'=>100];if($snapshot!==null){$a['snapshot']=$snapshot;}
 $r=$get($a);$p=$r['lookup']['property'];$snapshot=$p['snapshot'];$pages++;
 wdcheck($p['status']==='available'&&$p['statementCount']===246&&$p['returnedCount']>0&&strlen(json_encode($p['statements'],JSON_THROW_ON_ERROR))<=200000,'bounded UAI package '.$pages);
 $all=array_merge($all,$p['statements']);$offset=$p['nextOffset'];
}while($offset!==null&&$pages<30);
wdcheck($all===$claims&&!$p['hasMore']&&$raw->read([$bigQ])===$before,'all 246 statements exact, no stored data changed');
$r=$get(['id'=>$bigQ,'property'=>'P348','offset'=>240,'limit'=>10,'snapshot'=>$snapshot]);wdcheck($r['lookup']['property']['returnedCount']===6,'direct targeted last six statements');
$big['claims']['P348'][0]['rank']='preferred';$big['lastrevid']=101;$t=(int)(microtime(true)*1000000);$raw->observe([$bigQ],$t,$t,$bigQ,$big);
$r=$get(['id'=>$bigQ,'property'=>'P348','offset'=>25,'snapshot'=>$snapshot]);wdcheck($r['lookup']['property']['status']==='snapshot-changed'&&$r['lookup']['property']['statements']===[],'changed snapshot refuses continuation');
foreach([['offset'=>0],['id'=>$bigQ,'limit'=>10],['id'=>$bigQ,'includeEntity'=>true,'offset'=>0],['id'=>$bigQ,'property'=>'P348','offset'=>-1],['id'=>$bigQ,'property'=>'P348','limit'=>101],['id'=>$bigQ,'property'=>'P348','snapshot'=>'bad']] as $a){
 $r=$call($a);wdcheck(($r['errors'][0]['code']??'')==='badparams','invalid pagination arguments refused: '.json_encode($a));
}
$ctx->setUser(User::newFromName('EtymologyAdmin'));
$r=$call([]);wdcheck(($r['errors'][0]['code']??null)==='userai-denied','unassigned account cannot use UAI diagnostic');
echo "OK diagnostic integration\n";
