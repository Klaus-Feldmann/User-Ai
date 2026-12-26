<?php
declare(strict_types=1);
// Only on a disposable MediaWiki 1.47 with UAI and the synthetic bridge fixture.
if (!defined('MEDIAWIKI') || !getenv('UAI_DISPOSABLE_FIXTURE')) { throw new RuntimeException('fixture only'); }
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Context\{RequestContext,DerivativeContext};
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Api\{ApiMain,ApiUsageException};
use MediaWiki\User\User;
function bridgecheck(bool $ok,string $label):void{if(!$ok){throw new RuntimeException($label);}echo "PASS $label\n";}
$s=MediaWikiServices::getInstance();$cfg=$s->getMainConfig();
if($cfg->get('DBtype')!=='sqlite'||!str_contains($cfg->get('SQLiteDataDir'),'/uai-alpha8.')){throw new RuntimeException('fixture only');}
$ctx=RequestContext::getMain();$admin=User::newFromName('Admin');$manager=$s->getUserGroupManager();
$manager->removeUserFromGroup($admin,'uai-editor');$ctx->setUser(User::newFromId($admin->getId()));
$registry=ExtensionRegistry::getInstance();$sws=$registry->isLoaded('SemanticWikiSchema');$wbb=$registry->isLoaded('WikiBaseBridge');
echo 'SWS='.(int)$sws.' WBB='.(int)$wbb."\n";
$api=function(array $params)use($ctx):array{
 $c=new DerivativeContext($ctx);$c->setRequest(new DerivativeRequest($ctx->getRequest(),$params+['action'=>'userai','errorformat'=>'plaintext'],false));
 $a=new ApiMain($c,false,true);try{$a->execute();}catch(ApiUsageException $e){return ['errors'=>$a->getErrorFormatter()->arrayFromStatus($e->getStatusValue(),'error','plaintext')];}
 return json_decode(json_encode($a->getResult()->getResultData(null,['Types'=>['AssocAsObject'=>true],'Strip'=>'all'])),true);
};
$call=fn($n,$a)=>$api(['operation'=>'native-tool','toolname'=>$n,'toolargs'=>json_encode((object)$a)]);
$cat=fn()=>array_column(json_decode($api(['operation'=>'catalog'])['userai']['data'],true)['tools'],null,'name');
foreach([false,true] as $editor){
 if($editor){$manager->addUserToGroup($admin,'uai-editor');$ctx->setUser(User::newFromId($admin->getId()));}
 $tools=$cat();
 bridgecheck(isset($tools['wbb-get-wikidata-status'])===$wbb && isset($tools['sws-get-data-view'])===($sws&&$wbb) &&
  isset($tools['sws-get-processing-status'])===$sws && isset($tools['order-create'])===$editor,'catalog agrees with installed extensions and group');
 $all=array_column(json_decode($api(['operation'=>'context','toolcatalog'=>1])['userai']['toolCatalog'],true)['tools'],null,'name');
 bridgecheck(isset($all['wbb-get-wikidata-status'])===$wbb && isset($all['sws-get-data-view'])===($sws&&$wbb) &&
  $all['order-create']['active']===$editor && isset($tools['get-page']), 'context agrees');
}

$manager->removeUserFromGroup($admin,'uai-editor');$ctx->setUser(User::newFromId($admin->getId()));
foreach(['swsbase-get-data-view','swsbase-get-wikidata-status'] as $old){
 $r=$call($old,[]);bridgecheck(($r['errors'][0]['code']??'')==='badparams','obsolete tool rejected');
}
$r=$call('wbb-get-wikidata-status',[]);
if($wbb){
 $d=json_decode($r['userai']['data']??'null',true);
 bridgecheck(($d['observedOnly']??false)===true,'native WBB stored state works without SWS dependency');
}else{bridgecheck(($r['errors'][0]['code']??'')==='badparams','WBB tool refused when absent');}
$r=$call('sws-get-data-view',['pageId'=>365,'language'=>'de']);
if($sws&&$wbb){
 $d=json_decode($r['userai']['data']??'null',true);
 bridgecheck(count($d['subjects']??[])>0,'native SWS data view returns stored fixture entity');
}else{bridgecheck(($r['errors'][0]['code']??'')==='badparams','data view refused when either required extension absent');}
if($sws){
 $r=$api(['action'=>'swsprocessingstatus','pageid'=>365,'language'=>'de']);
 bridgecheck(isset($r['swsprocessingstatus']) && !preg_match('/"[^"]*smw[^"]*"\s*:/i',json_encode($r)),'SWS recorded processing evidence without SMW keys');
}
$sp=new AEWI\UserAI\SpecialUserAITools();$sp->setContext($ctx);$sp->execute(null);$html=$ctx->getOutput()->getHTML();
bridgecheck(str_contains($html,'wbb-get-wikidata-status')===$wbb && str_contains($html,'sws-get-data-view')===($sws&&$wbb),'special page matches catalog');
echo "OK independent extension catalog\n";
